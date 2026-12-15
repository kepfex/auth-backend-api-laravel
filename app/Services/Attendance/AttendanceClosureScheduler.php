<?php

namespace App\Services\Attendance;

use App\Enums\AttendanceDayStatus;
use App\Models\AttendanceClosureRun;
use App\Models\Enrollment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AttendanceClosureScheduler
{
    public function __construct(
        private readonly AttendanceDailyClosureService $engine,
    ) {}

    /** Se llama con el bloqueo del comando adquirido. */
    public function run(CarbonImmutable $first, CarbonImmutable $today, bool $preview, callable $output): bool
    {
        if (! $preview) {
            $this->recoverInterrupted();
        }
        $ok = true;
        for ($day = $first; $day->lte($today); $day = $day->addDay()) {
            try {
                if (! $preview && AttendanceClosureRun::query()->where('source', 'automatic')
                    ->where('status', 'running')->whereDate('attendance_date', $day->toDateString())->exists()) {
                    $output($day->toDateString().' · Ejecución automática todavía activa');

                    continue;
                }
                if (! $preview && ! $this->hasWork($day)) {
                    $output($day->toDateString().' · Sin jornadas listas');

                    continue;
                }
                $summary = $preview ? $this->engine->preview($day) : $this->engine->close($day);
                $message = sprintf('%s · %s · %d evaluadas · %d cierres · %d ausencias · %d omitidas · %d para revisión · %d fallidas',
                    $preview ? 'Simulación' : 'Ejecución #'.$summary->runId,
                    $summary->date, $summary->evaluated, $summary->closed(), $summary->absent,
                    $summary->skipped, count($summary->issues), count($summary->failedIds));
                $output($message);
                Log::info($message, ['motivos' => $summary->skippedByReason]);
                if ($summary->failedIds) {
                    $ok = false;
                }
            } catch (Throwable $error) {
                report($error);
                $output($day->toDateString().' · Error de procesamiento. Revisa el registro de Laravel.');
                $ok = false;
            }
        }

        return $ok;
    }

    private function hasWork(CarbonImmutable $day): bool
    {
        $date = $day->toDateString();
        $cutoff = CarbonImmutable::now(config('app.timezone'));
        $open = Enrollment::query()->select('id', 'grade_section_id')
            ->whereDate('enrollment_date', '<=', $date)
            ->whereHas('academicYear', fn ($q) => $q->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date))
            ->whereDoesntHave('attendanceDays', fn ($q) => $q->whereDate('date', $date)->whereNotNull('closed_at'));
        $waitingRooms = [];
        $issues = [];
        foreach ($open->lazyById(100) as $enrollment) {
            if (isset($waitingRooms[$enrollment->grade_section_id])) {
                continue;
            }
            $result = $this->engine->previewCandidate($enrollment, $day, $cutoff);
            if ($result instanceof AttendanceDayStatus) {
                // El motor repetirá la validación bajo bloqueo antes de persistir.
                return true;
            }
            if (in_array($result, ['waiting', 'no_events', 'non_working_day'], true)) {
                $waitingRooms[$enrollment->grade_section_id] = true;
            } else {
                $issues[$result] = true;
            }
        }
        if ($issues) {
            Log::warning('Cierre automático con casos pendientes de revisión', [
                'fecha' => $date, 'motivos' => array_keys($issues),
            ]);
        }

        return false;
    }

    private function recoverInterrupted(): void
    {
        $limit = now()->subHour();
        // Una ejecución larga con actividad reciente no está abandonada.
        $count = AttendanceClosureRun::query()->where('source', 'automatic')->where('status', 'running')
            ->where('started_at', '<', $limit)
            ->whereDoesntHave('items', fn ($q) => $q->where('recorded_at', '>=', $limit))
            ->update(['status' => 'failed', 'error_code' => 'automatic_timeout', 'finished_at' => now()]);
        if ($count) {
            Log::warning('Ejecuciones automáticas sin actividad marcadas como fallidas', ['cantidad' => $count]);
        }
    }
}
