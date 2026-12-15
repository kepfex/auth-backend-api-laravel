<?php

namespace App\Services\Attendance\Reports;

use App\Models\Enrollment;
use Illuminate\Support\Str;

final class MonthlyReportRows
{
    private array $columns = [];

    private array $rows = [];

    public function column(string $date, int|string $plan, ?string $holiday): void
    {
        $this->columns[$date] = ['date' => $date, 'holiday' => $holiday, 'non_working' => $plan === 'NL', 'metrics' => new AttendanceMetrics];
    }

    public function add(Enrollment $enrollment, string $date, array $row): void
    {
        $id = $enrollment->id;
        if (! isset($this->rows[$id])) {
            $student = $enrollment->student;
            $person = $student->person;
            $this->rows[$id] = ['enrollment_id' => $id, 'student_code' => $student->student_code,
                'name' => trim($person->paternal_surname.' '.$person->maternal_surname).', '.$person->first_names,
                'metrics' => new AttendanceMetrics, 'cells' => []];
        }
        $this->rows[$id]['cells'][$date] = ['code' => $row['code'] ?? 'REV', 'incidents' => array_column($row['incidents'] ?? [], 'code')];
        $this->rows[$id]['metrics']->add($row);
        $this->columns[$date]['metrics']->add($row);
    }

    public function result(): array
    {
        $finish = function (array $item): array {
            $item['metrics'] = $item['metrics']->summary();

            return $item;
        };
        $students = collect($this->rows)->sortBy(fn ($r) => Str::lower(Str::ascii($r['name'])).' '.$r['student_code'])->values();

        return ['columns' => array_map($finish, array_values($this->columns)), 'students' => $students->map($finish)->all()];
    }
}
