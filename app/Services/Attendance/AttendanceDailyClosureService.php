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
        $summary = new DailyClosureSummary($day->toDateString(), $classroomId);
        $candidates = Enrollment::query()->select('id')
            ->whereHas('academicYear', fn ($q) => $q->whereDate('start_date', '<=', $summary->date)
                ->whereDate('end_date', '>=', $summary->date))
            ->when($classroomId !== null, fn ($q) => $q->where('grade_section_id', $classroomId));

        foreach ($candidates->lazyById(100) as $candidate) {
            try {
                // Mantener el mismo orden de bloqueo que el registro QR y manual.
                $outcome = DB::transaction(fn () => $this->process(
                    $candidate->id, $day, $cutoff, $classroomId, $actor
                ), 3);
            } catch (Throwable $exception) {
                report($exception);
                $summary->failed($candidate->id);

                continue;
            }
            // Contabilizar una sola vez después de confirmar la transacción.
            $summary->record($candidate->id, $outcome);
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
