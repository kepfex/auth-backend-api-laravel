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

        return $this->execute($date, $classroomId, $actor, $actor ? 'manual' : 'automatic');
    }

    public function closeFromConsole(CarbonInterface $date, ?int $classroomId = null): DailyClosureSummary
    {
        return $this->execute($date, $classroomId, null, 'console');
    }

    public function preview(CarbonInterface $date, ?int $classroomId = null): DailyClosureSummary
    {
        $day = CarbonImmutable::parse($date->toDateString(), config('app.timezone'));
        $cutoff = CarbonImmutable::now(config('app.timezone'));
        $summary = new DailyClosureSummary($day->toDateString(), $classroomId);
        foreach ($this->candidates($summary) as $candidate) {
            try {
                $result = $this->previewCandidate($candidate, $day, $cutoff);
                $summary->record($candidate->id, $result);
            } catch (Throwable $error) {
                report($error);
                $summary->failed($candidate->id);
            }
        }

        return $summary;
    }

    /** Consulta una matrícula sin crear una ejecución ni adquirir bloqueos de escritura. */
    public function previewCandidate(Enrollment $candidate, CarbonImmutable $day, CarbonImmutable $cutoff): AttendanceDayStatus|string
    {
        return $this->process($candidate, $day, $cutoff, null, null);
    }

    private function candidates(DailyClosureSummary $summary): iterable
    {
        return Enrollment::query()->select('id', 'grade_section_id')
            ->whereHas('academicYear', fn ($q) => $q->whereDate('start_date', '<=', $summary->date)
                ->whereDate('end_date', '>=', $summary->date))
            ->when($summary->classroomId !== null, fn ($q) => $q->where('grade_section_id', $summary->classroomId))
            ->lazyById(100);
    }

    private function execute(CarbonInterface $date, ?int $classroomId, ?User $actor, string $source): DailyClosureSummary
    {
        $day = CarbonImmutable::parse($date->toDateString(), config('app.timezone'));
        $cutoff = CarbonImmutable::now(config('app.timezone'));
        $startNs = hrtime(true);
        $runId = $this->audit->start($day->toDateString(), $classroomId, $actor, $cutoff, $source);
        $summary = new DailyClosureSummary($day->toDateString(), $classroomId, $runId);
        try {
            foreach ($this->candidates($summary) as $candidate) {
                try {
                    $outcome = DB::transaction(function () use ($candidate, $day, $cutoff, $actor, $runId, $source) {
                        $result = $this->process($candidate, $day, $cutoff, $actor, $source);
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
        Enrollment $candidate, CarbonImmutable $date, CarbonImmutable $cutoff, ?User $actor, ?string $source
    ): AttendanceDayStatus|string {
        $write = $source !== null;
        $enrollment = Enrollment::query()->when($write, fn ($q) => $q->lockForUpdate())->find($candidate->id);
        if (! $enrollment || $enrollment->grade_section_id !== $candidate->grade_section_id) {
            return 'enrollment_changed';
        }
        $decision = $this->policy->assess($enrollment, $date, $cutoff);
        if (! $decision->ready()) {
            return $decision->reason;
        }
        $day = $enrollment->attendanceDays()->whereDate('date', $date->toDateString())->when($write, fn ($q) => $q->lockForUpdate())->first();
        if ($day?->isClosed()) {
            return 'already_closed';
        }
        if ($day && $day->attendance_schedule_id !== $decision->scheduleId) {
            return 'schedule_conflict';
        }
        if ($day && ! $this->consistentMarks($day, $decision->expectedEvents, $write)) {
            return 'marks_review';
        }
        if (! $write) {
            return $day ? $this->statuses->calculate($day, finalize: true) : AttendanceDayStatus::Absent;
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
            'closure_source' => $source,
            'closed_by_user_id' => $actor?->getKey(),
        ]);
        if (! $day->save()) {
            throw new RuntimeException('No se pudo guardar el cierre.');
        }

        return $day->status;
    }

    private function consistentMarks(AttendanceDay $day, int $expected, bool $write): bool
    {
        // Una marca sin evento nunca debe convertirse silenciosamente en ausencia.
        $events = $day->schedule->events->where('day_of_week.value', $day->date->dayOfWeekIso)->keyBy('id');
        $marks = $day->marks()->when($write, fn ($q) => $q->lockForUpdate())->get();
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
