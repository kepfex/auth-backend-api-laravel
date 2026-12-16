<?php

namespace App\Services\Attendance\Reports;

use App\Enums\AttendanceDayStatus;
use App\Enums\EnrollmentStatus;
use App\Models\AttendanceDay;
use App\Models\Enrollment;
use App\Models\GradeSection;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class AttendanceReportService
{
    public function __construct(private AttendanceReportScope $scope, private AttendanceClassificationService $classification) {}

    /** Los filtros llegan validados por la API. El servidor elige el permiso exigible. */
    public function summary(User $user, array $filters): array
    {
        return $this->aggregate($user, $filters);
    }

    public function daily(User $user, array $filters): array
    {
        $rows = new DailyReportRows($filters);
        $result = $this->aggregate($user, [
            ...$filters, 'from' => $filters['date'], 'to' => $filters['date'],
        ], $rows);

        return ['metrics' => $result['metrics'], ...$rows->page()];
    }

    public function individual(User $user, Enrollment $enrollment, string $from, string $to, ?int $level = null): array
    {
        $rows = new DailyReportRows([]);
        $result = $this->aggregate($user, [
            'student_id' => $enrollment->student_id, 'academic_year_id' => $enrollment->academic_year_id,
            ...($level ? ['educational_level_id' => $level] : []),
            'from' => $from, 'to' => $to,
        ], daily: $rows, history: $enrollment);

        return ['metrics' => $result['metrics'], 'days' => $rows->history($user, $result['scope'])];
    }

    public function monthly(User $user, int $year, int $room, string $from, string $to): array
    {
        $matrix = new MonthlyReportRows;
        $result = $this->aggregate($user, ['academic_year_id' => $year, 'grade_section_id' => $room,
            'from' => $from, 'to' => $to], monthly: $matrix);

        return ['metrics' => $result['metrics'], ...$matrix->result()];
    }

    public function monthlyDetail(User $user, int $year, int $room, string $date, int $enrollment): array
    {
        $daily = new DailyReportRows(['date' => $date]);
        $this->aggregate($user, ['academic_year_id' => $year, 'grade_section_id' => $room, 'from' => $date, 'to' => $date],
            daily: $daily, detailId: $enrollment);

        return $daily->page()['items'][0] ?? abort(404);
    }

    public function incidents(User $user, array $filters): array
    {
        $rows = new IncidentReportRows($filters);
        $result = $this->aggregate($user, $filters, incidents: $rows);

        return ['pending' => $result['metrics']['pending'], 'review' => $result['metrics']['review_count'], ...$rows->page()];
    }

    public function statistics(User $user, array $filters): array
    {
        $series = collect();
        $result = $this->aggregate($user, $filters, series: $series);

        return [
            'metrics' => $result['metrics'],
            'classrooms' => $result['rooms'],
            'timeline' => $series->map(fn (AttendanceMetrics $metrics, string $date) => [
                'date' => $date, 'metrics' => $metrics->summary(),
            ])->values(),
        ];
    }

    public function risk(User $user, array $filters): array
    {
        $risk = new RiskReportRows($filters);
        $this->aggregate($user, $filters, risk: $risk);

        return $risk->page();
    }

    private function aggregate(User $user, array $filters, ?DailyReportRows $daily = null, ?MonthlyReportRows $monthly = null, ?int $detailId = null, ?Enrollment $history = null, ?IncidentReportRows $incidents = null, ?Collection $series = null, ?RiskReportRows $risk = null): array
    {
        $from = $filters['from'];
        $to = $filters['to'];
        $year = (int) $filters['academic_year_id'];
        $report = isset($filters['student_id']) ? 'individual' : ($from === $to ? 'diario' : 'mensual');
        if ($monthly || $detailId !== null) {
            $report = 'mensual';
        }
        if ($incidents) {
            $report = 'incidencias';
        }
        if ($series !== null) {
            $report = 'estadisticas';
        }
        if ($risk !== null) {
            $report = 'riesgo';
        }
        $periods = $this->scope->periods($user, $report, $from, $to);
        $historyRooms = $history ? DB::table('attendance_closure_items')->where('enrollment_id', $history->id)
            ->whereIn('outcome', ['present', 'partial', 'absent'])->distinct()->pluck('grade_section_id')->push($history->grade_section_id) : null;
        $rooms = GradeSection::query()->when($historyRooms, fn ($q) => $q->whereIn('id', $historyRooms))->where('academic_year_id', $year)->with('grade:id,educational_level_id')
            ->when($periods !== null, fn ($q) => $q->whereIn('id', $periods->keys()))
            ->when($filters['grade_section_id'] ?? null, fn ($q, $id) => $q->whereKey($id))
            ->when($filters['shift'] ?? null, fn ($q, $shift) => $q->where('shift', $shift))
            ->when($filters['grade_id'] ?? null, fn ($q, $id) => $q->where('grade_id', $id))
            ->when($filters['educational_level_id'] ?? null, fn ($q, $id) => $q->whereHas('grade', fn ($grade) => $grade->where('educational_level_id', $id)))
            ->get()->keyBy('id');
        abort_if($rooms->isEmpty() && array_intersect(['grade_section_id', 'grade_id', 'educational_level_id', 'student_id'], array_keys($filters)), 404);
        $calendar = new ReportCalendar($year, $from, $to);
        $plans = [];
        $dates = [];
        for ($date = CarbonImmutable::parse($from); $date->toDateString() <= $to; $date = $date->addDay()) {
            $key = $date->toDateString();
            $dates[] = $key;
            $series?->put($key, new AttendanceMetrics);
            foreach ($rooms as $room) {
                if ($periods !== null && ! $periods[$room->id]->contains(fn ($p) => $date->gte($p->start_date) && (! $p->end_date || $date->lte($p->end_date)))) {
                    continue;
                }
                $plans[$room->id][$key] = $calendar->resolve($room, $date);
                $monthly?->column($key, $plans[$room->id][$key], $calendar->holiday($room, $date));
            }
        }

        // El aula de un cierre se conserva aunque después se edite la matrícula.
        $snapshot = DB::table('attendance_closure_items as i')->join('attendance_closure_runs as r', 'r.id', '=', 'i.run_id')
            ->whereBetween('r.attendance_date', [$from, $to])->whereIn('i.outcome', ['present', 'partial', 'absent']);
        $historicIds = (clone $snapshot)->whereIn('i.grade_section_id', $rooms->keys())->select('i.enrollment_id');
        $enrollments = Enrollment::query()->select('id', 'student_id', 'status', 'enrollment_date', 'grade_section_id')
            ->where('academic_year_id', $year)
            ->where(fn ($q) => $q->whereIn('grade_section_id', $rooms->keys())->orWhereIn('id', $historicIds))
            ->when($filters['student_id'] ?? null, fn ($q, $id) => $q->where('student_id', $id))
            ->when($detailId, fn ($q, $id) => $q->whereKey($id))
            ->with([($daily || $monthly || $incidents || $risk) ? 'student:id,person_id,status,student_code' : 'student:id,person_id,status',
                ($daily || $monthly || $incidents || $risk) ? 'student.person:id,is_active,paternal_surname,maternal_surname,first_names' : 'student.person:id,is_active',
                'attendanceDays' => fn ($q) => $q->select('id', 'date', 'enrollment_id', 'attendance_schedule_id', 'closed_at', 'status')
                    ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
                    ->with([$daily ? 'marks:id,attendance_day_id,status,attendance_schedule_event_id,event_type,recorded_at,difference_minutes,source' : 'marks:id,attendance_day_id,status', 'justifications:id,attendance_day_id,attendance_mark_id,status']),
            ]);

        $total = new AttendanceMetrics;
        $perRoom = [];
        $visible = false;
        $enrollments->chunkById(40, function ($batch) use ($snapshot, $plans, $rooms, $dates, $total, &$perRoom, &$visible, $periods, $daily, $monthly, $history, $incidents, $series, $risk) {
            $historical = [];
            foreach ((clone $snapshot)->whereIn('i.enrollment_id', $batch->modelKeys())->orderBy('i.id')
                ->get(['i.enrollment_id', 'r.attendance_date', 'i.grade_section_id']) as $item) {
                $historical[$item->enrollment_id][$item->attendance_date] ??= $item->grade_section_id;
            }
            foreach ($batch as $enrollment) {
                $days = $enrollment->attendanceDays->keyBy(fn ($day) => $day->date->toDateString());
                $start = $enrollment->enrollment_date->toDateString();
                foreach ($dates as $offset => $date) {
                    $day = $days->get($date);
                    $saved = $historical[$enrollment->id][$date] ?? null;
                    $roomId = $saved ?? $enrollment->grade_section_id;
                    if (! isset($plans[$roomId][$date])) {
                        continue;
                    }
                    if ($periods !== null && $day?->isClosed() && ! $saved) {
                        continue;
                    }
                    // Una fecha anterior al alta no demuestra que el alumno perteneciera al aula del auxiliar.
                    if ($periods !== null && ! $saved && ($date < $start || $enrollment->status !== EnrollmentStatus::Enrolled)) {
                        continue;
                    }
                    $visible = true;
                    $row = $this->classify($enrollment, $rooms[$roomId], $day, $plans[$roomId][$date], $date >= $start);
                    if ($daily && ! $daily->includeRow($enrollment, $roomId, $day, $plans[$roomId][$date], $row, $history ? $date : null)) {
                        continue;
                    }
                    $risk?->add($enrollment, $roomId, $date, $offset, $row);
                    $incidents?->add($enrollment, $roomId, $date, $row);
                    $monthly?->add($enrollment, $date, $row);
                    $series?->get($date)->add($row);
                    $total->add($row);
                    $perRoom[$roomId] ??= new AttendanceMetrics;
                    $perRoom[$roomId]->add($row);
                }
            }
        });
        abort_if(! $visible && isset($filters['student_id']), 404);
        ksort($perRoom);
        $rows = [];
        foreach ($perRoom as $id => $metrics) {
            $rows[] = ['grade_section_id' => $id, 'metrics' => $metrics->summary()];
        }

        return ['report' => $report, 'scope' => $periods === null ? 'institution' : 'assigned', 'academic_year_id' => $year,
            'from' => $from, 'to' => $to, 'metrics' => $total->summary(), 'rooms' => $rows];
    }

    private function classify(Enrollment $enrollment, GradeSection $room, ?AttendanceDay $day, int|string $plan, bool $enrolled): array
    {
        if ($day?->isClosed()) {
            if ($day->status === AttendanceDayStatus::Pending) {
                return ['review' => 'invalid_closed_status'];
            }

            return $this->classification->classify($day, true, true);
        }
        if (! $enrolled) {
            return $day ? ['review' => 'before_enrollment'] : $this->classification->classify(null, false, false);
        }
        if ($plan === 'NL') {
            return $day ? ['review' => 'schedule_conflict'] : $this->classification->classify(null, true, false);
        }
        if ($enrollment->status !== EnrollmentStatus::Enrolled) {
            return ['review' => 'enrollment_review'];
        }
        if (! $room->is_active) {
            return ['review' => 'classroom_review'];
        }
        if ($enrollment->student?->status !== 'activo' || ! $enrollment->student->person?->is_active) {
            return ['review' => 'student_review'];
        }
        if (is_string($plan)) {
            return ['review' => $plan];
        }
        if ($day && $day->attendance_schedule_id !== $plan) {
            return ['review' => 'schedule_conflict'];
        }

        return $this->classification->classify($day, true, true);
    }
}
