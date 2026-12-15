<?php

namespace App\Console\Commands;

use App\Data\Attendance\DailyClosureSummary;
use App\Models\GradeSection;
use App\Services\Attendance\AttendanceDailyClosureService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

final class CloseAttendance extends Command
{
    protected $signature = 'attendance:close
        {--date= : Fecha escolar AAAA-MM-DD. Por defecto, hoy en Perú}
        {--classroom= : ID de aula (grade_sections.id). Por defecto, toda la institución}
        {--dry-run : Simular sin guardar jornadas ni auditoría}
        {--force : Ejecutar sin pedir confirmación, respetando horarios y restricciones}';

    protected $description = 'Simula o ejecuta el cierre de asistencia de una fecha escolar';

    public function handle(AttendanceDailyClosureService $service): int
    {
        $today = CarbonImmutable::today(config('app.timezone'));
        $value = $this->input->hasParameterOption('--date') ? (string) $this->option('date') : $today->toDateString();
        if (! preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $this->error('Fecha inválida. Usa AAAA-MM-DD.');

            return self::INVALID;
        }
        $date = CarbonImmutable::parse($value, config('app.timezone'));
        if ($date->gt($today)) {
            $this->error('No se admiten fechas futuras.');

            return self::INVALID;
        }
        $room = null;
        if ($this->input->hasParameterOption('--classroom')) {
            $room = filter_var($this->option('classroom'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($room === false || ! GradeSection::whereKey($room)->exists()) {
                $this->error('Indica el ID de un aula existente.');

                return self::INVALID;
            }
        }
        $dry = $this->option('dry-run');
        if ($dry && $this->option('force')) {
            $this->error('Usa --dry-run o --force por separado.');

            return self::INVALID;
        }
        $scope = $room === null ? 'Toda la institución' : "Aula #$room";
        $this->info(($dry ? 'SIMULACIÓN' : 'CIERRE REAL')." · $value · $scope");
        if (! $dry && ! $this->option('force') && (! $this->input->isInteractive()
            || ! $this->confirm('Se guardarán los cierres y su auditoría. ¿Continuar?', false))) {
            $this->warn('Cancelado. No se guardaron cambios.');

            return self::FAILURE;
        }

        try {
            $summary = $dry ? $service->preview($date, $room) : $service->closeFromConsole($date, $room);
        } catch (Throwable $error) {
            report($error);
            $this->error($dry ? 'No se pudo completar la simulación.' :
                'Cierre interrumpido. Revisa el historial y los registros de Laravel antes de reintentar.');

            return self::FAILURE;
        }
        $this->showSummary($summary);
        if ($dry) {
            $this->info('Simulación terminada sin guardar jornadas ni historial.');
        } else {
            $this->info("Ejecución #{$summary->runId}");
        }

        return $summary->failedIds ? self::FAILURE : self::SUCCESS;
    }

    private function showSummary(DailyClosureSummary $summary): void
    {
        $this->table(['Resultado', 'Cantidad'], [
            ['Matrículas evaluadas', $summary->evaluated],
            [$summary->runId === null ? 'Jornadas por cerrar' : 'Jornadas cerradas', $summary->closed()],
            ['Presentes', $summary->present],
            ['Parciales', $summary->partial],
            ['Ausentes', $summary->absent],
            ['Omitidas', $summary->skipped],
            ['De ellas, para revisión', count($summary->issues)],
            ['Fallidas', count($summary->failedIds)],
        ]);
        if (! $summary->evaluated) {
            $this->warn('No hay matrículas para el alcance seleccionado.');
        }
        foreach ($summary->skippedByReason as $reason => $count) {
            $label = match ($reason) {
                'already_closed' => 'Jornada ya cerrada',
                'waiting' => 'Ventana o margen aún vigente',
                'no_events' => 'Día sin eventos',
                'non_working_day' => 'Día no lectivo',
                'before_enrollment' => 'Fecha anterior a la matrícula',
                'no_schedule' => 'Sin horario',
                'invalid_events', 'invalid_override', 'inactive_override_schedule' => 'Revisar horario',
                'invalid_margin' => 'Margen de cierre inválido',
                'schedule_conflict' => 'Conflicto con el horario registrado',
                'marks_review' => 'Revisar marcaciones',
                'enrollment_changed', 'enrollment_review' => 'Revisar matrícula',
                'student_review' => 'Revisar estudiante',
                'classroom_review' => 'Revisar aula',
                default => 'Revisar caso',
            };
            $this->line("$label ($reason) · $count");
        }
        foreach (['Matrículas para revisión' => array_keys($summary->issues), 'Matrículas fallidas' => $summary->failedIds] as $title => $ids) {
            if ($ids) {
                $this->warn($title.' · '.implode(', ', array_slice($ids, 0, 20)).(count($ids) > 20 ? ' …' : ''));
            }
        }
    }
}
