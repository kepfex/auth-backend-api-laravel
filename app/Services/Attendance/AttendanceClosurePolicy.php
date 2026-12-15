<?php

namespace App\Services\Attendance;

use App\Data\Attendance\ClosureAssessment;
use App\Enums\AttendanceScheduleEventType;
use App\Enums\EnrollmentStatus;
use App\Models\Enrollment;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Diagnóstico de solo lectura. No crea jornadas ni modifica las marcaciones. */
final class AttendanceClosurePolicy
{
    public function __construct(private readonly ScheduleResolver $schedules) {}

    public function assess(Enrollment $enrollment, CarbonInterface $date, ?CarbonInterface $now = null): ClosureAssessment
    {
        $zone = config('app.timezone');
        // La fecha es un día del calendario escolar. El reloj sí representa un instante.
        $day = CarbonImmutable::parse($date->toDateString(), $zone);
        $clock = CarbonImmutable::instance($now ?? now())->setTimezone($zone);
        $existing = $enrollment->attendanceDays()->whereDate('date', $day->toDateString())->first();
        if ($existing?->isClosed()) {
            return new ClosureAssessment('already_closed', $existing->attendance_schedule_id);
        }
        if ($day->isAfter($clock)) {
            return new ClosureAssessment('future_date');
        }
        $year = $enrollment->academicYear;
        if (! $year || $day->lt($year->start_date) || $day->gt($year->end_date)) {
            return new ClosureAssessment('outside_academic_year');
        }
        if ($day->lt($enrollment->enrollment_date)) {
            return new ClosureAssessment('before_enrollment');
        }
        // Sin fecha efectiva de baja no se puede inferir la vigencia histórica.
        if ($enrollment->status !== EnrollmentStatus::Enrolled) {
            return new ClosureAssessment('enrollment_review');
        }
        $room = $enrollment->gradeSection;
        if (! $room?->is_active || $room->academic_year_id !== $year->id) {
            return new ClosureAssessment('classroom_review');
        }
        if ($enrollment->student?->status !== 'activo' || ! $enrollment->student->person?->is_active) {
            return new ClosureAssessment('student_review');
        }

        $resolution = $this->schedules->resolveDetailed($enrollment, $day);
        $schedule = $resolution->schedule;
        if (! $schedule) {
            return new ClosureAssessment($resolution->reason ?? 'no_schedule');
        }
        if ($existing && $existing->attendance_schedule_id !== $schedule->id) {
            return new ClosureAssessment('schedule_conflict', $existing->attendance_schedule_id);
        }
        $events = $schedule->events()->where('day_of_week', $day->dayOfWeekIso)->orderBy('sequence')->get();
        if ($events->isEmpty()) {
            return new ClosureAssessment($resolution->exception ? 'invalid_override' : 'no_events', $schedule->id);
        }
        $margin = filter_var(config('attendance.closure_margin_minutes'), FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => 1440]]);
        if ($margin === false) {
            return new ClosureAssessment('invalid_margin', $schedule->id);
        }
        $end = $previous = null;
        foreach ($events as $index => $event) {
            $type = $index % 2 ? AttendanceScheduleEventType::Exit : AttendanceScheduleEventType::Entry;
            $at = $day->setTimeFromTimeString($event->expected_time);
            if ($events->count() % 2 || $event->sequence !== $index + 1 || $event->event_type !== $type
                || ($previous && $at->lte($previous))) {
                return new ClosureAssessment('invalid_events', $schedule->id);
            }
            $previous = $at;
            $until = $at->addMinutes($event->window_after_minutes);
            if (! $end || $until->gt($end)) {
                $end = $until;
            }
        }
        // El kiosco admite el instante exacto del fin de ventana, incluso con margen cero.
        $closesAt = $margin === 0 ? $end->addSecond() : $end->addMinutes($margin);

        return new ClosureAssessment($clock->gte($closesAt) ? 'ready' : 'waiting',
            $schedule->id, $closesAt, $events->count());
    }
}
