<?php

namespace App\Services\Attendance;

use App\Enums\AttendanceMarkSource;
use App\Enums\AttendanceMarkStatus;
use App\Models\AttendanceClosureItem;
use App\Models\AttendanceDay;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AttendanceCorrectionService
{
    public function __construct(private AttendanceMarkStatusCalculator $calculator, private AttendanceDayStatusService $statuses) {}

    public function handle(AttendanceClosureItem $item, User $actor, ?array $input): array
    {
        $run = $item->run;

        // La primera lectura de la transacción bloquea la jornada antes de consultar su versión.
        return DB::transaction(function () use ($run, $item, $actor, $input) {
            abort_if($run->status === 'running', 409, 'La ejecución sigue en curso.');
            $day = AttendanceDay::where('enrollment_id', $item->enrollment_id)
                ->whereDate('date', $run->attendance_date->toDateString())->whereNotNull('closed_at')
                ->lockForUpdate()->firstOrFail();
            $events = $day->schedule->events()->where('day_of_week', $day->date->dayOfWeekIso)->orderBy('sequence')->get()->keyBy('id');
            $marks = $day->marks()->lockForUpdate()->get()->keyBy('attendance_schedule_event_id');
            abort_if($events->isEmpty() || $marks->keys()->diff($events->keys())->isNotEmpty(), 409, 'Revisa el horario histórico de la jornada.');
            foreach ($marks as $eventId => $existing) {
                abort_if($existing->event_type !== $events[$eventId]->event_type
                    || ! $existing->recorded_at->isSameDay($day->date)
                    || $existing->status === AttendanceMarkStatus::Unmatched, 409, 'La marcación no coincide con el horario histórico.');
            }
            $audit = DB::table('attendance_corrections')->where('attendance_day_id', $day->id);
            $blocked = $day->justifications()->whereIn('status', ['pending', 'approved'])->exists();
            if ($input !== null) {
                abort_if($blocked, 409, 'La jornada tiene una justificación pendiente o aprobada.');
                abort_if((int) $audit->max('id') !== (int) $input['version'], 409, 'La jornada cambió. Vuelve a abrirla antes de corregir.');
                $event = $events->get($input['event_id']);
                if (! $event) {
                    throw ValidationException::withMessages(['event_id' => 'Selecciona un evento de esta jornada.']);
                }
                $at = CarbonImmutable::parse($day->date->toDateString().' '.$input['time'], config('app.timezone'));
                $expected = $at->setTimeFromTimeString($event->expected_time);
                if ($at->gt($day->closed_at) || $at->lt($expected->subMinutes($event->window_before_minutes)) || $at->gt($expected->addMinutes($event->window_after_minutes))) {
                    throw ValidationException::withMessages(['time' => 'La hora debe estar en la ventana del evento y antes del cierre.']);
                }
                foreach ($marks as $id => $other) {
                    if ($id == $event->id) {
                        continue;
                    }
                    $earlier = $events[$id]->sequence < $event->sequence;
                    if ($earlier ? $at->lte($other->recorded_at) : $at->gte($other->recorded_at)) {
                        throw ValidationException::withMessages(['time' => 'Las horas deben respetar el orden de los eventos.']);
                    }
                }
                $mark = $marks->get($event->id);
                if ($mark && $mark->recorded_at->format('H:i') === $input['time']) {
                    throw ValidationException::withMessages(['time' => 'La hora ya está registrada.']);
                }
                $before = $mark?->getRawOriginal();
                $previous = $day->status;
                $mark ??= $day->marks()->make();
                $mark->fill([
                    'attendance_schedule_event_id' => $event->id, 'event_type' => $event->event_type,
                    'recorded_at' => $at, 'recorded_by_user_id' => $actor->id, 'source' => AttendanceMarkSource::Manual,
                    'qr_card_id' => null, 'observation' => 'Corrección de jornada cerrada',
                    ...$this->calculator->calculate($event, $at),
                ]);
                throw_unless($mark->saveOrFail(), \RuntimeException::class, 'No se pudo guardar la marcación.');
                $marks->put($event->id, $mark);
                $day->status = $this->statuses->fromMarks($day, true);
                throw_unless($day->saveOrFail(), \RuntimeException::class, 'No se pudo recalcular la jornada.');
                DB::table('attendance_corrections')->insert([
                    'attendance_day_id' => $day->id, 'item_id' => $item->id, 'actor_id' => $actor->id, 'actor' => $actor->name,
                    'event' => $event->event_type->label().' '.substr($event->expected_time, 0, 5),
                    'reason' => $input['reason'], 'created_at' => now(),
                    'previous_status' => $previous->value, 'result_status' => $day->status->value,
                    'previous_mark' => $before ? json_encode($before, JSON_THROW_ON_ERROR) : null,
                    'result_mark' => json_encode($mark->getAttributes(), JSON_THROW_ON_ERROR),
                ]);
            }
            $history = $audit->orderByDesc('id')->get()->map(function ($row) {
                $old = $row->previous_mark ? json_decode($row->previous_mark, true, 512, JSON_THROW_ON_ERROR) : null;
                $new = json_decode($row->result_mark, true, 512, JSON_THROW_ON_ERROR);

                return ['id' => $row->id, 'actor' => $row->actor, 'reason' => $row->reason, 'event' => $row->event, 'at' => $row->created_at,
                    'before' => $row->previous_status, 'after' => $row->result_status,
                    'old_time' => $old ? substr($old['recorded_at'], 11, 8) : null, 'new_time' => substr($new['recorded_at'], 11, 8)];
            });
            $student = $day->enrollment->student;
            $person = $student->person;

            return [
                'date' => $day->date->toDateString(), 'status' => $day->status->value, 'original' => $item->outcome,
                'student' => trim($person->first_names.' '.$person->paternal_surname.' '.$person->maternal_surname).' · '.$student->student_code,
                'blocked' => $blocked, 'version' => $history->first()['id'] ?? 0, 'history' => $history,
                'events' => $events->values()->map(function ($event) use ($marks, $day) {
                    $expected = $day->date->toImmutable()->setTimeFromTimeString($event->expected_time);
                    $mark = $marks->get($event->id);

                    return ['id' => $event->id, 'label' => $event->event_type->label().' '.$expected->format('H:i'),
                        'start' => $expected->subMinutes($event->window_before_minutes)->format('H:i'),
                        'end' => $expected->addMinutes($event->window_after_minutes)->format('H:i'),
                        'time' => $mark?->recorded_at->format('H:i:s'), 'source' => $mark?->source->label()];
                }),
            ];
        }, 3);
    }
}
