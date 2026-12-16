<?php

namespace App\Http\Controllers\Api;

use App\Enums\EnrollmentStatus;
use App\Models\Enrollment;
use App\Services\Attendance\ScheduleResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AttendanceClosureSummaryController
{
    public function __invoke(Request $request, ScheduleResolver $resolver): JsonResponse
    {
        $date = $request->validate(['date' => 'required|date_format:Y-m-d|before_or_equal:today'])['date'];
        $day = CarbonImmutable::parse($date, config('app.timezone'));
        $rooms = Enrollment::query()
            ->select('id', 'student_id', 'grade_section_id', 'academic_year_id', 'status')
            ->whereDate('enrollment_date', '<=', $date)
            ->whereHas('academicYear', fn ($year) => $year->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date))
            ->with([
                'gradeSection.grade.educationalLevel', 'gradeSection.section', 'student:id,person_id,status', 'student.person:id,is_active',
                'attendanceDays' => fn ($days) => $days->select('id', 'enrollment_id', 'status', 'closed_at')->whereDate('date', $date),
            ])->get()->groupBy('grade_section_id');
        $empty = ['present' => 0, 'partial' => 0, 'absent' => 0, 'pending' => 0];
        $total = $empty;
        $rows = [];
        $canList = $request->user('api')->can('aulas.ver');
        foreach ($rooms as $group) {
            $first = $group->first();
            $room = $first->gradeSection;
            $counts = $empty;
            // Los horarios se resuelven una vez por aula. Un reintento no suma otra asistencia.
            $schedule = $resolver->resolve($first, $day);
            $scheduled = $schedule && $schedule->events()->where('day_of_week', $day->dayOfWeekIso)->exists();
            foreach ($group as $enrollment) {
                $record = $enrollment->attendanceDays->first();
                if ($record?->isClosed()) {
                    $counts[$record->status->value]++;
                } elseif ($scheduled && $room->is_active && $room->academic_year_id === $enrollment->academic_year_id
                    && $enrollment->status === EnrollmentStatus::Enrolled && $enrollment->student?->status === 'activo'
                    && $enrollment->student->person?->is_active) {
                    $counts['pending']++;
                }
            }
            foreach ($counts as $key => $count) {
                $total[$key] += $count;
            }
            if ($canList) {
                $rows[] = [
                    'id' => $room->id,
                    'grade_id' => $room->grade->id,
                    'grade' => $room->grade->name,
                    'level' => $room->grade->educationalLevel->name,
                    'section' => $room->section->name,
                    'shift' => $room->shift,
                    'name' => $room->grade->name.' '.$room->section->name.' · '.$room->grade->educationalLevel->name.' · '.$room->shift,
                    'counts' => $counts,
                ];
            }
        }

        return response()->json(['data' => ['date' => $date, 'counts' => $total, 'rooms' => $rows]]);
    }
}
