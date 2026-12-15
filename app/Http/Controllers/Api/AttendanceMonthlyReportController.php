<?php

namespace App\Http\Controllers\Api;

use App\Models\GradeSection;
use App\Services\Attendance\Reports\AttendanceReportScope;
use App\Services\Attendance\Reports\AttendanceReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class AttendanceMonthlyReportController
{
    public function __invoke(Request $request, AttendanceReportScope $scope, AttendanceReportService $reports): JsonResponse
    {
        $rules = [
            'month' => 'required|date_format:Y-m',
            'grade_section_id' => 'required_with:date,enrollment_id|integer|min:1',
            'date' => 'required_with:enrollment_id|date_format:Y-m-d',
            'enrollment_id' => 'required_with:date|integer|min:1',
        ];
        if (array_diff_key($request->all(), $rules)) {
            throw ValidationException::withMessages(['filters' => 'Hay filtros no admitidos.']);
        }
        $input = $request->validate($rules);
        $month = $input['month'];
        $today = CarbonImmutable::today();
        if ($month > $today->format('Y-m')) {
            throw ValidationException::withMessages(['month' => 'Selecciona el mes actual o uno anterior.']);
        }
        $start = CarbonImmutable::parse($month.'-01');
        $from = $start->toDateString();
        $to = $start->endOfMonth()->min($today)->toDateString();
        $user = $request->user('api');
        $periods = $scope->periods($user, 'mensual', $from, $to);
        $rooms = GradeSection::query()->with(['academicYear', 'grade.educationalLevel', 'section'])
            ->when($periods !== null, fn ($q) => $q->whereIn('id', $periods->keys()))
            ->whereHas('academicYear', fn ($q) => $q->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from))
            ->orderBy('id')->get()->map(function ($r) use ($periods, $from, $to) {
                $first = max($from, $r->academicYear->start_date->toDateString());
                $last = min($to, $r->academicYear->end_date->toDateString());
                if ($periods !== null && ! $periods[$r->id]->contains(fn ($p) => $p->start_date->toDateString() <= $last && (! $p->end_date || $p->end_date->toDateString() >= $first))) {
                    return null;
                }

                return ['id' => $r->id, 'year_id' => $r->academic_year_id, 'year' => $r->academicYear->name, 'level_id' => $r->grade->educational_level_id,
                    'level' => $r->grade->educationalLevel->name, 'grade_id' => $r->grade_id, 'grade' => $r->grade->name, 'section' => $r->section->name, 'shift' => $r->shift,
                    'from' => $first, 'to' => $last];
            })->filter()->values();
        $data = ['month' => $month, 'rooms' => $rooms, 'scope' => $periods === null ? 'institution' : 'assigned'];
        if (isset($input['grade_section_id'])) {
            $room = $rooms->firstWhere('id', (int) $input['grade_section_id']);
            abort_unless($room, 404);
            if (isset($input['date'])) {
                $date = $input['date'];
                abort_unless($date >= $room['from'] && $date <= $room['to'], 404);
                $data = $reports->monthlyDetail($user, $room['year_id'], $room['id'], $date, (int) $input['enrollment_id']);
            } else {
                $data['matrix'] = $reports->monthly($user, $room['year_id'], $room['id'], $room['from'], $room['to']);
            }
        }

        return response()->json(['data' => $data])->header('Cache-Control','private, no-store');
    }
}
