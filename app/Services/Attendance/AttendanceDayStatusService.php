<?php

namespace App\Services\Attendance;

use App\Enums\AttendanceDayStatus;
use App\Models\AttendanceDay;

class AttendanceDayStatusService
{
    public function recalculate(
        AttendanceDay $attendanceDay,
        bool $finalize = false
    ): AttendanceDay {
        if ($attendanceDay->isClosed()) {
            return $attendanceDay;
        }

        return $this->setStatus($attendanceDay, $this->calculate($attendanceDay, $finalize));
    }

    /** Calcula el estado sin persistirlo, también para la vista previa del cierre. */
    public function calculate(AttendanceDay $attendanceDay, bool $finalize = false): AttendanceDayStatus
    {
        if ($attendanceDay->isClosed()) {
            return $attendanceDay->status;
        }

        return $this->fromMarks($attendanceDay, $finalize);
    }

    public function fromMarks(AttendanceDay $attendanceDay, bool $finalize): AttendanceDayStatus
    {
        $attendanceDay->loadMissing('schedule.events');
        $weekday = $attendanceDay->date->dayOfWeekIso;
        $expected = $attendanceDay->schedule->events
            ->filter(fn ($event) => $event->day_of_week->value === $weekday)
            ->pluck('id');
        if ($expected->isEmpty()) {
            return AttendanceDayStatus::Pending;
        }

        $matched = $attendanceDay->marks()->whereIn('attendance_schedule_event_id', $expected)->count();

        return match (true) {
            $matched >= $expected->count() => AttendanceDayStatus::Present,
            $matched > 0 => AttendanceDayStatus::Partial,
            $finalize => AttendanceDayStatus::Absent,
            default => AttendanceDayStatus::Pending,
        };
    }

    public function finalize(
        AttendanceDay $attendanceDay
    ): AttendanceDay {
        return $this->recalculate(
            $attendanceDay,
            true
        );
    }

    private function setStatus(
        AttendanceDay $attendanceDay,
        AttendanceDayStatus $status
    ): AttendanceDay {
        if (
            $attendanceDay->status ===
            $status
        ) {
            return $attendanceDay;
        }

        $attendanceDay->status =
            $status;

        $attendanceDay->save();

        return $attendanceDay;
    }
}
