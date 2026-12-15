<?php

namespace App\Services\Attendance\Reports;

use App\Enums\AttendanceJustificationStatus;
use App\Enums\EnrollmentStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class JustificationReport
{
    private const SIZE = 15;

    public function page(array $filters, Collection $rooms, ?Collection $periods): array
    {
        // El primer cierre válido fija el aula incluso tras un traslado o reproceso.
        $first = DB::table('attendance_closure_items as i')
            ->join('attendance_closure_runs as r', 'r.id', '=', 'i.run_id')
            ->whereBetween('r.attendance_date', [$filters['from'], $filters['to']])
            ->whereIn('i.outcome', ['present', 'partial', 'absent'])
            ->groupBy('i.enrollment_id', 'r.attendance_date')
            ->selectRaw('i.enrollment_id, r.attendance_date, MIN(i.id) as item_id');

        $query = DB::table('attendance_justifications as j')
            ->join('attendance_days as d', 'd.id', '=', 'j.attendance_day_id')
            ->join('enrollments as e', 'e.id', '=', 'd.enrollment_id')
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->join('persons as p', 'p.id', '=', 's.person_id')
            ->leftJoinSub($first, 'snap', fn ($join) => $join->on('snap.enrollment_id', '=', 'e.id')
                ->on('snap.attendance_date', '=', DB::raw('DATE(d.date)')))
            ->leftJoin('attendance_closure_items as saved', 'saved.id', '=', 'snap.item_id')
            ->leftJoin('attendance_marks as m', fn ($join) => $join->on('m.id', '=', 'j.attendance_mark_id')->on('m.attendance_day_id', '=', 'd.id'))
            ->where('e.academic_year_id', $filters['academic_year_id'])
            ->whereDate('d.date', '>=', $filters['from'])->whereDate('d.date', '<=', $filters['to'])
            ->whereIn(DB::raw('COALESCE(saved.grade_section_id, e.grade_section_id)'), $rooms->pluck('id'))
            ->when(isset($filters['status']), fn ($q) => $q->where('j.status', $filters['status']))
            ->when(($filters['target'] ?? null) === 'mark', fn ($q) => $q->whereNotNull('j.attendance_mark_id'))
            ->when(($filters['target'] ?? null) === 'day', fn ($q) => $q->whereNull('j.attendance_mark_id'))
            ->select(['j.id', 'j.status', 'j.created_at', 'j.reviewed_at', 'j.attendance_mark_id',
                's.id as student_id', 's.student_code', 'p.paternal_surname', 'p.maternal_surname', 'p.first_names',
                'd.closed_at', 'd.status as day_status', 'm.status as mark_status', 'm.recorded_at'])
            ->selectRaw('DATE(d.date) as attendance_date, COALESCE(saved.grade_section_id,e.grade_section_id) as room_id')
            ->orderByRaw("CASE WHEN j.status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('d.date')->orderByDesc('j.id');

        if ($periods !== null) {
            $query->where(fn ($q) => $q->whereNotNull('saved.id')
                ->orWhere(fn ($open) => $open->whereNull('d.closed_at')
                    ->where('e.status', EnrollmentStatus::Enrolled->value)
                    ->whereRaw('DATE(d.date) >= DATE(e.enrollment_date)')));
        }

        $terms = preg_split('/\s+/', Str::lower(Str::ascii($filters['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
        $counts = array_fill_keys(AttendanceJustificationStatus::values(), 0);
        $size = isset($filters['_export']) ? PHP_INT_MAX : self::SIZE;
        $page = (int) ($filters['page'] ?? 1);
        $items = [];
        $total = 0;
        foreach ($query->cursor() as $row) {
            $date = $row->attendance_date;
            if ($periods !== null && ! $periods->get($row->room_id, collect())->contains(
                fn ($a) => $a->start_date->toDateString() <= $date && (! $a->end_date || $a->end_date->toDateString() >= $date))) {
                continue;
            }
            $name = trim($row->paternal_surname.' '.$row->maternal_surname).', '.$row->first_names;
            $text = Str::lower(Str::ascii($name.' '.$row->student_code));
            foreach ($terms as $term) {
                if (! str_contains($text, $term)) {
                    continue 2;
                }
            }
            $counts[$row->status]++;
            $total++;
            // Conserva la página pedida o la última si cambió el total.
            if ($total > $page * $size) {
                continue;
            }
            if (($total - 1) % $size === 0) {
                $items = [];
            }
            $items[] = ['id' => $row->id, 'name' => $name, 'student_id' => $row->student_id,
                'student_code' => $row->student_code, 'room_id' => $row->room_id, 'date' => $date,
                'target' => $row->attendance_mark_id ? 'mark' : 'day',
                'incident' => $row->attendance_mark_id ? $row->mark_status : $row->day_status,
                'time' => $row->recorded_at ? substr($row->recorded_at, 11, 5) : null,
                'closed' => $row->closed_at !== null, 'status' => $row->status,
                'submitted_at' => $row->created_at, 'reviewed_at' => $row->reviewed_at];
        }
        $last = max(1, (int) ceil($total / $size));

        return ['total' => $total, 'counts' => $counts, 'page' => min($page, $last), 'last_page' => $last, 'items' => $items];
    }
}
