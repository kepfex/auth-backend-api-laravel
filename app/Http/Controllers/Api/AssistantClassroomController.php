<?php

namespace App\Http\Controllers\Api;

use App\Enums\EnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AttendanceScheduleResource;
use App\Http\Resources\GradeSectionResource;
use App\Models\AttendanceDay;
use App\Models\AttendanceMark;
use App\Models\Enrollment;
use App\Services\Attendance\ScheduleResolver;
use App\Services\Auth\AssistantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AssistantClassroomController extends Controller
{
    public function index(Request $request, AssistantAccess $access): AnonymousResourceCollection
    {
        $rooms = $access->classrooms($request->user('api'), today()->toDateString())
            ->with(['academicYear', 'grade.educationalLevel', 'section'])->get();

        return GradeSectionResource::collection($rooms);
    }

    public function students(
        Request $request,
        string $classroom,
        AssistantAccess $access,
        ScheduleResolver $resolver
    ): JsonResponse {
        $today = today();
        $room = $access->classrooms($request->user('api'), $today->toDateString())
            ->findOrFail($classroom);
        $enrollments = $room->enrollments()
            ->where('status', EnrollmentStatus::Enrolled->value)
            ->where('academic_year_id', $room->academic_year_id)
            ->whereDate('enrollment_date', '<=', $today)
            ->whereHas('student.person')
            ->with('student.person')->get();

        $resolution = $enrollments->isEmpty() ? null : $resolver->resolveDetailed($enrollments->first(), $today);
        $schedule = $resolution?->schedule;
        $user = $request->user('api');
        // El listado sigue disponible si se retira el permiso de asistencia.
        $attendance = null;
        if ($user->can('asistencia.asignada') || $user->can('asistencia.ver')) {
            $attendance = AttendanceDay::query()
                ->whereIn('enrollment_id', $enrollments->modelKeys())
                ->whereDate('date', $today->toDateString())
                ->with(['marks' => fn ($query) => $query->orderBy('recorded_at')])
                ->get()
                ->map(fn (AttendanceDay $day) => [
                    'enrollment_id' => $day->enrollment_id,
                    'status' => $day->status->value,
                    'marks' => $day->marks->map(fn (AttendanceMark $mark) => [
                        'id' => $mark->id,
                        'event_id' => $mark->attendance_schedule_event_id,
                        'type' => $mark->event_type->value,
                        'time' => $mark->recorded_at->format('H:i'),
                        'status' => $mark->status->value,
                        'status_label' => $mark->status->label(),
                        'source' => $mark->source->label(),
                    ]),
                ]);
        }

        return response()->json([
            'data' => $enrollments->map(function (Enrollment $enrollment) {
                $student = $enrollment->student;
                return [
                    'enrollment_id' => $enrollment->id,
                    'student_id' => $student->id,
                    'student_code' => $student->student_code,
                    'first_names' => $student->person->first_names,
                    'paternal_surname' => $student->person->paternal_surname,
                    'maternal_surname' => $student->person->maternal_surname,
                ];
            }),
            'date' => $today->toDateString(),
            'weekday' => $today->dayOfWeekIso,
            'schedule_reason' => $resolution?->reason,
            'attendance' => $attendance,
            'schedule' => $schedule ? new AttendanceScheduleResource($schedule->load('events')) : null,
        ]);
    }
}
