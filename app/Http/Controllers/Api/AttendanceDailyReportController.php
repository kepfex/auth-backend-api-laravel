<?php

namespace App\Http\Controllers\Api;

use App\Services\Attendance\Reports\AttendanceReportScope;
use App\Services\Attendance\Reports\AttendanceReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class AttendanceDailyReportController
{
    public function __invoke(Request $request, AttendanceReportScope $scope, AttendanceReportService $reports): JsonResponse
    {
        $rules = [
            'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'academic_year_id' => 'sometimes|integer|min:1',
            'educational_level_id' => 'sometimes|integer|min:1',
            'grade_id' => 'sometimes|integer|min:1',
            'grade_section_id' => 'sometimes|integer|min:1',
            'shift' => 'sometimes|string|max:50',
            'q' => 'sometimes|nullable|string|max:100',
            'status' => 'sometimes|string|in:A,P,PJ,F,FJ,PE,NL,NM,REV,T,TJ,SA',
            'page' => 'sometimes|integer|min:1|max:100000',
            'per_page' => 'sometimes|integer|min:1|max:50',
        ];
        if (array_diff_key($request->all(), $rules)) {
            throw ValidationException::withMessages(['filters' => 'Hay filtros no admitidos.']);
        }
        $filters = $request->validate($rules);
        if ($request->routeIs('attendance.excel', 'attendance.pdf')) {
            $filters['_export'] = true;
        }
        $user = $request->user('api');
        $access = $scope->onDate($user, 'diario', $filters['date']);
        $rooms = $access['rooms']->with(['academicYear:id,name', 'grade.educationalLevel:id,name', 'section:id,name'])
            ->orderBy('id')->get()->map(fn ($r) => [
                'id' => $r->id, 'year_id' => $r->academic_year_id, 'year' => $r->academicYear->name,
                'level_id' => $r->grade->educational_level_id, 'level' => $r->grade->educationalLevel->name,
                'grade_id' => $r->grade_id, 'grade' => $r->grade->name, 'section' => $r->section->name, 'shift' => $r->shift,
            ]);
        $year = (int) ($filters['academic_year_id'] ?? $rooms->first()['year_id'] ?? 0);
        if (isset($filters['academic_year_id']) || isset($filters['grade_section_id']) || isset($filters['grade_id']) || isset($filters['educational_level_id']) || isset($filters['shift'])) {
            abort_unless($rooms->contains(fn ($r) => $r['year_id'] == $year
                && $r['id'] == ($filters['grade_section_id'] ?? $r['id'])
                && $r['grade_id'] == ($filters['grade_id'] ?? $r['grade_id'])
                && $r['level_id'] == ($filters['educational_level_id'] ?? $r['level_id'])
                && $r['shift'] === ($filters['shift'] ?? $r['shift'])), 404);
        }
        $data = $year ? $reports->daily($user, ['academic_year_id' => $year] + $filters) : null;

        return response()->json(['data' => ['date' => $filters['date'], 'scope' => $access['scope'], 'rooms' => $rooms,
            'year_id' => $year ?: null, 'result' => $data]])->header('Cache-Control', 'private, no-store');
    }
}
