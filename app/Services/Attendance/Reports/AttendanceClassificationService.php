<?php

namespace App\Services\Attendance\Reports;

use App\Enums\AttendanceDayStatus;
use App\Enums\AttendanceJustificationStatus;
use App\Enums\AttendanceMarkStatus;
use App\Models\AttendanceDay;

final class AttendanceClassificationService
{
    public const LEGEND = [
        'A' => 'Asistencia completa', 'T' => 'Tardanza', 'F' => 'Falta sin justificar',
        'FJ' => 'Falta justificada', 'TJ' => 'Tardanza justificada', 'P' => 'Asistencia parcial',
        'PJ' => 'Asistencia parcial justificada', 'SA' => 'Salida anticipada',
        'PE' => 'Jornada pendiente de cierre', 'NL' => 'Día no lectivo', 'NM' => 'Sin matrícula vigente',
    ];

    /** El estado diario es único. Cada incidencia conserva su marca y su propia justificación. */
    public function classify(?AttendanceDay $day, bool $enrolled, bool $lective): array
    {
        if (! $enrolled || ! $lective || ! $day?->isClosed() || $day->status === AttendanceDayStatus::Pending) {
            return ['code' => ! $enrolled ? 'NM' : (! $lective ? 'NL' : 'PE'), 'countable' => false, 'incidents' => []];
        }

        $day->loadMissing(['marks', 'justifications']);
        $approved = $day->justifications->filter(fn ($j) => $j->status === AttendanceJustificationStatus::Approved);
        $justified = $approved->whereNull('attendance_mark_id')->isNotEmpty();
        $ids = $approved->pluck('attendance_mark_id')->filter()->flip();
        $incidents = [];
        foreach ($day->marks as $mark) {
            $covered = $ids->has($mark->id);
            $code = match ($mark->status) {
                AttendanceMarkStatus::Late => $covered ? 'TJ' : 'T',
                AttendanceMarkStatus::Early => 'SA',
                default => null,
            };
            if ($code) {
                $incidents[] = ['mark_id' => $mark->id, 'code' => $code, 'justified' => $covered];
            }
        }
        $code = match ($day->status) {
            AttendanceDayStatus::Present => 'A',
            AttendanceDayStatus::Partial => $justified ? 'PJ' : 'P',
            AttendanceDayStatus::Absent => $justified ? 'FJ' : 'F',
        };

        return ['code' => $code, 'countable' => true, 'incidents' => $incidents];
    }
}
