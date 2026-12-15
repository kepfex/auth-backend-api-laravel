<?php

namespace Tests\Feature;

use App\Models\AttendanceCalendarException;
use App\Models\AttendanceDay;
use App\Models\AttendanceSchedule;
use App\Models\Enrollment;
use App\Models\GradeSection;
use App\Models\Person;
use App\Models\User;
use App\Services\Attendance\AttendanceDailyClosureService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AttendanceDailyClosureTest extends TestCase
{
    use RefreshDatabase;

    private AttendanceDailyClosureService $service;

    private AttendanceSchedule $schedule;

    private GradeSection $room;

    private CarbonImmutable $date;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->date = CarbonImmutable::parse('2026-12-10', 'America/Lima');
        $this->travelTo($this->date->setTime(18, 0));
        config(['attendance.closure_margin_minutes' => 15]);
        $this->seed();
        Queue::fake();
        $this->room = GradeSection::firstOrFail();
        $this->service = app(AttendanceDailyClosureService::class);
        $this->schedule = AttendanceSchedule::create([
            'academic_year_id' => $this->room->academic_year_id,
            'educational_level_id' => $this->room->grade->educational_level_id,
            'name' => 'Regular', 'valid_from' => '2026-03-01', 'valid_until' => '2026-12-20',
            'schedule_type' => 'regular', 'is_active' => true,
        ]);
        $this->events(['07:30', '13:00']);
    }

    private function events(array $times, int $offset = 0): void
    {
        foreach ($times as $i => $time) {
            $this->schedule->events()->create([
                'day_of_week' => 4, 'sequence' => $offset + $i + 1, 'event_type' => $i % 2 ? 'exit' : 'entry',
                'expected_time' => $time.':00', 'window_after_minutes' => 30,
            ]);
        }
    }

    private function enroll(?GradeSection $room = null): Enrollment
    {
        $room ??= $this->room;
        $n = ++$this->sequence;
        $student = Person::create([
            'document_type' => 'DNI', 'document_number' => (string) (20000000 + $n),
            'first_names' => 'Ana', 'paternal_surname' => 'Uno', 'maternal_surname' => 'Dos',
        ])->student()->create(['student_code' => sprintf('A26%05d', $n)]);

        return $room->enrollments()->create([
            'academic_year_id' => $room->academic_year_id, 'student_id' => $student->id,
            'enrollment_date' => '2026-03-10', 'status' => 'matriculado',
        ]);
    }

    private function marked(int $count): AttendanceDay
    {
        $day = $this->enroll()->attendanceDays()->create([
            'date' => $this->date, 'attendance_schedule_id' => $this->schedule->id,
            'status' => 'pending', 'observation' => 'Conservar',
        ]);
        foreach ($this->schedule->events()->get()->take($count) as $i => $event) {
            $day->marks()->create([
                'attendance_schedule_event_id' => $event->id, 'event_type' => $event->event_type,
                'recorded_at' => $this->date->setTimeFromTimeString($event->expected_time)->addMinutes($i ? 0 : 10),
                'status' => $i ? 'on_time' : 'late', 'source' => $i ? 'manual' : 'qr',
            ]);
        }

        return $day;
    }

    public function test_closes_mixed_roster_without_fabricating_marks_or_sending_push(): void
    {
        $absent = $this->enroll();
        $empty = $this->marked(0);
        $partial = $this->marked(1);
        $full = $this->marked(2);
        $before = $full->marks()->get()->toArray();
        $result = $this->service->close($this->date);
        $this->assertSame(4, $result->evaluated);
        $this->assertSame(4, $result->closed());
        $this->assertSame([2, 1, 1], [$result->absent, $result->partial, $result->present]);
        $this->assertSame([], $result->failedIds);
        $this->assertDatabaseHas('attendance_days', ['enrollment_id' => $absent->id, 'status' => 'absent',
            'closure_source' => 'automatic', 'closed_by_user_id' => null]);
        $this->assertSame('absent', $empty->fresh()->status->value);
        $this->assertSame('partial', $partial->fresh()->status->value);
        $this->assertSame('present', $full->fresh()->status->value);
        $this->assertSame('Conservar', $full->fresh()->observation);
        $this->assertSame($before, $full->marks()->get()->toArray());
        $this->assertDatabaseCount('attendance_marks', 3);
        $this->assertSame(4, AttendanceDay::whereNotNull('closed_at')->count());
        Queue::assertNothingPushed();
    }

    public function test_manual_repeat_preserves_original_closure_and_actor(): void
    {
        $enrollment = $this->enroll();
        $actor = User::factory()->create();
        $this->service->close($this->date, $this->room->id, $actor);
        $day = $enrollment->attendanceDays()->sole();
        $this->assertSame('manual', $day->closure_source);
        $this->assertTrue($day->closedBy->is($actor));
        $this->travel(30)->minutes();
        $second = $this->service->close($this->date);
        $this->assertSame(0, $second->closed());
        $this->assertSame(['already_closed' => 1], $second->skippedByReason);
        $this->assertSame($day->getRawOriginal(), $day->fresh()->getRawOriginal());
        $this->assertDatabaseCount('attendance_days', 1);
    }

    public function test_double_shift_waits_for_final_window_and_margin(): void
    {
        $this->events(['14:00', '16:30'], 2);
        $this->marked(2);
        $this->marked(4);
        $this->enroll();
        $this->travelTo($this->date->setTime(17, 14, 59));
        $this->assertSame(['waiting' => 3], $this->service->close($this->date)->skippedByReason);
        $this->assertDatabaseCount('attendance_days', 2);
        $this->assertSame(0, AttendanceDay::whereNotNull('closed_at')->count());
        $this->travelTo($this->date->setTime(17, 15));
        $result = $this->service->close($this->date);
        $this->assertSame([1, 1, 1], [$result->absent, $result->partial, $result->present]);
    }

    public function test_holiday_missing_schedule_and_future_date_do_not_create_absences(): void
    {
        $enrollment = $this->enroll();
        $exception = AttendanceCalendarException::create([
            'academic_year_id' => $this->room->academic_year_id, 'date' => $this->date,
            'type' => 'non_working', 'name' => 'Suspensión', 'is_active' => true,
        ]);
        $this->assertSame(['non_working_day' => 1], $this->service->close($this->date)->skippedByReason);
        $exception->update(['is_active' => false]);
        $this->assertSame(['future_date' => 1], $this->service->close($this->date->addDay())->skippedByReason);
        $this->assertSame(['no_events' => 1], $this->service->close($this->date->subDay())->skippedByReason);
        $this->schedule->update(['is_active' => false]);
        $this->assertSame([$enrollment->id => 'no_schedule'], $this->service->close($this->date)->issues);
        $this->assertDatabaseCount('attendance_days', 0);
    }

    public function test_room_and_enrollment_scope(): void
    {
        $other = GradeSection::where('academic_year_id', $this->room->academic_year_id)
            ->where('id', '!=', $this->room->id)->firstOrFail();
        $outside = $this->enroll($other);
        $this->enroll()->update(['enrollment_date' => '2026-12-11']);
        $withdrawn = $this->enroll();
        $withdrawn->update(['status' => 'retirado']);
        $this->enroll();
        $result = $this->service->close($this->date, $this->room->id);
        $this->assertSame(3, $result->evaluated);
        $this->assertSame(1, $result->absent);
        $this->assertSame(2, $result->skipped);
        $this->assertSame([$withdrawn->id => 'enrollment_review'], $result->issues);
        $this->assertDatabaseMissing('attendance_days', ['enrollment_id' => $outside->id]);
    }

    public function test_unmatched_mark_requires_review_instead_of_absence(): void
    {
        $day = $this->marked(1);
        $day->marks()->update(['attendance_schedule_event_id' => null, 'status' => 'unmatched']);
        $this->enroll();
        $result = $this->service->close($this->date);
        $this->assertSame([$day->enrollment_id => 'marks_review'], $result->issues);
        $this->assertFalse($day->fresh()->isClosed());
        $this->assertSame(1, $result->absent);
        $this->assertDatabaseCount('attendance_marks', 1);
    }

    public function test_failure_rolls_back_one_enrollment_then_retry_only_closes_that_enrollment(): void
    {
        $first = $this->enroll();
        $this->enroll();
        $simulate = true;
        AttendanceDay::saving(function (AttendanceDay $day) use ($first, &$simulate) {
            if ($simulate && $day->enrollment_id === $first->id && $day->isClosed()) {
                throw new \RuntimeException('Fallo simulado al guardar el cierre.');
            }
        });
        $result = $this->service->close($this->date);
        $this->assertSame([$first->id], $result->failedIds);
        $this->assertSame(1, $result->closed());
        $this->assertDatabaseMissing('attendance_days', ['enrollment_id' => $first->id]);
        $simulate = false;
        $retry = $this->service->close($this->date);
        $this->assertSame(1, $retry->closed());
        $this->assertSame(['already_closed' => 1], $retry->skippedByReason);
        $this->assertDatabaseCount('attendance_days', 2);
    }

    public function test_exception_replaces_regular_schedule_and_can_close_early(): void
    {
        $this->enroll();
        $special = $this->schedule->replicate();
        $special->name = 'Horario especial';
        $special->schedule_type = 'override';
        $special->save();
        $this->schedule = $special;
        $this->events(['08:00', '11:00']);
        AttendanceCalendarException::create([
            'academic_year_id' => $this->room->academic_year_id, 'date' => $this->date,
            'type' => 'schedule_override', 'name' => 'Salida temprana', 'is_active' => true,
            'attendance_schedule_id' => $special->id,
        ]);
        $this->travelTo($this->date->setTime(11, 45));
        $this->assertSame(1, $this->service->close($this->date)->absent);
        $this->assertSame($special->id, AttendanceDay::sole()->attendance_schedule_id);
    }

    public function test_batch_boundary_does_not_skip_enrollments_or_duplicate_days(): void
    {
        for ($n = 0; $n < 101; $n++) {
            $this->enroll();
        }
        $this->assertSame(101, $this->service->close($this->date)->absent);
        $this->assertSame(['already_closed' => 101], $this->service->close($this->date)->skippedByReason);
        $this->assertDatabaseCount('attendance_days', 101);
        $this->assertDatabaseCount('attendance_marks', 0);
    }
}
