<?php

namespace App\Services\Attendance\Reports;

use App\Models\Enrollment;
use Illuminate\Support\Str;

final class IncidentReportRows
{
    private array $rows = [];

    private array $terms;

    public function __construct(private array $filters)
    {
        $this->terms = preg_split('/\s+/', Str::lower(Str::ascii($filters['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
    }

    public function add(Enrollment $enrollment, int $room, string $date, array $row): void
    {
        if (! ($row['countable'] ?? false)) {
            return;
        }
        $codes = array_column($row['incidents'], 'code');
        $codes[] = $row['code'];
        foreach ($codes as $code) {
            if (! in_array($code, ['T', 'TJ', 'F', 'FJ'], true)) {
                continue;
            }
            if (isset($this->filters['kind']) && $this->filters['kind'] !== $code[0]) {
                continue;
            }
            if (isset($this->filters['justified']) && (bool) $this->filters['justified'] !== str_ends_with($code, 'J')) {
                continue;
            }
            $id = $enrollment->student_id;
            if (! isset($this->rows[$id])) {
                $student = $enrollment->student;
                $person = $student->person;
                $name = trim($person->paternal_surname.' '.$person->maternal_surname).', '.$person->first_names;
                $text = Str::lower(Str::ascii($name.' '.$student->student_code));
                foreach ($this->terms as $term) {
                    if (! str_contains($text, $term)) {
                        return;
                    }
                }
                $this->rows[$id] = ['student_id' => $id, 'student_code' => $student->student_code, 'name' => $name,
                    'T' => 0, 'TJ' => 0, 'F' => 0, 'FJ' => 0, 'total' => 0, 'events' => []];
            }
            $this->rows[$id][$code]++;
            $this->rows[$id]['total']++;
            $this->rows[$id]['events'][] = ['date' => $date, 'room_id' => $room, 'code' => $code];
        }
    }

    public function page(): array
    {
        $list = collect($this->rows)->filter(fn ($item) => $item['total'] >= ($this->filters['minimum'] ?? 1))
            ->sortBy([['total', 'desc'], ['name', 'asc'], ['student_code', 'asc']]);
        $last = max(1, (int) ceil($list->count() / 15));
        $page = min($last, (int) ($this->filters['page'] ?? 1));
        $totals = [];
        foreach (['T', 'TJ', 'F', 'FJ'] as $code) {
            $totals[$code] = $list->sum($code);
        }

        return ['total' => $list->count(), 'totals' => $totals, 'page' => $page, 'last_page' => $last,
            'items' => (isset($this->filters['_export']) ? $list : $list->forPage($page, 15))->values()];
    }
}
