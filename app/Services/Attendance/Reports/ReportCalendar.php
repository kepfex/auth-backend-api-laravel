<?php

namespace App\Services\Attendance\Reports;

use App\Enums\AttendanceCalendarExceptionType;
use App\Enums\AttendanceScheduleEventType;
use App\Enums\AttendanceScheduleType;
use App\Models\AttendanceCalendarException;
use App\Models\AttendanceSchedule;
use App\Models\GradeSection;
use Carbon\CarbonImmutable;

/** Calendario de una consulta. Misma prioridad que ScheduleResolver, sin consultas por jornada. */
final class ReportCalendar
{
    private array $exceptions = [];

    private array $regular = [];

    public function __construct(int $year, string $from, string $to)
    {
        $exceptions = AttendanceCalendarException::where('academic_year_id', $year)->where('is_active', true)
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->with('overrideSchedule.events')->get();
        foreach ($exceptions as $e) {
            $this->exceptions[$e->date->toDateString()][$e->educational_level_id ?? 0][$e->grade_section_id ?? 0] ??= $e;
        }
        $schedules = AttendanceSchedule::where('academic_year_id', $year)->where('is_active', true)
            ->where('schedule_type', AttendanceScheduleType::Regular->value)
            ->whereDate('valid_from', '<=', $to)->whereDate('valid_until', '>=', $from)
            ->with('events')->orderByDesc('valid_from')->get();
        foreach ($schedules as $s) {
            $this->regular[$s->educational_level_id][$s->grade_section_id ?? 0][] = $s;
        }
    }

    private function exception(GradeSection $room, CarbonImmutable $date): ?AttendanceCalendarException
    {
        $level = $room->grade->educational_level_id;
        $map = $this->exceptions[$date->toDateString()] ?? [];

        return $map[$level][$room->id] ?? $map[$level][0] ?? $map[0][0] ?? null;
    }

    public function holiday(GradeSection $room, CarbonImmutable $date): ?string
    {
        $exception = $this->exception($room, $date);

        return $exception?->type === AttendanceCalendarExceptionType::NonWorking ? $exception->name : null;
    }

    /** Devuelve el horario lectivo, un motivo de revisión o NL. */
    public function resolve(GradeSection $room, CarbonImmutable $date): int|string
    {
        $level = $room->grade->educational_level_id;
        $exception = $this->exception($room, $date);
        if ($exception?->type === AttendanceCalendarExceptionType::NonWorking) {
            return 'NL';
        }
        $schedule = null;
        if ($exception) {
            $schedule = $exception->overrideSchedule;
            if (! $schedule?->is_active) {
                return 'inactive_override_schedule';
            }
        } else {
            foreach ([$room->id, 0] as $id) {
                foreach ($this->regular[$level][$id] ?? [] as $candidate) {
                    if ($date->betweenIncluded($candidate->valid_from, $candidate->valid_until)) {
                        $schedule = $candidate;
                        break 2;
                    }
                }
            }
        }
        if (! $schedule) {
            return 'no_schedule';
        }
        $events = $schedule->events->filter(fn ($e) => $e->day_of_week->value === $date->dayOfWeekIso)->values();
        if ($events->isEmpty()) {
            return $exception ? 'invalid_override' : 'NL';
        }
        $previous = null;
        foreach ($events as $index => $event) {
            $type = $index % 2 ? AttendanceScheduleEventType::Exit : AttendanceScheduleEventType::Entry;
            if ($events->count() % 2 || $event->sequence !== $index + 1 || $event->event_type !== $type
                || ($previous !== null && $event->expected_time <= $previous)) {
                return 'invalid_events';
            }
            $previous = $event->expected_time;
        }

        return $schedule->id;
    }
}
