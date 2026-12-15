<?php

namespace App\Services\Attendance\Reports;

use App\Models\AttendanceDay;
use App\Models\GradeSection;
use App\Models\User;
use App\Services\Auth\AssistantAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class AttendanceReportScope
{
    public function __construct(private AssistantAccess $assistant) {}

    // Cada rol debe autorizar por sí solo el reporte, su alcance y el formato.
    private function institutional(User $user, string $report, ?string $format): bool
    {
        abort_unless($user->is_active && in_array($report, ReportPermissions::REPORTS, true), 403);
        $required = ['reportes.ver', 'reportes.'.$report];
        if ($format !== null) {
            abort_unless(in_array($format, ReportPermissions::FORMATS, true), 403);
            $required[] = 'reportes.exportar_'.$format;
        }
        $assigned = false;
        foreach ($user->roles()->where('guard_name', 'api')->with('permissions')->get() as $role) {
            $allowed = array_intersect(ReportPermissions::forRole($role->name), $role->permissions->pluck('name')->all());
            if (array_diff($required, $allowed)) {
                continue;
            }
            if (in_array('reportes.institucional', $allowed, true)) {
                return true;
            }
            if (in_array('reportes.asignados', $allowed, true) && $role->permissions->contains('name', 'asignaciones.propias')) {
                $assigned = true;
            }
        }
        abort_unless($assigned, 403);

        return false;
    }

    public function exportScope(User $user, string $report, string $format): string
    {
        return $this->institutional($user, $report, $format) ? 'institution' : 'assigned';
    }

    /** null representa alcance institucional. Una colección vacía no autoriza ninguna aula. */
    public function periods(User $user, string $report, string $from, string $to, ?string $format = null): ?Collection
    {
        if ($this->institutional($user, $report, $format)) {
            return null;
        }

        return $this->assistant->periods($user, $from, $to)
            ->get(['grade_section_id', 'start_date', 'end_date'])->groupBy('grade_section_id');
    }

    /** @return array{scope:string,rooms:Builder} */
    public function onDate(User $user, string $report, string $date, ?string $format = null): array
    {
        $all = $this->institutional($user, $report, $format);
        $rooms = $all ? GradeSection::query() : $this->assistant->classrooms($user, $date);
        $rooms->whereHas('academicYear', fn (Builder $year) => $year->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date));

        return ['scope' => $all ? 'institution' : 'assigned', 'rooms' => $rooms];
    }

    // En rangos, la asignación debe estar vigente el día de cada fila.
    public function days(User $user, string $report, ?string $format = null): Builder
    {
        return $this->institutional($user, $report, $format) ? AttendanceDay::query() : $this->assistant->days($user);
    }

    public function roomsBetween(?Collection $periods, string $from, string $to): Collection
    {
        $rooms = GradeSection::query()->with(['academicYear', 'grade.educationalLevel', 'section'])
            ->when($periods !== null, fn ($q) => $q->whereIn('id', $periods->keys()))
            ->whereHas('academicYear', fn ($q) => $q->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from))
            ->orderBy('id')->get()->map(function ($r) use ($periods, $from, $to) {
                $first = max($from, $r->academicYear->start_date->toDateString());
                $last = min($to, $r->academicYear->end_date->toDateString());
                if ($periods !== null && ! $periods[$r->id]->contains(fn ($p) => $p->start_date->toDateString() <= $last && (! $p->end_date || $p->end_date->toDateString() >= $first))) {
                    return null;
                }

                return ['id' => $r->id, 'year_id' => $r->academic_year_id, 'year' => $r->academicYear->name, 'level_id' => $r->grade->educational_level_id,
                    'level' => $r->grade->educationalLevel->name, 'grade_id' => $r->grade_id, 'grade' => $r->grade->name, 'section' => $r->section->name, 'shift' => $r->shift,
                    'from' => $first, 'to' => $last];
            })->filter()->values();

        return $rooms;
    }

    public function range(User $user, string $report, array $filters): array
    {
        $from = $filters['from'];
        $to = $filters['to'];
        $periods = $this->periods($user, $report, $from, $to);
        $rooms = $this->roomsBetween($periods, $from, $to);
        $year = (int) ($filters['academic_year_id'] ?? $rooms->sortByDesc('from')->first()['year_id'] ?? 0);
        $selected = $rooms->where('year_id', $year);
        foreach (['grade_section_id' => 'id', 'grade_id' => 'grade_id', 'educational_level_id' => 'level_id', 'shift' => 'shift'] as $filter => $key) {
            if (isset($filters[$filter])) {
                $selected = $selected->where($key, $filters[$filter]);
            }
        }
        abort_if($selected->isEmpty() && ($year || array_intersect(['grade_section_id', 'grade_id', 'educational_level_id', 'shift'], array_keys($filters))), 404);
        if ($year) {
            $filters['academic_year_id'] = $year;
            $filters['from'] = $selected->first()['from'];
            $filters['to'] = $selected->first()['to'];
        }

        return [$filters, $rooms, $selected, $year, $periods];
    }
}
