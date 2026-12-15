<?php

namespace App\Services\Attendance\Reports;

use App\Models\Enrollment;
use Illuminate\Support\Str;

final class RiskReportRows
{
    private array $rows = [];

    private array $limits;

    private array $terms;

    public function __construct(private array $filters)
    {
        $defaults = ['streak' => 3, 'late' => 3, 'presence' => 85, 'min_days' => 5];
        $this->limits = array_map('intval', array_intersect_key($filters, $defaults) + $defaults);
        $this->terms = preg_split('/\s+/', Str::lower(Str::ascii($filters['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
    }

    public function add(Enrollment $e, int $room, string $date, int $offset, array $day): void
    {
        $id = $e->student_id;
        if (! isset($this->rows[$id])) {
            $student = $e->student;
            $person = $student->person;
            $this->rows[$id] = ['student_id' => $id, 'student_code' => $student->student_code,
                'name' => trim($person->paternal_surname.' '.$person->maternal_surname).', '.$person->first_names,
                'closed' => 0, 'present' => 0, 'justified' => 0, 'pending' => 0, 'review' => 0, 'late' => 0,
                'streak' => 0, 'start' => null, 'end' => null, 'events' => [], 'offset' => -1, 'run' => 0, 'since' => null];
        }
        $r = &$this->rows[$id];
        // Una fecha fuera del alcance corta la secuencia. Un día no lectivo visible es neutro.
        if ($offset !== $r['offset'] + 1) {
            $r['run'] = 0;
        }
        $r['offset'] = $offset;
        $code = $day['code'] ?? 'REV';
        if ($code === 'NL') {
            return;
        }
        if ($code !== 'F') {
            $r['run'] = 0;
        }
        if (! ($day['countable'] ?? false)) {
            if ($code === 'PE') {
                $r['pending']++;
            }
            if ($code === 'REV') {
                $r['review']++;
            }

            return;
        }
        $r['closed']++;
        $r['room_id'] = $room;
        $r['last_closed'] = $date;
        if ($code === 'F') {
            if (! $r['run']) {
                $r['since'] = $date;
            }
            $r['run']++;
            if ($r['run'] >= $r['streak']) {
                $r['streak'] = $r['run'];
                $r['start'] = $r['since'];
                $r['end'] = $date;
            }
        } elseif ($code === 'FJ') {
            $r['justified']++;
        } else {
            $r['present']++;
        }
        $late = count(array_filter($day['incidents'], fn ($item) => $item['code'] === 'T'));
        $r['late'] += $late;
        if ($late || in_array($code, ['F', 'FJ'], true)) {
            $r['events'][] = ['date' => $date, 'room_id' => $room, 'code' => $code, 'late' => $late];
        }
    }

    public function page(): array
    {
        $list = [];
        $counts = ['streak' => 0, 'late' => 0, 'presence' => 0];
        $l = $this->limits;
        $evaluated = 0;
        foreach ($this->rows as $r) {
            if (! $r['closed']) {
                continue;
            }
            $text = Str::lower(Str::ascii($r['name'].' '.$r['student_code']));
            foreach ($this->terms as $term) {
                if (! str_contains($text, $term)) {
                    continue 2;
                }
            }
            $evaluated++;
            $flags = array_keys(array_filter([
                'streak' => $r['streak'] >= $l['streak'],
                'late' => $r['late'] >= $l['late'],
                'presence' => $r['closed'] >= $l['min_days'] && 100 * $r['present'] < $l['presence'] * $r['closed'],
            ]));
            if (! $flags || (isset($this->filters['criterion']) && ! in_array($this->filters['criterion'], $flags, true))) {
                continue;
            }
            foreach ($flags as $flag) {
                $counts[$flag]++;
            }
            unset($r['run'],$r['since'],$r['offset']);
            $list[] = $r + ['flags' => $flags, 'presence' => round(100 * $r['present'] / $r['closed'], 2)];
        }
        usort($list, fn ($a, $b) => count($b['flags']) <=> count($a['flags']) ?: $a['presence'] <=> $b['presence'] ?: strcmp($a['student_code'], $b['student_code']));
        $last = max(1, (int) ceil(count($list) / 15));
        $page = min($last, (int) ($this->filters['page'] ?? 1));

        return ['limits' => $l, 'evaluated' => $evaluated, 'counts' => $counts, 'total' => count($list), 'page' => $page, 'last_page' => $last, 'items' => isset($this->filters['_export']) ? $list : array_slice($list, ($page - 1) * 15, 15)];
    }
}
