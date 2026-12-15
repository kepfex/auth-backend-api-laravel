<?php

namespace App\Services\Attendance\Reports;

/** Una observación por matrícula y fecha. Las incidencias no incrementan las jornadas. */
final class AttendanceMetrics
{
    private array $days = ['A' => 0, 'P' => 0, 'PJ' => 0, 'F' => 0, 'FJ' => 0, 'PE' => 0, 'NL' => 0, 'NM' => 0];

    private array $incidents = ['T' => 0, 'TJ' => 0, 'SA' => 0];

    private int $justifiedEarly = 0;

    private array $review = [];

    public function add(array $row): void
    {
        if (isset($row['review'])) {
            $key = $row['review'];
            $this->review[$key] = ($this->review[$key] ?? 0) + 1;

            return;
        }
        $this->days[$row['code']]++;
        foreach ($row['incidents'] as $incident) {
            $this->incidents[$incident['code']]++;
            if ($incident['code'] === 'SA' && $incident['justified']) {
                $this->justifiedEarly++;
            }
        }
    }

    public function summary(): array
    {
        $complete = $this->days['A'];
        $presence = $complete + $this->days['P'] + $this->days['PJ'];
        $absent = $this->days['F'] + $this->days['FJ'];
        $closed = $presence + $absent;
        $percent = fn (int $count) => $closed ? round(100 * $count / $closed, 2) : null;

        return [
            'school_days' => $closed + $this->days['PE'], 'closed' => $closed, 'pending' => $this->days['PE'],
            'complete' => $complete, 'partial' => $presence - $complete, 'absent' => $absent,
            'days' => $this->days, 'incidents' => $this->incidents, 'justified_early_exits' => $this->justifiedEarly,
            'review_count' => array_sum($this->review), 'review_reasons' => (object) $this->review,
            'percentages' => ['complete' => $percent($complete), 'presence' => $percent($presence), 'absence' => $percent($absent)],
        ];
    }
}
