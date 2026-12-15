<?php

namespace App\Http\Controllers\Api;

use App\Services\Attendance\Reports\AttendanceReportScope;
use App\Services\Attendance\Reports\ExcelReport;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AttendanceExcelController
{
    private const REPORTS = [
        'daily' => ['diario', AttendanceDailyReportController::class],
        'monthly' => ['mensual', AttendanceMonthlyReportController::class],
        'individual' => ['individual', AttendanceIndividualReportController::class],
        'incidents' => ['incidencias', AttendanceIncidentReportController::class],
        'justifications' => ['justificaciones', AttendanceJustificationReportController::class],
        'statistics' => ['estadisticas', AttendanceStatisticsReportController::class],
        'risk' => ['riesgo', AttendanceRiskReportController::class],
    ];

    public function __invoke(Request $request, string $report, AttendanceReportScope $scope, ExcelReport $excel): Response
    {
        abort_unless(isset(self::REPORTS[$report]), 404);
        [$permission,$controller] = self::REPORTS[$report];
        $allowed = $scope->excelScope($request->user('api'), $permission);
        abort_if($request->hasAny(['page', 'per_page', 'enrollment_id']), 422);
        $period = null;
        if ($report === 'individual') {
            $request->validate(['student_id' => 'required|integer|min:1', 'period' => 'sometimes|date_format:Y-m']);
            $period = $request->query('period');
            $request->query->remove('period');
        }
        if ($report === 'monthly') {
            $request->validate(['grade_section_id' => 'required|integer|min:1']);
            abort_if($request->has('date'), 422);
        }
        // Ejecuta la misma validación, clasificación y delimitación de aulas que la vista.
        $json = app()->call([app($controller), '__invoke'], ['request' => $request]);
        $data = $json->getData(true)['data'];
        unset($json);
        abort_unless($data['scope'] === $allowed, 403);
        abort_unless(isset($data['result']) || isset($data['profile']) || isset($data['matrix']), 422);
        $bytes = $excel->build($report, $data, $request->query(), $period);
        $filename = 'asistencia-'.$permission.'-'.now()->format('Ymd-His').'.xlsx';

        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
