<?php

namespace App\Http\Controllers\Api;

use App\Services\Attendance\Reports\AttendanceClassificationService;
use App\Services\Attendance\Reports\AttendanceReportScope;
use App\Services\Attendance\Reports\ReportPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class AttendanceReportAccessController
{
    public function __invoke(Request $request, AttendanceReportScope $access): JsonResponse
    {
        $input = $request->validate([
            'date' => 'required|date_format:Y-m-d',
            'report' => ['required', 'string', Rule::in(ReportPermissions::REPORTS)],
            'format' => ['sometimes', 'string', Rule::in(ReportPermissions::FORMATS)],
            'grade_section_id' => 'sometimes|integer|min:1',
        ]);
        $scope = $access->onDate($request->user('api'), $input['report'], $input['date'], $input['format'] ?? null);
        $rooms = $scope['rooms'];
        if (isset($input['grade_section_id'])) {
            $rooms->whereKey($input['grade_section_id']);
        }
        $ids = $rooms->orderBy('id')->pluck('id');
        abort_if(isset($input['grade_section_id']) && $ids->isEmpty(), 404);

        return response()->json(['data' => [
            'scope' => $scope['scope'], 'date' => $input['date'], 'report' => $input['report'],
            'grade_section_ids' => $ids, 'legend' => AttendanceClassificationService::LEGEND,
        ]])->header('Cache-Control', 'private, no-store');
    }
}
