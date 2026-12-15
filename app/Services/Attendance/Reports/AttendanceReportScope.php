<?php

namespace App\Services\Attendance\Reports;

use App\Models\AttendanceDay;
use App\Models\GradeSection;
use App\Models\User;
use App\Services\Auth\AssistantAccess;
use Illuminate\Database\Eloquent\Builder;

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

    /** null representa alcance institucional. Una colección vacía no autoriza ninguna aula. */
    public function periods(User $user, string $report, string $from, string $to, ?string $format = null): ?\Illuminate\Support\Collection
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
}
