<?php

namespace App\Services\Auth;

use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\GradeSection;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class AssistantAccess
{
    private function employee(User $user): Employee
    {
        abort_unless($user->can('asignaciones.propias'), 403);
        $person = $user->person;
        $employee = $person?->employee;
        abort_unless($person?->is_active && $employee?->is_active, 403);
        abort_unless($employee->positions()
            ->where('positions.code', 'AUXILIAR_EDUCACION')
            ->where('positions.is_active', true)->exists(), 403);

        return $employee;
    }

    public function periods(User $user, string $from, string $to): Builder
    {
        return \App\Models\AssistantAssignment::query()
            ->where('employee_id', $this->employee($user)->id)
            ->where('is_active', true)
            ->whereDate('start_date', '<=', $to)
            ->where(fn (Builder $q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $from));
    }

    public function classrooms(User $user, string $date): Builder
    {
        $employee = $this->employee($user);

        return GradeSection::whereHas('assistantAssignments', fn (Builder $query) =>
            $query->where('employee_id', $employee->id)->effectiveOn($date)
        );
    }

    public function days(User $user): Builder
    {
        $employee = $this->employee($user);

        // Cada jornada se compara con el período que le correspondía a su aula.
        return AttendanceDay::whereHas('enrollment.gradeSection.assistantAssignments',
            fn (Builder $query) => $query->where('employee_id', $employee->id)
                ->where('assistant_assignments.is_active', true)
                ->whereRaw('DATE(assistant_assignments.start_date) <= DATE(attendance_days.date)')
                ->where(fn (Builder $period) => $period->whereNull('end_date')
                    ->orWhereRaw('DATE(assistant_assignments.end_date) >= DATE(attendance_days.date)'))
        );
    }

    public function checkDay(User $user, int $id): void
    {
        abort_unless($this->days($user)->whereKey($id)->exists(), 404);
    }
}
