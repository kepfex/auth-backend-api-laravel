<?php

namespace App\Services\Attendance\Reports;

use App\Models\AttendanceDay;
use App\Models\AttendanceScheduleEvent;
use App\Models\Enrollment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DailyReportRows
{
    private array $rows = [];

    private array $terms;

    public function __construct(private array $filters)
    {
        $this->terms = preg_split('/\s+/', Str::lower(Str::ascii($filters['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
    }

    // Solo recibe jornadas que pasaron las comprobaciones de alcance del consolidado.
    public function includeRow(Enrollment $enrollment, int $room, ?AttendanceDay $day, int|string $plan, array $classification): bool
    {
        $code = $classification['code'] ?? 'REV';
        $incidents = array_column($classification['incidents'] ?? [], 'code');
        $filter = $this->filters['status'] ?? null;
        if ($filter && $code !== $filter && ! in_array($filter, $incidents, true)) {
            return false;
        }
        $student = $enrollment->student;
        $person = $student->person;
        $name = trim($person->paternal_surname.' '.$person->maternal_surname).', '.$person->first_names;
        $sort = Str::lower(Str::ascii($name));
        foreach ($this->terms as $term) {
            if (! str_contains($sort.' '.Str::lower($student->student_code), $term)) {
                return false;
            }
        }
        $this->rows[] = [
            'sort' => $sort, 'name' => $name, 'student_code' => $student->student_code, 'room_id' => $room,
            'code' => $code, 'review' => $classification['review'] ?? null, 'incidents' => $incidents,
            'day_id' => $day?->id, 'schedule' => $day?->attendance_schedule_id ?? (is_int($plan) ? $plan : null),
            'closed' => $day?->isClosed() ?? false,
            'marks' => $day?->marks->map(fn ($m) => [
                'event' => $m->attendance_schedule_event_id, 'type' => $m->event_type->value,
                'time' => $m->recorded_at->format('H:i:s'), 'source' => $m->source->label(),
                'status' => $m->status->value, 'minutes' => $m->difference_minutes,
                'justified' => $day->justifications->contains(fn ($j) => $j->attendance_mark_id == $m->id && $j->status->value === 'approved'),
            ])->all() ?? [],
        ];

        return true;
    }

    public function page(): array
    {
        $size = (int) ($this->filters['per_page'] ?? 10);
        $total = count($this->rows);
        $last = max(1, (int) ceil($total / $size));
        $page = min($last, (int) ($this->filters['page'] ?? 1));
        usort($this->rows, fn ($a, $b) => [$a['sort'], $a['student_code']] <=> [$b['sort'], $b['student_code']]);
        $slice = array_slice($this->rows, ($page - 1) * $size, $size);
        $events = AttendanceScheduleEvent::whereIn('attendance_schedule_id', array_unique(array_filter(array_column($slice, 'schedule'))))
            ->where('day_of_week', CarbonImmutable::parse($this->filters['date'])->dayOfWeekIso)
            ->orderBy('sequence')->get()->groupBy('attendance_schedule_id');
        $changes = DB::table('attendance_corrections')->whereIn('attendance_day_id', array_filter(array_column($slice, 'day_id')))
            ->selectRaw('attendance_day_id, count(*) as total')->groupBy('attendance_day_id')->pluck('total', 'attendance_day_id');
        foreach ($slice as &$row) {
            $row['corrections'] = (int) ($changes[$row['day_id']] ?? 0);
            $row['events'] = in_array($row['code'], ['NM', 'NL'], true) ? [] : ($events[$row['schedule']] ?? collect())->map(fn ($e) => [
                'id' => $e->id, 'type' => $e->event_type->value, 'expected' => substr($e->expected_time, 0, 5),
            ])->values()->all();
            unset($row['day_id'],$row['schedule'],$row['sort']);
        }

        return ['items' => $slice, 'total' => $total, 'page' => $page, 'last_page' => $last];
    }
}
