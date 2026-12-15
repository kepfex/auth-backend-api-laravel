<?php

namespace App\Http\Controllers\Api;

use App\Services\Attendance\Reports\AttendanceReportScope;
use App\Services\Attendance\Reports\AttendanceReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class AttendanceRiskReportController
{
    public function __invoke(Request $request, AttendanceReportScope $scope, AttendanceReportService $reports): JsonResponse
    {
        $rules = [
            'from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from|before_or_equal:today',
            'academic_year_id' => 'sometimes|integer|min:1', 'educational_level_id' => 'sometimes|integer|min:1',
            'grade_id' => 'sometimes|integer|min:1', 'grade_section_id' => 'sometimes|integer|min:1',
            'shift' => 'sometimes|string|max:40', 'criterion' => 'sometimes|string|in:streak,late,presence',
            'streak' => 'sometimes|integer|between:1,93', 'late' => 'sometimes|integer|between:1,186',
            'presence' => 'sometimes|integer|between:1,100', 'min_days' => 'sometimes|integer|between:1,93',
            'q' => 'sometimes|string|max:80', 'page' => 'sometimes|integer|min:1',
        ];
        if (array_diff_key($request->all(), $rules)) {
            throw ValidationException::withMessages(['filters' => 'Hay filtros no admitidos.']);
        }
        $filters = $request->validate($rules);
        if ($request->routeIs('attendance.excel', 'attendance.pdf')) {
            $filters['_export'] = true;
        }
        $from = $filters['from'];
        $to = $filters['to'];
        if (CarbonImmutable::parse($from)->addDays(92)->toDateString() < $to) {
            throw ValidationException::withMessages(['to' => 'Selecciona hasta 93 días.']);
        }
        $user = $request->user('api');
        [$filters, $rooms, , $year, $periods] = $scope->range($user, 'riesgo', $filters);
        $result = null;
        if ($year) {
            $result = $reports->risk($user, $filters);
        }

        return response()->json(['data' => ['rooms' => $rooms, 'year_id' => $year ?: null, 'scope' => $periods === null ? 'institution' : 'assigned',
            'from' => $filters['from'], 'to' => $filters['to'], 'result' => $result]])->header('Cache-Control', 'private, no-store');
    }
}
