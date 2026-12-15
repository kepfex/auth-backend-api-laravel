<?php

namespace App\Http\Controllers\Api;

use App\Models\AcademicYear;
use App\Services\Attendance\Reports\AttendanceReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class AttendanceReportSummaryController
{
    public function __invoke(Request $request, AttendanceReportService $reports): JsonResponse
    {
        $rules = [
            'academic_year_id' => 'required|integer|min:1',
            'from' => 'required|date_format:Y-m-d|before_or_equal:today',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from|before_or_equal:today',
            'educational_level_id' => 'sometimes|integer|min:1',
            'grade_id' => 'sometimes|integer|min:1',
            'grade_section_id' => 'sometimes|integer|min:1',
            'student_id' => 'sometimes|integer|min:1',
        ];
        if (array_diff_key($request->all(), $rules)) {
            throw ValidationException::withMessages(['filters' => 'Hay filtros no admitidos.']);
        }
        $filters = $request->validate($rules);
        $year = AcademicYear::findOrFail($filters['academic_year_id']);
        if ($filters['from'] < $year->start_date->toDateString() || $filters['to'] > $year->end_date->toDateString()
            || substr($filters['from'], 0, 7) !== substr($filters['to'], 0, 7)) {
            throw ValidationException::withMessages(['to' => 'Selecciona fechas del mismo mes dentro del año académico.']);
        }

        return response()->json(['data' => $reports->summary($request->user('api'), $filters)])
            ->header('Cache-Control', 'private, no-store');
    }
}
