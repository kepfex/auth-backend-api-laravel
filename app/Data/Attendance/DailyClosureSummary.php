<?php

namespace App\Data\Attendance;

use App\Enums\AttendanceDayStatus;

final class DailyClosureSummary
{
    public int $evaluated = 0;

    public int $present = 0;

    public int $partial = 0;

    public int $absent = 0;

    public int $skipped = 0;

    /** @var array<string, int> */
    public array $skippedByReason = [];

    /** @var array<int, string> Motivos que necesitan revisión por matrícula. */
    public array $issues = [];

    /** @var list<int> Matrículas cuya transacción falló. */
    public array $failedIds = [];

    public function __construct(
        public readonly string $date,
        public readonly ?int $classroomId,
        public readonly ?int $runId = null,
    ) {}

    public function record(int $id, AttendanceDayStatus|string $outcome): void
    {
        if (is_string($outcome)) {
            $this->skipped++;
            $this->skippedByReason[$outcome] = ($this->skippedByReason[$outcome] ?? 0) + 1;
            if (self::requiresReview($outcome)) {
                $this->issues[$id] = $outcome;
            }
        } else {
            match ($outcome) {
                AttendanceDayStatus::Present => $this->present++,
                AttendanceDayStatus::Partial => $this->partial++,
                AttendanceDayStatus::Absent => $this->absent++,
                AttendanceDayStatus::Pending => throw new \LogicException('Una jornada pendiente no está cerrada.'),
            };
        }
        $this->evaluated++;
    }

    public static function requiresReview(string $reason): bool
    {
        return ! in_array($reason, [
            'waiting', 'already_closed', 'future_date', 'non_working_day', 'no_events',
            'before_enrollment', 'outside_academic_year',
        ], true);
    }

    public function failed(int $id): void
    {
        $this->evaluated++;
        $this->failedIds[] = $id;
    }

    public function closed(): int
    {
        return $this->present + $this->partial + $this->absent;
    }
}
