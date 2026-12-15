<?php

namespace App\Http\Controllers\Api;

use App\Services\Attendance\Reports\AttendanceReportScope;
use App\Services\Attendance\Reports\AttendanceReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class AttendanceIncidentReportController
{
    public function __invoke(Request $request, AttendanceReportScope $scope, AttendanceReportService $reports): JsonResponse
    {
        $rules = [
            'from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from|before_or_equal:today',
            'academic_year_id' => 'sometimes|integer|min:1', 'educational_level_id' => 'sometimes|integer|min:1',
            'grade_id' => 'sometimes|integer|min:1', 'grade_section_id' => 'sometimes|integer|min:1',
            'shift' => 'sometimes|string|max:40', 'kind' => 'sometimes|string|in:T,F', 'justified' => 'sometimes|in:0,1',
            'minimum' => 'sometimes|integer|between:1,999', 'q' => 'sometimes|string|max:80', 'page' => 'sometimes|integer|min:1',
        ];
        if (array_diff_key($request->all(), $rules)) {
            throw ValidationException::withMessages(['filters' => 'Hay filtros no admitidos.']);
        }
        $filters = $request->validate($rules);
        $from = $filters['from'];
        $to = $filters['to'];
        if (CarbonImmutable::parse($from)->addDays(92)->toDateString() < $to) {
            throw ValidationException::withMessages(['to' => 'Selecciona hasta 93 días.']);
        }
        $user = $request->user('api');
        $periods = $scope->periods($user, 'incidencias', $from, $to);
        $rooms = $scope->roomsBetween($periods, $from, $to);
        $year = (int) ($filters['academic_year_id'] ?? $rooms->sortByDesc('from')->first()['year_id'] ?? 0);
        $selected = $rooms->where('year_id', $year);
        foreach (['grade_section_id' => 'id', 'grade_id' => 'grade_id', 'educational_level_id' => 'level_id', 'shift' => 'shift'] as $filter => $key) {
            if (isset($filters[$filter])) {
                $selected = $selected->where($key, $filters[$filter]);
            }
        }
        abort_if($selected->isEmpty() && ($year || array_intersect(['grade_section_id', 'grade_id', 'educational_level_id', 'shift'], array_keys($filters))), 404);
        $result = null;
        if ($year) {
            $filters['academic_year_id'] = $year;
            $filters['from'] = $selected->first()['from'];
            $filters['to'] = $selected->first()['to'];
            $result = $reports->incidents($user, $filters);
        }

        return response()->json(['data' => ['rooms' => $rooms, 'year_id' => $year ?: null, 'scope' => $periods === null ? 'institution' : 'assigned',
            'from' => $filters['from'], 'to' => $filters['to'], 'result' => $result]])->header('Cache-Control', 'private, no-store');
    }
}
