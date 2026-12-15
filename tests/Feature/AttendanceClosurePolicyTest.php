<?php

namespace Tests\Feature;

use App\Models\AttendanceCalendarException;
use App\Models\AttendanceSchedule;
use App\Models\Enrollment;
use App\Models\GradeSection;
use App\Models\Person;
use App\Models\Position;
use App\Models\User;
use App\Services\Attendance\AttendanceClosurePolicy;
use App\Services\Attendance\AttendanceDayStatusService;
use App\Services\Attendance\AttendanceRegistrationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AttendanceClosurePolicyTest extends TestCase
{
    use RefreshDatabase;

    private Enrollment $enrollment;

    private AttendanceSchedule $schedule;

    private AttendanceClosurePolicy $policy;

    private CarbonImmutable $date;

    protected function setUp(): void
    {
        parent::setUp();
        $this->date = CarbonImmutable::parse('2026-12-10', 'America/Lima');
        $this->travelTo($this->date->setTime(18, 0));
        config(['attendance.closure_margin_minutes' => 15]);
        $this->seed();
        $room = GradeSection::firstOrFail();
        $student = Person::create([
            'document_type' => 'DNI', 'document_number' => '20000001', 'first_names' => 'Ana',
            'paternal_surname' => 'Uno', 'maternal_surname' => 'Dos',
        ])->student()->create(['student_code' => 'A2600001']);
        $this->enrollment = $room->enrollments()->create([
            'academic_year_id' => $room->academic_year_id, 'student_id' => $student->id,
            'enrollment_date' => '2026-03-10', 'status' => 'matriculado',
        ])->refresh();
        $this->schedule = AttendanceSchedule::create([
            'academic_year_id' => $room->academic_year_id, 'educational_level_id' => $room->grade->educational_level_id,
            'name' => 'Regular', 'valid_from' => '2026-03-01', 'valid_until' => '2026-12-20',
            'schedule_type' => 'regular', 'is_active' => true,
        ]);
        $this->events($this->schedule, ['07:30', '13:00']);
        $this->policy = app(AttendanceClosurePolicy::class);
    }

    private function events(AttendanceSchedule $schedule, array $times, int $offset = 0): void
    {
        foreach ($times as $i => $time) {
            $schedule->events()->create([
                'day_of_week' => 4, 'sequence' => $offset + $i + 1, 'event_type' => $i % 2 ? 'exit' : 'entry',
                'expected_time' => $time.':00', 'window_after_minutes' => 30,
            ]);
        }
    }

    public function test_single_day_boundary_and_read_only_diagnosis(): void
    {
        $before = $this->policy->assess($this->enrollment, $this->date, $this->date->setTime(13, 44, 59));
        $this->assertSame('waiting', $before->reason);
        $this->assertSame('13:45 -05:00', $before->closesAt->format('H:i P'));
        $this->assertSame(2, $before->expectedEvents);
        $this->assertTrue($this->policy->assess($this->enrollment, $this->date,
            CarbonImmutable::parse('2026-12-10 18:45 UTC'))->ready());
        $this->assertDatabaseCount('attendance_days', 0);
        $this->assertDatabaseCount('attendance_marks', 0);
    }

    public function test_double_shift_and_widest_window(): void
    {
        $this->events($this->schedule, ['14:00', '16:30'], 2);
        $result = $this->policy->assess($this->enrollment, $this->date, $this->date->setTime(14, 0));
        $this->assertSame('waiting', $result->reason);
        $this->assertSame(4, $result->expectedEvents);
        $this->assertSame('17:15', $result->closesAt->format('H:i'));
        $this->schedule->events()->where('sequence', 3)->update(['window_after_minutes' => 200]);
        $this->assertSame('17:35', $this->policy->assess($this->enrollment, $this->date)->closesAt->format('H:i'));
    }

    public function test_zero_margin_respects_inclusive_qr_window_and_invalid_margin_blocks_closure(): void
    {
        config(['attendance.closure_margin_minutes' => '0']);
        $limit = $this->date->setTime(13, 30);
        $this->assertFalse($this->policy->assess($this->enrollment, $this->date, $limit)->ready());
        $this->assertTrue($this->policy->assess($this->enrollment, $this->date, $limit->addSecond())->ready());
        config(['attendance.closure_margin_minutes' => -1]);
        $this->assertSame('invalid_margin', $this->policy->assess($this->enrollment, $this->date)->reason);
    }

    public function test_dates_and_uncertain_enrollments(): void
    {
        foreach (['2026-12-11' => 'future_date', '2026-02-15' => 'outside_academic_year',
            '2026-03-05' => 'before_enrollment', '2026-12-06' => 'no_events'] as $date => $reason) {
            $this->assertSame($reason, $this->policy->assess($this->enrollment, CarbonImmutable::parse($date))->reason);
        }
        foreach (['retirado', 'trasladado', 'culminado'] as $status) {
            $this->enrollment->status = $status;
            $this->assertSame('enrollment_review', $this->policy->assess($this->enrollment, $this->date)->reason);
        }
    }

    public function test_non_working_day_and_schedule_override(): void
    {
        $exception = AttendanceCalendarException::create([
            'academic_year_id' => $this->enrollment->academic_year_id, 'date' => $this->date,
            'type' => 'non_working', 'name' => 'Suspensión', 'is_active' => true,
        ]);
        $this->assertSame('non_working_day', $this->policy->assess($this->enrollment, $this->date)->reason);
        $special = $this->schedule->replicate();
        $special->name = 'Recuperación';
        $special->schedule_type = 'override';
        $special->save();
        $exception->update(['type' => 'schedule_override', 'attendance_schedule_id' => $special->id]);
        $this->assertSame('invalid_override', $this->policy->assess($this->enrollment, $this->date)->reason);
        $this->events($special, ['08:00', '11:00']);
        $this->assertSame('11:45', $this->policy->assess($this->enrollment, $this->date)->closesAt->format('H:i'));
        $special->update(['is_active' => false]);
        $this->assertSame('inactive_override_schedule', $this->policy->assess($this->enrollment, $this->date)->reason);
    }

    public function test_invalid_or_missing_schedule_is_not_an_absence(): void
    {
        $this->schedule->events()->where('sequence', 2)->delete();
        $this->assertSame('invalid_events', $this->policy->assess($this->enrollment, $this->date)->reason);
        $this->schedule->update(['is_active' => false]);
        $this->assertSame('no_schedule', $this->policy->assess($this->enrollment, $this->date)->reason);
        $this->assertDatabaseCount('attendance_days', 0);
    }

    public function test_closed_day_resists_recalculation_and_qr_registration(): void
    {
        $day = $this->enrollment->attendanceDays()->create([
            'date' => $this->date, 'attendance_schedule_id' => $this->schedule->id, 'status' => 'absent',
        ]);
        $this->assertFalse($day->isClosed());
        $day->forceFill(['closed_at' => now(), 'closure_source' => 'automatic'])->save();
        $this->assertSame('already_closed', $this->policy->assess($this->enrollment, $this->date)->reason);
        app(AttendanceDayStatusService::class)->recalculate($day->refresh());
        $this->assertSame('absent', $day->fresh()->status->value);
        $card = $this->enrollment->student->qrCard()->create(['uuid' => (string) Str::uuid()]);
        try {
            app(AttendanceRegistrationService::class)->registerQr($this->enrollment,
                $this->schedule->events()->firstOrFail(), $card, $this->date->setTime(7, 30));
            $this->fail('No debe aceptar una marcación posterior al cierre.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('cerrada', $e->getMessage());
        }
        $this->assertDatabaseCount('attendance_marks', 0);
    }

    public function test_closed_day_prevents_manual_registration_but_still_accepts_justification(): void
    {
        $person = $this->enrollment->student->person->replicate();
        $person->document_number = '20000002';
        $person->save();
        $employee = $person->employee()->create(['employee_code' => 'E2600001', 'is_active' => true]);
        $employee->positions()->attach(Position::where('code', 'AUXILIAR_EDUCACION')->firstOrFail());
        $employee->assistantAssignments()->create([
            'grade_section_id' => $this->enrollment->grade_section_id,
            'start_date' => '2026-03-10', 'is_active' => true,
        ]);
        $user = User::factory()->create(['person_id' => $person->id])->assignRole('auxiliar');
        $this->actingAs($user, 'api');
        $day = $this->enrollment->attendanceDays()->create([
            'date' => $this->date, 'attendance_schedule_id' => $this->schedule->id, 'status' => 'absent',
        ]);
        $day->forceFill(['closed_at' => now(), 'closure_source' => 'automatic'])->save();
        $this->postJson('/api/attendance-marks/manual', [
            'enrollment_id' => $this->enrollment->id,
            'attendance_schedule_event_id' => $this->schedule->events()->firstOrFail()->id,
            'recorded_at' => '2026-12-10 07:30:00',
        ])->assertUnprocessable()->assertJsonValidationErrors('recorded_at');
        $this->postJson('/api/attendance-justifications', [
            'attendance_day_id' => $day->id, 'reason' => 'Atención médica durante la jornada',
        ])->assertCreated()->assertJsonPath('data.status', 'pending');
        $this->assertDatabaseCount('attendance_marks', 0);
        $this->assertSame('absent', $day->fresh()->status->value);
    }

    public function test_classroom_priority_and_conflicting_historical_schedule(): void
    {
        $specific = $this->schedule->replicate();
        $specific->grade_section_id = $this->enrollment->grade_section_id;
        $specific->name = 'Aula';
        $specific->save();
        $this->events($specific, ['07:30', '12:00']);
        $this->assertSame($specific->id, $this->policy->assess($this->enrollment, $this->date)->scheduleId);
        $this->enrollment->attendanceDays()->create([
            'date' => $this->date, 'attendance_schedule_id' => $this->schedule->id, 'status' => 'partial',
        ]);
        $this->assertSame('schedule_conflict', $this->policy->assess($this->enrollment, $this->date)->reason);
    }
}
