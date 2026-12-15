<?php

namespace App\Data\Attendance;

use Carbon\CarbonImmutable;

final readonly class ClosureAssessment
{
    public function __construct(
        public string $reason,
        public ?int $scheduleId = null,
        public ?CarbonImmutable $closesAt = null,
        public int $expectedEvents = 0,
    ) {}

    public function ready(): bool
    {
        return $this->reason === 'ready';
    }
}
