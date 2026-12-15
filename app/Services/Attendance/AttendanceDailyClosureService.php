<?php

namespace App\Services\Attendance;

use App\Data\Attendance\DailyClosureSummary;
use App\Enums\AttendanceDayStatus;
use App\Enums\AttendanceMarkStatus;
use App\Models\AttendanceDay;
use App\Models\Enrollment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class AttendanceDailyClosureService
{
    public function __construct(
        private readonly AttendanceClosureAudit $audit,
        private readonly AttendanceClosurePolicy $policy,
        private readonly AttendanceDayStatusService $statuses,
    ) {}

    /** Servicio interno. El llamador debe autorizar al operador antes de ejecutar un cierre manual. */
    public function close(CarbonInterface $date, ?int $classroomId = null, ?User $actor = null): DailyClosureSummary
    {
        if ($actor !== null && (! $actor->exists || ! $actor->getKey())) {
            throw new InvalidArgumentException('Se requiere un usuario registrado.');
        }
        $day = CarbonImmutable::parse($date->toDateString(), config('app.timezone'));
        $cutoff = CarbonImmutable::now(config('app.timezone'));
        $startNs = hrtime(true);
        $runId = $this->audit->start($day->toDateString(), $classroomId, $actor, $cutoff);
        $summary = new DailyClosureSummary($day->toDateString(), $classroomId, $runId);
        try {
            $candidates = Enrollment::query()->select('id', 'grade_section_id')
                ->whereHas('academicYear', fn ($q) => $q->whereDate('start_date', '<=', $summary->date)
                    ->whereDate('end_date', '>=', $summary->date))
                ->when($classroomId !== null, fn ($q) => $q->where('grade_section_id', $classroomId));

            foreach ($candidates->lazyById(100) as $candidate) {
                try {
                    $outcome = DB::transaction(function () use ($candidate, $day, $cutoff, $actor, $runId) {
                        $result = $this->process($candidate->id, $day, $cutoff, $candidate->grade_section_id, $actor);
                        $this->audit->record($runId, $candidate, $result);

                        return $result;
                    }, 3);
                } catch (Throwable $exception) {
                    report($exception);
                    // La transacción anterior se revirtió. Si tampoco podemos auditar el fallo, detener el lote.
                    DB::transaction(fn () => $this->audit->record($runId, $candidate, null), 3);
                    $summary->failed($candidate->id);

                    continue;
                }
                $summary->record($candidate->id, $outcome);
            }
            $this->audit->finish($runId, $startNs);
        } catch (Throwable $error) {
            try {
                $this->audit->finish($runId, $startNs, aborted: true);
            } catch (Throwable $auditError) {
                report($auditError);
            }
            throw $error;
        }

        return $summary;
    }

    private function process(
        int $id, CarbonImmutable $date, CarbonImmutable $cutoff, ?int $classroomId, ?User $actor
    ): AttendanceDayStatus|string {
        $enrollment = Enrollment::query()->lockForUpdate()->find($id);
        if (! $enrollment || ($classroomId !== null && $enrollment->grade_section_id !== $classroomId)) {
            return 'enrollment_changed';
        }
        $decision = $this->policy->assess($enrollment, $date, $cutoff);
        if (! $decision->ready()) {
            return $decision->reason;
        }
        $day = $enrollment->attendanceDays()->whereDate('date', $date->toDateString())->lockForUpdate()->first();
        if ($day?->isClosed()) {
            return 'already_closed';
        }
        if ($day && $day->attendance_schedule_id !== $decision->scheduleId) {
            return 'schedule_conflict';
        }
        if ($day && ! $this->consistentMarks($day, $decision->expectedEvents)) {
            return 'marks_review';
        }
        $day ??= $enrollment->attendanceDays()->create([
            'date' => $date->toDateString(),
            'attendance_schedule_id' => $decision->scheduleId,
            'status' => AttendanceDayStatus::Pending,
        ]);
        $this->statuses->finalize($day);
        if ($day->status === AttendanceDayStatus::Pending) {
            throw new RuntimeException('La jornada sigue pendiente después del cálculo.');
        }
        $day->forceFill([
            'closed_at' => now(),
            'closure_source' => $actor ? 'manual' : 'automatic',
            'closed_by_user_id' => $actor?->getKey(),
        ]);
        if (! $day->save()) {
            throw new RuntimeException('No se pudo guardar el cierre.');
        }

        return $day->status;
    }

    private function consistentMarks(AttendanceDay $day, int $expected): bool
    {
        // Una marca sin evento nunca debe convertirse silenciosamente en ausencia.
        $events = $day->schedule->events->where('day_of_week.value', $day->date->dayOfWeekIso)->keyBy('id');
        $marks = $day->marks()->lockForUpdate()->get();
        if ($events->count() !== $expected || ($marks->isEmpty()
            && in_array($day->status, [AttendanceDayStatus::Present, AttendanceDayStatus::Partial], true))) {
            return false;
        }
        foreach ($marks as $mark) {
            $event = $events->get($mark->attendance_schedule_event_id);
            if (! $event || $mark->status === AttendanceMarkStatus::Unmatched
                || $mark->event_type !== $event->event_type || ! $mark->recorded_at->isSameDay($day->date)) {
                return false;
            }
        }

        return true;
    }
}
