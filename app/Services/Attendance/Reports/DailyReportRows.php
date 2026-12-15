<?php

namespace App\Services\Attendance\Reports;

use App\Models\AttendanceDay;
use App\Models\AttendanceScheduleEvent;
use App\Models\Enrollment;
use App\Models\GradeSection;
use App\Models\User;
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
    public function includeRow(Enrollment $enrollment, int $room, ?AttendanceDay $day, int|string $plan, array $classification, ?string $date = null): bool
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
            ...($date ? ['date' => $date] : []),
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

    /** Solo se consultan expedientes de jornadas que ya pasaron el alcance individual. */
    public function history(User $user, string $scope): array
    {
        $ids = array_values(array_filter(array_column($this->rows, 'day_id')));
        $rooms = GradeSection::with(['grade.educationalLevel', 'section'])->whereIn('id', array_unique(array_column($this->rows, 'room_id')))->get()->keyBy('id');
        $events = AttendanceScheduleEvent::whereIn('attendance_schedule_id', array_unique(array_filter(array_column($this->rows, 'schedule'))))
            ->orderBy('sequence')->get()->groupBy(fn ($e) => $e->attendance_schedule_id.'-'.$e->day_of_week->value);
        $canJustify = $user->roles()->where('guard_name', 'api')->with('permissions')->get()->contains(function ($role) use ($scope) {
            $required = ['reportes.ver', 'reportes.individual', 'reportes.justificaciones', $scope === 'assigned' ? 'reportes.asignados' : 'reportes.institucional'];
            $allowed = array_intersect(ReportPermissions::forRole($role->name), $role->permissions->pluck('name')->all());

            return ! array_diff($required, $allowed);
        });
        $canAudit = $user->can('cierres.reprocesar') && $user->can('cierres.ver_errores') && $user->can('cierres.ver') && $user->can('asistencia.ver');
        $justifications = $canJustify ? DB::table('attendance_justifications')->whereIn('attendance_day_id', $ids)
            ->get(['attendance_day_id', 'attendance_mark_id', 'status'])->groupBy('attendance_day_id') : collect();
        $changes = $canAudit ? DB::table('attendance_corrections')->whereIn('attendance_day_id', $ids)
            ->orderByDesc('id')->get(['attendance_day_id', 'event', 'previous_status', 'result_status', 'created_at', 'previous_mark', 'result_mark'])->groupBy('attendance_day_id') : collect();
        $days = [];
        foreach ($this->rows as $row) {
            $id = $row['day_id'];
            $room = $rooms[$row['room_id']];
            $row['room'] = ['id' => $room->id, 'grade' => $room->grade->name, 'level' => $room->grade->educationalLevel->name, 'section' => $room->section->name, 'shift' => $room->shift];
            $key = $row['schedule'].'-'.CarbonImmutable::parse($row['date'])->dayOfWeekIso;
            $row['events'] = in_array($row['code'], ['NM', 'NL'], true) ? [] : ($events[$key] ?? collect())->map(fn ($e) => [
                'id' => $e->id, 'type' => $e->event_type->value, 'expected' => substr($e->expected_time, 0, 5),
            ])->values()->all();
            $row['justifications'] = $canJustify ? ($justifications[$id] ?? collect())->map(fn ($j) => ['status' => $j->status, 'target' => $j->attendance_mark_id ? 'Marca' : 'Jornada'])->values()->all() : null;
            $row['changes'] = $canAudit ? ($changes[$id] ?? collect())->map(function ($change) {
                $old = json_decode($change->previous_mark ?? 'null', true);
                $new = json_decode($change->result_mark, true);

                return ['event' => $change->event, 'before' => $change->previous_status, 'after' => $change->result_status, 'at' => $change->created_at,
                    'old_time' => isset($old['recorded_at']) ? substr($old['recorded_at'], 11, 8) : null,
                    'new_time' => substr($new['recorded_at'], 11, 8)];
            })->values()->all() : null;
            $row['corrections'] = count($row['changes'] ?? []);
            unset($row['sort'],$row['schedule'],$row['day_id'],$row['student_code'],$row['name'],$row['room_id']);
            $days[] = $row;
        }

        return $days;
    }

    public function page(): array
    {
        $size = (int) ($this->filters['per_page'] ?? 10);
        $total = count($this->rows);
        $last = max(1, (int) ceil($total / $size));
        $page = min($last, (int) ($this->filters['page'] ?? 1));
        usort($this->rows, fn ($a, $b) => [$a['sort'], $a['student_code']] <=> [$b['sort'], $b['student_code']]);
        $slice = isset($this->filters['_export']) ? $this->rows : array_slice($this->rows, ($page - 1) * $size, $size);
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
