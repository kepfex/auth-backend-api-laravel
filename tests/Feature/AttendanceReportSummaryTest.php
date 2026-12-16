<?php

namespace Tests\Feature;

use App\Models\AssistantAssignment;
use App\Models\AttendanceCalendarException;
use App\Models\AttendanceClosureItem;
use App\Models\AttendanceDay;
use App\Models\AttendanceSchedule;
use App\Models\Employee;
use App\Models\Enrollment;
use App\Models\GradeSection;
use App\Models\Person;
use App\Models\Position;
use App\Models\User;
use App\Services\Attendance\AttendanceDailyClosureService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AttendanceReportSummaryTest extends TestCase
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
        $this->actingAs(User::factory()->create()->assignRole('administrador'), 'api');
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

    private function url(array $extra = []): string
    {
        return '/api/attendance-reports/summary?'.http_build_query($extra + ['academic_year_id' => $this->room->academic_year_id, 'from' => '2026-12-10', 'to' => '2026-12-10']);
    }

    public function test_closed_days_are_weighted_once_with_independent_incidents(): void
    {
        $full = $this->marked(2);
        $partial = $this->marked(1);
        $absent = $this->marked(0);
        $this->service->close($this->date);
        $this->service->close($this->date);
        foreach ([[$full, $full->marks()->first()->id], [$partial, null], [$absent, null]] as [$day,$id]) {
            $day->justifications()->create(['attendance_mark_id' => $id, 'submitted_by_user_id' => auth('api')->id(), 'reason' => 'Dato privado', 'status' => 'approved']);
        }
        $this->enroll();
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.metrics.school_days', 4)
            ->assertJsonPath('data.metrics.closed', 3)->assertJsonPath('data.metrics.pending', 1)
            ->assertJsonPath('data.metrics.days.FJ', 1)->assertJsonPath('data.metrics.days.PJ', 1)
            ->assertJsonPath('data.metrics.incidents.TJ', 1)->assertJsonPath('data.metrics.incidents.T', 1)
            ->assertJsonPath('data.metrics.percentages.complete', 33.33)->assertJsonPath('data.metrics.percentages.presence', 66.67)
            ->assertJsonPath('data.metrics.percentages.absence', 33.33)->assertDontSee('Dato privado');
        $this->assertDatabaseCount('attendance_days', 3);
        Queue::assertNothingPushed();
    }

    public function test_calendar_and_enrollment_remove_non_applicable_days(): void
    {
        $e = $this->enroll();
        $e->update(['enrollment_date' => '2026-12-03']);
        AttendanceCalendarException::create(['academic_year_id' => $this->room->academic_year_id, 'date' => '2026-12-03', 'type' => 'non_working', 'name' => 'Feriado', 'is_active' => true]);
        $this->getJson($this->url(['from' => '2026-12-01']))->assertOk()->assertJsonPath('data.report', 'mensual')
            ->assertJsonPath('data.metrics.days.NM', 2)->assertJsonPath('data.metrics.days.NL', 7)
            ->assertJsonPath('data.metrics.days.PE', 1)->assertJsonPath('data.metrics.absent', 0)
            ->assertJsonPath('data.metrics.percentages.presence', null);
        $this->assertDatabaseCount('attendance_days', 0);
    }

    public function test_missing_schedule_and_uncertain_withdrawals_are_not_absences(): void
    {
        $this->enroll()->update(['status' => 'retirado']);
        $this->enroll();
        $this->schedule->update(['is_active' => false]);
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.metrics.review_reasons.enrollment_review', 1)
            ->assertJsonPath('data.metrics.review_reasons.no_schedule', 1)->assertJsonPath('data.metrics.school_days', 0)
            ->assertJsonPath('data.metrics.review_count', 2)->assertJsonPath('data.metrics.absent', 0);
    }

    public function test_daily_closure_correction_updates_summary_without_changing_original_room(): void
    {
        $e = $this->enroll();
        $this->service->close($this->date);
        $item = AttendanceClosureItem::sole();
        $this->postJson('/api/attendance-closures/'.$item->run_id.'/items/'.$item->id.'/corrections', [
            'event_id' => $this->schedule->events()->first()->id, 'time' => '07:30', 'confirm' => true, 'version' => 0, 'reason' => 'Se revisó el registro de ingreso',
        ])->assertOk();
        $other = GradeSection::where('id', '!=', $this->room->id)->firstOrFail();
        $e->update(['grade_section_id' => $other->id, 'status' => 'trasladado']);
        $this->getJson($this->daily(['grade_section_id' => $this->room->id]))->assertOk()
            ->assertJsonPath('data.result.items.0.corrections', 1)
            ->assertJsonPath('data.result.items.0.code', 'P')
            ->assertJsonPath('data.result.items.0.marks.0.source', 'Manual')
            ->assertDontSee('Se revisó el registro de ingreso');
        $this->getJson($this->url(['grade_section_id' => $this->room->id]))->assertOk()
            ->assertJsonPath('data.metrics.partial', 1)->assertJsonPath('data.metrics.absent', 0);
        $this->getJson($this->url(['grade_section_id' => $other->id]))->assertOk()->assertJsonPath('data.metrics.closed', 0);
        $this->getJson($this->url(['student_id' => $e->student_id]))->assertOk()->assertJsonPath('data.report', 'individual')->assertJsonPath('data.metrics.closed', 1);
    }

    public function test_room_override_takes_priority_over_holiday(): void
    {
        $e = $this->enroll();
        $special = $this->schedule->replicate();
        $special->name = 'Especial';
        $special->schedule_type = 'override';
        $special->save();
        $this->schedule = $special;
        $this->events(['07:30', '11:00']);
        $base = ['academic_year_id' => $this->room->academic_year_id, 'date' => $this->date, 'is_active' => true];
        AttendanceCalendarException::create($base + ['type' => 'non_working', 'name' => 'Suspensión']);
        AttendanceCalendarException::create($base + ['type' => 'schedule_override', 'name' => 'Recuperación', 'attendance_schedule_id' => $special->id,
            'grade_section_id' => $this->room->id, 'educational_level_id' => $this->room->grade->educational_level_id]);
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.metrics.pending', 1);
        $special->update(['is_active' => false]);
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.metrics.review_reasons.inactive_override_schedule', 1);
    }

    public function test_invalid_filters_and_missing_permissions_do_not_widen_summary(): void
    {
        foreach ([['from' => '2026-11-30'], ['from' => '2026-12-11'], ['to' => '2026-12-12'], ['report' => 'diario'], ['grade_id' => 0]] as $bad) {
            $this->getJson($this->url($bad))->assertUnprocessable();
        }
        $this->getJson($this->url(['grade_id' => 9999]))->assertNotFound();
        $this->actingAs(User::factory()->create(), 'api')->getJson($this->url())->assertForbidden();
        $this->actingAs(User::factory()->create()->assignRole('secretaria'), 'api');
        Role::findByName('secretaria', 'api')->revokePermissionTo(['reportes.mensual', 'reportes.individual']);
        $this->getJson($this->url())->assertOk();
        $this->getJson($this->url(['from' => '2026-12-01']))->assertForbidden();
        $this->getJson($this->url(['student_id' => 12]))->assertForbidden();
    }

    public function test_auxiliary_sees_only_authorized_dates_and_the_room_at_closure(): void
    {
        $p = Person::create(['document_type' => 'DNI', 'document_number' => '98765432', 'first_names' => 'Eva', 'paternal_surname' => 'Díaz', 'maternal_surname' => 'Paz']);
        $employee = Employee::create(['person_id' => $p->id, 'employee_code' => 'E2600789', 'is_active' => true]);
        $employee->positions()->attach(Position::where('code', 'AUXILIAR_EDUCACION')->firstOrFail()->id);
        $assistant = User::factory()->create(['person_id' => $p->id])->assignRole('auxiliar');
        $other = GradeSection::where('id', '!=', $this->room->id)->firstOrFail();
        $assignment = AssistantAssignment::create(['employee_id' => $employee->id, 'grade_section_id' => $this->room->id, 'start_date' => '2026-12-10', 'end_date' => '2026-12-10', 'is_active' => true]);
        $e = $this->enroll();
        $this->service->close($this->date);
        $e->update(['grade_section_id' => $other->id]);
        $this->actingAs($assistant, 'api');
        $this->getJson($this->url(['from' => '2026-12-01']))->assertOk()->assertJsonPath('data.scope', 'assigned')
            ->assertJsonPath('data.metrics.closed', 1)->assertJsonPath('data.metrics.days.NL', 0)
            ->assertJsonPath('data.metrics.pending', 0)->assertJsonPath('data.rooms.0.grade_section_id', $this->room->id);
        $this->getJson($this->url(['grade_section_id' => $other->id]))->assertNotFound();
        $assignment->update(['grade_section_id' => $other->id]);
        $this->getJson($this->url(['student_id' => $e->student_id]))->assertNotFound();
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.metrics.closed', 0);
    }

    public function test_month_with_500_enrollments_is_batched_and_read_only(): void
    {
        $this->travelTo($this->date->endOfMonth());
        for ($i = 0; $i < 500; $i++) {
            $this->enroll();
        }
        $queries = 0;
        DB::listen(function ($q) use (&$queries) {
            $queries++;
        });
        $this->getJson($this->url(['from' => '2026-11-01', 'to' => '2026-11-30']))->assertOk()
            ->assertJsonPath('data.metrics.pending', 2000)->assertJsonPath('data.metrics.days.NL', 13000)
            ->assertJsonPath('data.metrics.absent', 0);
        $this->assertLessThan(110, $queries);
        $this->assertDatabaseCount('attendance_days', 0);
    }

    public function test_double_shift_is_one_day_per_enrollment_with_grade_and_level_filters(): void
    {
        $this->events(['14:00', '17:00'], 2);
        $this->marked(4);
        $this->marked(2);
        $this->enroll();
        $this->service->close($this->date);
        $this->getJson($this->url(['grade_id' => $this->room->grade_id, 'educational_level_id' => $this->room->grade->educational_level_id]))
            ->assertOk()->assertJsonPath('data.metrics.closed', 3)->assertJsonPath('data.metrics.partial', 1)
            ->assertJsonPath('data.metrics.complete', 1)->assertJsonPath('data.metrics.absent', 1)->assertJsonPath('data.metrics.percentages.presence', 66.67);
    }

    public function test_global_percentages_use_journals_instead_of_averaging_rooms(): void
    {
        $other = GradeSection::where('id', '!=', $this->room->id)->where('academic_year_id', $this->room->academic_year_id)
            ->whereHas('grade', fn ($q) => $q->where('educational_level_id', $this->room->grade->educational_level_id))->firstOrFail();
        $this->marked(2);
        $this->enroll($other);
        $this->enroll($other);
        $this->enroll($other);
        $this->service->close($this->date);
        $this->getJson($this->url())->assertOk()->assertJsonCount(2, 'data.rooms')
            ->assertJsonPath('data.metrics.closed', 4)->assertJsonPath('data.metrics.percentages.complete', 25)
            ->assertJsonPath('data.metrics.percentages.absence', 75);
    }

    private function daily(array $filters = []): string
    {
        return '/api/attendance-reports/daily?'.http_build_query($filters + ['date' => '2026-12-10']);
    }

    public function test_daily_report_matches_summary_paginates_and_omits_private_fields(): void
    {
        $full = $this->marked(2);
        $this->marked(1);
        $this->enroll();
        $this->service->close($this->date);
        $this->enroll();
        $full->justifications()->create(['attendance_mark_id' => $full->marks()->first()->id, 'submitted_by_user_id' => auth('api')->id(), 'reason' => 'Dato confidencial', 'status' => 'approved']);
        $metrics = $this->getJson($this->url())->json('data.metrics');
        $result = $this->getJson($this->daily(['per_page' => 2]))->assertOk()->assertJsonPath('data.result.total', 4)->assertJsonPath('data.result.last_page', 2)
            ->assertJsonCount(2, 'data.result.items')->assertJsonCount(2, 'data.result.items.0.events')
            ->assertJsonPath('data.result.items.0.marks.0.justified', true)->assertJsonPath('data.result.items.0.marks.0.source', 'Código QR')
            ->assertDontSee('Dato confidencial')->assertDontSee('20000001')->assertDontSee('Conservar');
        $this->assertSame($metrics, $result->json('data.result.metrics'));
        $this->getJson($this->daily(['per_page' => 2, 'page' => 2]))->assertJsonPath('data.result.items.1.code', 'PE');
        $this->getJson($this->daily(['status' => 'TJ']))->assertJsonPath('data.result.total', 1)->assertJsonPath('data.result.metrics.complete', 1);
        $this->getJson($this->daily(['q' => 'a2600003']))->assertJsonPath('data.result.items.0.code', 'F')->assertJsonPath('data.result.metrics.absent', 1);
        $this->getJson($this->daily(['q' => 'ANA uno', 'status' => 'P', 'shift' => $this->room->shift]))->assertJsonPath('data.result.total', 1);
        $this->getJson($this->daily(['q' => 'Nadie']))->assertJsonPath('data.result.total', 0)->assertJsonPath('data.result.metrics.pending', 0);
    }

    public function test_daily_report_uses_only_assigned_classrooms_and_dates(): void
    {
        $p = Person::create(['document_type' => 'DNI', 'document_number' => '17654321', 'first_names' => 'Eva', 'paternal_surname' => 'Díaz', 'maternal_surname' => 'Paz']);
        $employee = Employee::create(['person_id' => $p->id, 'employee_code' => 'E2600789', 'is_active' => true]);
        $employee->positions()->attach(Position::where('code', 'AUXILIAR_EDUCACION')->firstOrFail()->id);
        $assistant = User::factory()->create(['person_id' => $p->id])->assignRole('auxiliar');
        $other = GradeSection::where('id', '!=', $this->room->id)->firstOrFail();
        AssistantAssignment::create(['employee_id' => $employee->id, 'grade_section_id' => $this->room->id, 'start_date' => '2026-12-10', 'end_date' => '2026-12-10', 'is_active' => true]);
        $this->enroll();
        $this->enroll($other);
        $this->actingAs($assistant, 'api');
        $this->getJson($this->daily())->assertOk()->assertJsonCount(1, 'data.rooms')->assertJsonPath('data.result.total', 1)->assertDontSee('A2600002');
        $this->getJson($this->daily(['grade_section_id' => $other->id]))->assertNotFound();
        $this->getJson($this->daily(['date' => '2026-12-09']))->assertOk()->assertJsonPath('data.result', null);
        $this->getJson($this->daily(['q' => 'A2600002']))->assertOk()->assertJsonPath('data.result.total', 0);
    }

    public function test_daily_report_rejects_invalid_filters_and_users_without_daily_access(): void
    {
        foreach ([['student_id' => 1], ['status' => 'other'], ['date' => '2026-12-11'], ['scope' => 'institution'], ['per_page' => 51]] as $bad) {
            $this->getJson($this->daily($bad))->assertUnprocessable();
        }
        $this->actingAs(User::factory()->create()->assignRole('secretaria'), 'api');
        Role::findByName('secretaria', 'api')->revokePermissionTo('reportes.diario');
        $this->getJson($this->daily())->assertForbidden();
    }

    private function monthly(array $extra = []): string
    {
        return '/api/attendance-reports/monthly?'.http_build_query($extra + ['month' => '2026-12', 'grade_section_id' => $this->room->id]);
    }

    public function test_monthly_matches_summary_and_shows_only_elapsed_days_and_holidays(): void
    {
        $full = $this->marked(2);
        $this->marked(1);
        $this->enroll();
        $this->service->close($this->date);
        $this->service->close($this->date);
        $this->enroll();
        AttendanceCalendarException::create(['academic_year_id' => $this->room->academic_year_id, 'date' => '2026-12-03', 'type' => 'non_working', 'name' => 'Feriado local', 'is_active' => true]);
        $summary = $this->getJson($this->url(['from' => '2026-12-01', 'grade_section_id' => $this->room->id]))->json('data.metrics');
        $result = $this->getJson($this->monthly())->assertOk()->assertJsonCount(10, 'data.matrix.columns')
            ->assertJsonCount(4, 'data.matrix.students')->assertJsonPath('data.matrix.columns.2.holiday', 'Feriado local')
            ->assertJsonPath('data.matrix.columns.9.metrics.closed', 3)->assertJsonPath('data.matrix.columns.9.metrics.pending', 1)
            ->assertJsonPath('data.matrix.students.0.cells.2026-12-10.code', 'A')->assertJsonPath('data.matrix.students.0.cells.2026-12-10.incidents', ['T'])
            ->assertJsonPath('data.matrix.students.0.metrics.percentages.presence', 100)
            ->assertJsonPath('data.matrix.students.3.metrics.percentages.presence', null)
            ->assertDontSee('Conservar')->assertDontSee('20000001');
        $this->assertSame($summary, $result->json('data.matrix.metrics'));
        $this->getJson($this->monthly(['date' => '2026-12-10', 'enrollment_id' => $full->enrollment_id]))->assertOk()
            ->assertJsonPath('data.code', 'A')->assertJsonCount(2, 'data.marks')->assertJsonCount(2, 'data.events');
        $this->assertDatabaseCount('attendance_days', 3);
    }

    public function test_monthly_obeys_assignment_on_each_day_and_rechecks_detail(): void
    {
        $p = Person::create(['document_type' => 'DNI', 'document_number' => '98765432', 'first_names' => 'Eva', 'paternal_surname' => 'Díaz', 'maternal_surname' => 'Paz']);
        $employee = Employee::create(['person_id' => $p->id, 'employee_code' => 'E2600789', 'is_active' => true]);
        $employee->positions()->attach(Position::where('code', 'AUXILIAR_EDUCACION')->firstOrFail()->id);
        $assistant = User::factory()->create(['person_id' => $p->id])->assignRole('auxiliar');
        $other = GradeSection::where('id', '!=', $this->room->id)->firstOrFail();
        $assignment = AssistantAssignment::create(['employee_id' => $employee->id, 'grade_section_id' => $this->room->id, 'start_date' => '2026-12-03', 'end_date' => '2026-12-03', 'is_active' => true]);
        $e = $this->enroll();
        $outside = $this->enroll($other);
        $this->actingAs($assistant, 'api');
        $this->getJson($this->monthly())->assertOk()->assertJsonCount(1, 'data.rooms')->assertJsonCount(1, 'data.matrix.columns')
            ->assertJsonCount(1, 'data.matrix.students.0.cells')->assertJsonPath('data.matrix.students.0.cells.2026-12-03.code', 'PE')->assertDontSee('A2600002');
        $this->getJson($this->monthly(['grade_section_id' => $other->id]))->assertNotFound();
        $this->getJson($this->monthly(['date' => '2026-12-04', 'enrollment_id' => $e->id]))->assertNotFound();
        $this->getJson($this->monthly(['date' => '2026-12-03', 'enrollment_id' => $outside->id]))->assertNotFound();
        $path = $this->monthly(['date' => '2026-12-03', 'enrollment_id' => $e->id]);
        $this->getJson($path)->assertOk();
        $assignment->update(['is_active' => false]);
        $this->getJson($path)->assertNotFound();
    }

    public function test_monthly_permission_is_independent_of_daily_and_cannot_be_bypassed(): void
    {
        $e = $this->enroll();
        $role = Role::findByName('secretaria', 'api');
        $role->revokePermissionTo('reportes.diario');
        $this->actingAs(User::factory()->create()->assignRole('secretaria'), 'api');
        $this->getJson($this->daily())->assertForbidden();
        $this->getJson($this->monthly())->assertOk();
        $this->getJson($this->monthly(['date' => '2026-12-10', 'enrollment_id' => $e->id]))->assertOk();
        foreach ([['date' => '2026-12-10'], ['enrollment_id' => $e->id], ['month' => '2027-01'], ['month' => '2026-13'], ['scope' => 'institution']] as $bad) {
            $this->getJson($this->monthly($bad))->assertUnprocessable();
        }
        $this->getJson($this->monthly(['date' => '2026-12-11', 'enrollment_id' => $e->id]))->assertNotFound();
        $role->revokePermissionTo('reportes.mensual');
        $this->actingAs(auth('api')->user()->fresh(), 'api')->getJson($this->monthly())->assertForbidden();
    }

    public function test_monthly_traces_corrections_in_original_room_and_handles_partial_year(): void
    {
        $e = $this->enroll();
        $this->service->close($this->date);
        $item = AttendanceClosureItem::sole();
        $this->postJson('/api/attendance-closures/'.$item->run_id.'/items/'.$item->id.'/corrections', [
            'event_id' => $this->schedule->events()->first()->id, 'time' => '07:30', 'confirm' => true, 'version' => 0, 'reason' => 'Registro histórico reservado',
        ])->assertOk();
        $e->update(['grade_section_id' => GradeSection::where('id', '!=', $this->room->id)->firstOrFail()->id]);
        $this->room->academicYear->update(['start_date' => '2026-12-10']);
        $this->getJson($this->monthly())->assertOk()->assertJsonCount(1, 'data.matrix.columns')->assertJsonPath('data.matrix.metrics.partial', 1);
        $this->getJson($this->monthly(['date' => '2026-12-10', 'enrollment_id' => $e->id]))->assertOk()
            ->assertJsonPath('data.corrections', 1)->assertDontSee('Registro histórico reservado');
    }

    private function individual(array $params = []): string
    {
        return '/api/attendance-reports/individual?'.http_build_query($params + ['academic_year_id' => $this->room->academic_year_id]);
    }

    public function test_individual_report_respects_the_selected_level(): void
    {
        $student = $this->marked(2)->enrollment->student_id;
        $level = $this->room->grade->educational_level_id;
        $this->getJson($this->individual(['q' => 'ana uno', 'educational_level_id' => $level]))
            ->assertOk()->assertJsonPath('data.matches.0.id', $student);
        $this->getJson($this->individual(['q' => 'ana uno', 'educational_level_id' => $level + 1]))
            ->assertOk()->assertJsonCount(0, 'data.matches');
        $this->getJson($this->individual(['student_id' => $student, 'educational_level_id' => $level]))
            ->assertOk()->assertJsonPath('data.profile.id', $student);
        $this->getJson($this->individual(['student_id' => $student, 'educational_level_id' => $level + 1]))
            ->assertNotFound();
        $this->getJson($this->individual(['educational_level_id' => 0]))->assertUnprocessable();
    }

    public function test_individual_search_calendar_history_and_data_minimization(): void
    {
        $full = $this->marked(2);
        $e = $full->enrollment;
        $this->service->close($this->date);
        $full->justifications()->create(['attendance_mark_id' => $full->marks()->first()->id, 'submitted_by_user_id' => auth('api')->id(), 'reason' => 'Motivo privado', 'status' => 'approved']);
        $this->getJson($this->individual(['q' => 'ana uno']))->assertOk()->assertJsonPath('data.matches.0.id', $e->student_id)->assertDontSee('20000001');
        $this->getJson($this->individual(['q' => 'a2600001']))->assertOk()->assertJsonCount(1, 'data.matches');
        $path = $this->individual(['student_id' => $e->student_id]);
        $r = $this->getJson($path)->assertOk()->assertJsonPath('data.profile.metrics.closed', 1)->assertJsonPath('data.profile.metrics.incidents.TJ', 1)
            ->assertJsonPath('data.profile.photo', null)->assertDontSee('Motivo privado')->assertDontSee('20000001')->assertDontSee('Conservar');
        $last = collect($r->json('data.profile.days'))->last();
        $this->assertSame('2026-12-10', $last['date']);
        $this->assertSame('approved', $last['justifications'][0]['status']);
        $this->assertSame('Código QR', $last['marks'][0]['source']);
        $this->assertCount(2, $last['events']);
        $this->actingAs(User::factory()->create()->assignRole('secretaria'), 'api');
        $last = collect($this->getJson($path)->assertOk()->json('data.profile.days'))->last();
        $this->assertNull($last['justifications']);
        $this->assertNull($last['changes']);
        $this->assertDatabaseCount('attendance_days', 1);
    }

    public function test_individual_filters_assistant_search_and_profile_after_transfer_and_revocation(): void
    {
        $p = Person::create(['document_type' => 'DNI', 'document_number' => '98765432', 'first_names' => 'Eva', 'paternal_surname' => 'Díaz', 'maternal_surname' => 'Paz']);
        $employee = Employee::create(['person_id' => $p->id, 'employee_code' => 'E2600789', 'is_active' => true]);
        $employee->positions()->attach(Position::where('code', 'AUXILIAR_EDUCACION')->firstOrFail()->id);
        $assistant = User::factory()->create(['person_id' => $p->id])->assignRole('auxiliar');
        $other = GradeSection::where('id', '!=', $this->room->id)->firstOrFail();
        $assignment = AssistantAssignment::create(['employee_id' => $employee->id, 'grade_section_id' => $this->room->id, 'start_date' => '2026-12-10', 'end_date' => '2026-12-10', 'is_active' => true]);
        $e = $this->enroll();
        $outside = $this->enroll($other);
        $this->service->close($this->date);
        $e->update(['grade_section_id' => $other->id]);
        $this->actingAs($assistant, 'api');
        $path = $this->individual(['student_id' => $e->student_id]);
        $this->getJson($this->individual(['q' => 'Ana']))->assertOk()->assertJsonCount(1, 'data.matches')->assertDontSee('A2600002');
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data.profile.days')->assertJsonPath('data.profile.days.0.room.id', $this->room->id)->assertJsonPath('data.profile.status', null);
        $this->getJson($this->individual(['student_id' => $outside->student_id]))->assertNotFound();
        $assignment->update(['is_active' => false]);
        $this->getJson($path)->assertNotFound();
        $this->getJson($this->individual(['q' => 'Ana']))->assertOk()->assertJsonCount(0, 'data.matches');
    }

    public function test_individual_corrections_only_for_authorized_users_and_no_raw_notes(): void
    {
        $e = $this->enroll();
        $this->service->close($this->date);
        $item = AttendanceClosureItem::sole();
        $this->postJson('/api/attendance-closures/'.$item->run_id.'/items/'.$item->id.'/corrections', [
            'event_id' => $this->schedule->events()->first()->id, 'time' => '07:30', 'confirm' => true, 'version' => 0, 'reason' => 'Registro histórico reservado',
        ])->assertOk();
        $path = $this->individual(['student_id' => $e->student_id]);
        $days = $this->getJson($path)->assertOk()->assertDontSee('reservado')->assertJsonPath('data.profile.metrics.partial', 1)->json('data.profile.days');
        $this->assertSame('07:30:00', end($days)['changes'][0]['new_time']);
        $this->actingAs(User::factory()->create()->assignRole('direccion'), 'api');
        $this->getJson($path)->assertOk()->assertDontSee('new_time');
    }

    public function test_individual_rejects_invalid_filters_and_needs_its_own_permission(): void
    {
        $this->getJson($this->individual())->assertOk()->assertJsonMissingPath('data.profile.days');
        foreach ([['q' => 'x'], ['student_id' => 1, 'q' => 'Ana'], ['scope' => 'institution']] as $bad) {
            $this->getJson($this->individual($bad))->assertUnprocessable();
        }
        $this->getJson($this->individual(['student_id' => 99999]))->assertNotFound();
        Role::findByName('secretaria', 'api')->revokePermissionTo('reportes.individual');
        $this->actingAs(User::factory()->create()->assignRole('secretaria'), 'api')->getJson($this->individual())->assertForbidden();
    }

    private function incidents(array $filters = []): string
    {
        return '/api/attendance-reports/incidents?'.http_build_query($filters + ['from' => '2026-12-10', 'to' => '2026-12-10']);
    }

    public function test_incidents_count_late_marks_and_closed_absences_independently(): void
    {
        $this->events(['14:00', '17:00'], 2);
        $day = $this->marked(4);
        $day->marks()->orderBy('id')->get()[2]->update(['status' => 'late']);
        $absent = $this->marked(0);
        $this->enroll();
        $this->service->close($this->date);
        $this->enroll();
        foreach ([[$day, $day->marks()->first()->id], [$absent, null]] as [$d,$mark]) {
            $d->justifications()->create(['attendance_mark_id' => $mark, 'submitted_by_user_id' => auth('api')->id(), 'reason' => 'Dato privado', 'status' => 'approved']);
        }
        $this->getJson($this->incidents())->assertOk()->assertJsonPath('data.result.total', 3)
            ->assertJsonPath('data.result.pending', 1)->assertJsonPath('data.result.totals', ['T' => 1, 'TJ' => 1, 'F' => 1, 'FJ' => 1])
            ->assertJsonPath('data.result.items.0.total', 2)->assertDontSee('Dato privado')->assertDontSee('A2600004');
        $this->getJson($this->incidents(['minimum' => 2]))->assertOk()->assertJsonPath('data.result.total', 1)->assertJsonCount(2, 'data.result.items.0.events');
        $this->getJson($this->incidents(['kind' => 'T', 'justified' => 0, 'minimum' => 2]))->assertOk()->assertJsonPath('data.result.total', 0);
        $this->getJson($this->incidents(['kind' => 'F', 'justified' => 1]))->assertOk()->assertJsonPath('data.result.items.0.student_code', 'A2600002');
    }

    public function test_incidents_pagination_search_and_room_filters(): void
    {
        for ($i = 0; $i < 16; $i++) {
            $this->enroll();
        }
        $this->service->close($this->date);
        $this->getJson($this->incidents(['grade_section_id' => $this->room->id, 'page' => 2]))->assertOk()
            ->assertJsonCount(1, 'data.result.items')->assertJsonPath('data.result.totals.F', 16)->assertJsonPath('data.result.items.0.student_code', 'A2600016');
        $this->getJson($this->incidents(['q' => 'ana 00012']))->assertOk()->assertJsonPath('data.result.total', 1);
    }

    public function test_incidents_respect_historic_assignment_and_revocation(): void
    {
        $p = Person::create(['document_type' => 'DNI', 'document_number' => '98765432', 'first_names' => 'Eva', 'paternal_surname' => 'Díaz', 'maternal_surname' => 'Paz']);
        $employee = Employee::create(['person_id' => $p->id, 'employee_code' => 'E2600789', 'is_active' => true]);
        $employee->positions()->attach(Position::where('code', 'AUXILIAR_EDUCACION')->firstOrFail()->id);
        $assistant = User::factory()->create(['person_id' => $p->id])->assignRole('auxiliar');
        $other = GradeSection::where('id', '!=', $this->room->id)->firstOrFail();
        $assignment = AssistantAssignment::create(['employee_id' => $employee->id, 'grade_section_id' => $this->room->id, 'start_date' => '2026-12-10', 'end_date' => '2026-12-10', 'is_active' => true]);
        $e = $this->enroll();
        $this->service->close($this->date->subWeek());
        $this->service->close($this->date);
        $e->update(['grade_section_id' => $other->id]);
        $this->actingAs($assistant, 'api');
        $this->getJson($this->incidents(['from' => '2026-12-03']))->assertOk()->assertJsonCount(1, 'data.rooms')
            ->assertJsonPath('data.result.totals.F', 1)->assertJsonPath('data.result.items.0.events.0.room_id', $this->room->id);
        $this->getJson($this->incidents(['grade_section_id' => $other->id]))->assertNotFound();
        $assignment->update(['is_active' => false]);
        $this->getJson($this->incidents())->assertOk()->assertJsonPath('data.result', null)->assertDontSee('A2600001');
    }

    public function test_incidents_validate_range_and_require_specific_permission(): void
    {
        foreach ([['to' => '2026-12-11'], ['from' => '2026-01-01'], ['kind' => 'SA'], ['minimum' => 0], ['student_id' => 1], ['justified' => 2]] as $bad) {
            $this->getJson($this->incidents($bad))->assertUnprocessable();
        }
        $this->actingAs(User::factory()->create()->assignRole('secretaria'), 'api');
        $this->getJson($this->incidents())->assertForbidden();
    }

    private function justifications(array $filters = []): string
    {
        return '/api/attendance-reports/justifications?'.http_build_query($filters + ['from' => '2026-12-10', 'to' => '2026-12-10']);
    }

    private function requestFor(AttendanceDay $day, string $status, ?int $mark = null): void
    {
        $day->justifications()->create(['attendance_mark_id' => $mark, 'submitted_by_user_id' => auth('api')->id(),
            'reason' => 'Motivo privado', 'review_comment' => 'Comentario privado', 'attachment_path' => 'privado.pdf',
            'status' => $status, 'reviewed_at' => $status === 'pending' ? null : now()]);
    }

    public function test_justifications_report_includes_open_days_and_hides_private_content(): void
    {
        $a = $this->marked(2);
        $this->requestFor($a, 'pending', $a->marks()->first()->id);
        $this->requestFor($this->marked(0), 'rejected');
        $this->requestFor($this->marked(0), 'approved');
        $this->getJson($this->justifications())->assertOk()->assertJsonPath('data.result.total', 3)
            ->assertJsonPath('data.result.counts', ['pending' => 1, 'approved' => 1, 'rejected' => 1])
            ->assertJsonPath('data.result.items.0.status', 'pending')->assertJsonPath('data.result.items.0.incident', 'late')
            ->assertJsonPath('data.result.items.0.closed', false)->assertJsonPath('data.result.items.0.time', '07:40')
            ->assertDontSee('privado')->assertDontSee('attachment')->assertDontSee('submitted_by')->assertDontSee('document_number');
        $this->service->close($this->date);
        $this->getJson($this->justifications(['target' => 'day', 'status' => 'approved', 'q' => 'ana 00003']))->assertOk()
            ->assertJsonPath('data.result.total', 1)->assertJsonPath('data.result.items.0.incident', 'absent')
            ->assertJsonPath('data.result.items.0.closed', true)->assertJsonPath('data.result.items.0.student_code', 'A2600003');
        $this->getJson($this->justifications(['target' => 'mark']))->assertOk()->assertJsonPath('data.result.total', 1);
        $this->getJson($this->justifications(['status' => 'rejected']))->assertOk()->assertJsonPath('data.result.items.0.student_code', 'A2600002');
    }

    public function test_justifications_report_uses_attendance_date_original_room_and_assignment(): void
    {
        $p = Person::create(['document_type' => 'DNI', 'document_number' => '98765432', 'first_names' => 'Eva', 'paternal_surname' => 'Díaz', 'maternal_surname' => 'Paz']);
        $employee = Employee::create(['person_id' => $p->id, 'employee_code' => 'E2600789', 'is_active' => true]);
        $employee->positions()->attach(Position::where('code', 'AUXILIAR_EDUCACION')->firstOrFail()->id);
        $assistant = User::factory()->create(['person_id' => $p->id])->assignRole('auxiliar');
        $other = GradeSection::where('id', '!=', $this->room->id)->firstOrFail();
        $assignment = AssistantAssignment::create(['employee_id' => $employee->id, 'grade_section_id' => $this->room->id, 'start_date' => '2026-12-10', 'end_date' => '2026-12-10', 'is_active' => true]);
        $e = $this->enroll();
        $this->service->close($this->date->subWeek());
        $this->service->close($this->date);
        foreach ($e->attendanceDays()->get() as $day) {
            $this->requestFor($day, 'pending');
        }
        $this->getJson($this->justifications(['from' => '2026-12-03']))->assertOk()->assertJsonPath('data.result.total', 2);
        $e->update(['grade_section_id' => $other->id]);
        $this->actingAs($assistant, 'api');
        $this->getJson($this->justifications(['from' => '2026-12-03']))->assertOk()
            ->assertJsonPath('data.result.total', 1)->assertJsonPath('data.result.items.0.room_id', $this->room->id)
            ->assertJsonPath('data.result.items.0.date', '2026-12-10');
        $this->getJson($this->justifications(['grade_section_id' => $other->id]))->assertNotFound();
        $assignment->update(['is_active' => false]);
        $this->getJson($this->justifications())->assertOk()->assertJsonPath('data.result', null)->assertDontSee('A2600001');
    }

    public function test_justifications_report_paginates_without_changing_totals(): void
    {
        for ($i = 0; $i < 16; $i++) {
            $this->requestFor($this->marked(0), 'pending');
        }
        $this->getJson($this->justifications())->assertOk()->assertJsonCount(15, 'data.result.items')->assertJsonPath('data.result.counts.pending', 16);
        $this->getJson($this->justifications(['page' => 2]))->assertOk()->assertJsonCount(1, 'data.result.items')
            ->assertJsonPath('data.result.items.0.student_code', 'A2600001')->assertJsonPath('data.result.total', 16);
        $this->getJson($this->justifications(['page' => 8, 'status' => 'approved']))->assertOk()->assertJsonPath('data.result.page', 1)->assertJsonCount(0, 'data.result.items');
    }

    public function test_justifications_report_rejects_bad_filters_and_requires_permission(): void
    {
        foreach ([['from' => '2026-09-01'], ['to' => '2026-12-11'], ['status' => 'all'], ['target' => 'file'], ['page' => 0], ['reason' => 'x']] as $bad) {
            $this->getJson($this->justifications($bad))->assertUnprocessable();
        }
        $this->actingAs(User::factory()->create()->assignRole('secretaria'), 'api');
        $this->getJson($this->justifications())->assertForbidden();
        $this->actingAs(User::factory()->create()->assignRole('direccion'), 'api');
        $this->getJson($this->justifications())->assertOk();
    }

    private function statistics(array $filters = []): string
    {
        return '/api/attendance-reports/statistics?'.http_build_query($filters + ['from' => '2026-12-10', 'to' => '2026-12-10']);
    }

    public function test_statistics_weight_each_journal_once_and_match_summary_without_identities(): void
    {
        $other = GradeSection::where('id', '!=', $this->room->id)->where('academic_year_id', $this->room->academic_year_id)
            ->whereHas('grade', fn ($q) => $q->where('educational_level_id', $this->room->grade->educational_level_id))->firstOrFail();
        $this->marked(1);
        for ($i = 0; $i < 3; $i++) {
            $this->enroll($other);
        }
        $this->service->close($this->date);
        $metrics = $this->getJson($this->url())->assertOk()->json('data.metrics');
        $this->getJson($this->statistics())->assertOk()->assertJsonPath('data.result.metrics', $metrics)
            ->assertJsonPath('data.result.metrics.percentages.presence', 25)
            ->assertJsonPath('data.result.metrics.partial', 1)->assertJsonPath('data.result.metrics.incidents.T', 1)
            ->assertJsonCount(2, 'data.result.classrooms')->assertJsonPath('data.result.timeline.0.metrics', $metrics)
            ->assertDontSee('A2600001')->assertDontSee('student_id')->assertDontSee('Conservar');
        $this->getJson($this->statistics(['grade_section_id' => $other->id]))->assertOk()
            ->assertJsonPath('data.result.metrics.closed', 3)->assertJsonPath('data.result.metrics.percentages.presence', 0);
    }

    public function test_statistics_keep_dates_without_closure_distinct_from_zero_presence(): void
    {
        $this->enroll();
        $this->service->close($this->date);
        $this->getJson($this->statistics(['from' => '2026-12-03']))->assertOk()->assertJsonCount(8, 'data.result.timeline')
            ->assertJsonPath('data.result.timeline.0.date', '2026-12-03')
            ->assertJsonPath('data.result.timeline.0.metrics.percentages.presence', null)
            ->assertJsonPath('data.result.timeline.0.metrics.pending', 1)
            ->assertJsonPath('data.result.timeline.7.metrics.percentages.presence', 0)
            ->assertJsonPath('data.result.metrics.closed', 1)->assertJsonPath('data.result.metrics.pending', 1);
    }

    public function test_statistics_permission_is_independent_of_daily_and_monthly(): void
    {
        foreach (['auxiliar', 'secretaria'] as $role) {
            $this->actingAs(User::factory()->create()->assignRole($role), 'api');
            $this->getJson($this->statistics())->assertForbidden();
        }
        $role = Role::findByName('direccion', 'api');
        $role->revokePermissionTo('reportes.diario');
        $role->revokePermissionTo('reportes.mensual');
        $this->actingAs(User::factory()->create()->assignRole('direccion'), 'api');
        $this->getJson($this->statistics())->assertOk();
        $this->getJson($this->statistics(['from' => '2026-12-01']))->assertOk();
        $role->revokePermissionTo('reportes.estadisticas');
        $this->getJson($this->statistics())->assertForbidden();
    }

    public function test_statistics_reject_student_queries_and_invalid_periods(): void
    {
        foreach ([['student_id' => 1], ['q' => 'Ana'], ['from' => '2026-09-01'], ['to' => '2026-12-11'], ['to' => '2026-12-09']] as $bad) {
            $this->getJson($this->statistics($bad))->assertUnprocessable();
        }
        $this->getJson($this->statistics(['grade_section_id' => 999999]))->assertNotFound();
        $this->getJson($this->statistics(['from' => '2026-09-10']))->assertOk()->assertJsonCount(92, 'data.result.timeline');
    }

    private function risk(array $filters = []): string
    {
        return '/api/attendance-reports/risk?'.http_build_query($filters + ['from' => '2026-11-26', 'to' => '2026-12-10']);
    }

    public function test_risk_streak_skips_non_school_days_but_not_pending_or_justified_days(): void
    {
        $e = $this->enroll();
        $this->service->close($this->date->subWeeks(2));
        $this->service->close($this->date);
        $this->getJson($this->risk(['streak' => 2]))->assertOk()->assertJsonPath('data.result.total', 0);
        $this->service->close($this->date->subWeek());
        $this->getJson($this->risk())->assertOk()->assertJsonPath('data.result.items.0.flags', ['streak'])
            ->assertJsonPath('data.result.items.0.streak', 3)->assertJsonPath('data.result.items.0.start', '2026-11-26')
            ->assertJsonPath('data.result.items.0.end', '2026-12-10')->assertJsonCount(3, 'data.result.items.0.events');
        $this->requestFor($e->attendanceDays()->whereDate('date', '2026-12-03')->firstOrFail(), 'approved');
        $this->getJson($this->risk(['streak' => 2]))->assertOk()->assertJsonPath('data.result.total', 0);
        $this->getJson($this->risk(['min_days' => 3]))->assertOk()->assertJsonPath('data.result.items.0.flags', ['presence'])
            ->assertJsonPath('data.result.items.0.justified', 1)->assertJsonPath('data.result.items.0.streak', 1)
            ->assertDontSee('privado')->assertDontSee('document_number');
    }

    public function test_risk_thresholds_use_partial_presence_and_unjustified_late_marks(): void
    {
        $day = $this->marked(1);
        $this->service->close($this->date->subWeek());
        $this->service->close($this->date);
        $this->getJson($this->risk(['late' => 1, 'presence' => 50, 'min_days' => 2]))->assertOk()
            ->assertJsonPath('data.result.items.0.presence', 50)->assertJsonPath('data.result.items.0.flags', ['late']);
        $this->getJson($this->risk(['late' => 1, 'presence' => 51, 'min_days' => 2, 'streak' => 1]))->assertOk()
            ->assertJsonPath('data.result.total', 1)->assertJsonPath('data.result.counts', ['streak' => 1, 'late' => 1, 'presence' => 1])
            ->assertJsonPath('data.result.items.0.pending', 1);
        $this->requestFor($day, 'approved', $day->marks()->first()->id);
        $this->getJson($this->risk(['late' => 1, 'criterion' => 'late']))->assertOk()->assertJsonPath('data.result.total', 0);
    }

    public function test_risk_rechecks_assignments_and_never_bridges_hidden_dates(): void
    {
        $p = Person::create(['document_type' => 'DNI', 'document_number' => '98765432', 'first_names' => 'Eva', 'paternal_surname' => 'Díaz', 'maternal_surname' => 'Paz']);
        $employee = Employee::create(['person_id' => $p->id, 'employee_code' => 'E2600789', 'is_active' => true]);
        $employee->positions()->attach(Position::where('code', 'AUXILIAR_EDUCACION')->firstOrFail()->id);
        $assistant = User::factory()->create(['person_id' => $p->id])->assignRole('auxiliar');
        $other = GradeSection::where('id', '!=', $this->room->id)->firstOrFail();
        $assignment = AssistantAssignment::create(['employee_id' => $employee->id, 'grade_section_id' => $this->room->id, 'start_date' => '2026-12-10', 'end_date' => '2026-12-10', 'is_active' => true]);
        $e = $this->enroll();
        $assignment->update(['start_date' => '2026-12-04']);
        AssistantAssignment::create(['employee_id' => $employee->id, 'grade_section_id' => $this->room->id, 'start_date' => '2026-11-26', 'end_date' => '2026-12-02', 'is_active' => true]);
        foreach ([2, 1, 0] as $week) {
            $this->service->close($this->date->subWeeks($week));
        }
        $e->update(['grade_section_id' => $other->id]);
        $this->actingAs($assistant, 'api');
        $this->getJson($this->risk(['streak' => 2]))->assertOk()->assertJsonPath('data.scope', 'assigned')->assertJsonPath('data.result.total', 0);
        $this->getJson($this->risk(['streak' => 1]))->assertOk()->assertJsonPath('data.result.items.0.room_id', $this->room->id)
            ->assertJsonPath('data.result.items.0.closed', 2)->assertJsonCount(2, 'data.result.items.0.events');
        $this->getJson($this->risk(['grade_section_id' => $other->id]))->assertNotFound();
        $assignment->update(['is_active' => false]);
        $this->getJson($this->risk(['streak' => 1]))->assertOk()->assertJsonPath('data.result.items.0.closed', 1);
    }

    public function test_risk_requires_permission_and_valid_limits(): void
    {
        foreach ([['streak' => 0], ['presence' => 101], ['late' => -1], ['min_days' => 94], ['criterion' => 'unknown'], ['student_id' => 1], ['from' => '2026-05-01'], ['to' => '2026-12-11']] as $bad) {
            $this->getJson($this->risk($bad))->assertUnprocessable();
        }
        $this->actingAs(User::factory()->create()->assignRole('secretaria'), 'api');
        $this->getJson($this->risk())->assertForbidden();
        $this->actingAs(User::factory()->create()->assignRole('direccion'), 'api');
        $this->getJson($this->risk())->assertOk();
    }

    public function test_risk_search_and_pagination_keep_distinct_counts(): void
    {
        for ($i = 0; $i < 16; $i++) {
            $this->enroll();
        }
        $this->service->close($this->date);
        $this->getJson($this->risk(['streak' => 1, 'page' => 2]))->assertOk()->assertJsonPath('data.result.total', 16)
            ->assertJsonCount(1, 'data.result.items')->assertJsonPath('data.result.counts.streak', 16);
        $this->getJson($this->risk(['streak' => 1, 'q' => 'Ana 00013']))->assertOk()->assertJsonPath('data.result.total', 1)
            ->assertJsonPath('data.result.items.0.student_code', 'A2600013');
    }

    private function excel(string $url): string
    {
        return str_replace('?', '/excel?', $url);
    }

    private function spreadsheet(string $url, int $sheet = 2): string
    {
        $response = $this->getJson($this->excel($url))->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringStartsWith('PK', $response->getContent());
        $path = sys_get_temp_dir().'/check-'.bin2hex(random_bytes(10)).'.zip';
        file_put_contents($path, $response->getContent());
        try {
            $zip = new \PharData($path);
            $this->assertTrue(isset($zip['[Content_Types].xml']));
            $xml = $zip["xl/worksheets/sheet{$sheet}.xml"]->getContent();
            $this->assertNotFalse(simplexml_load_string($xml));

            return $xml;
        } finally {
            unset($zip);
            \Phar::unlinkArchive($path);
        }
    }

    public function test_excel_all_reports_export_every_page_and_omit_private_details(): void
    {
        $first = $this->marked(2);
        $this->requestFor($first, 'pending', $first->marks()->first()->id);
        for ($i = 0; $i < 16; $i++) {
            $this->requestFor($this->marked(0), 'pending');
        }
        $this->service->close($this->date);
        foreach ([$this->daily(), $this->monthly(), $this->incidents(), $this->justifications(), $this->risk(['streak' => 1, 'late' => 1])] as $url) {
            $sheet = $this->spreadsheet($url);
            $this->assertStringContainsString('A2600017', $sheet);
            $this->assertStringNotContainsString('privado', $sheet);
            $this->assertStringNotContainsString('Conservar', $sheet);
            $this->assertSame(21, substr_count($sheet, '<row '));
        }
        $this->assertStringNotContainsString('A2600001', $this->spreadsheet($this->statistics()));
        $student = $first->enrollment->student_id;
        $this->assertSame(14, substr_count($this->spreadsheet($this->individual(['student_id' => $student, 'period' => '2026-12'])), '<row '));
        $filtered = $this->spreadsheet($this->daily(['q' => 'A2600012']));
        $this->assertStringContainsString('A2600012', $filtered);
        $this->assertStringNotContainsString('A2600017', $filtered);
        $this->getJson($this->daily())->assertJsonCount(10, 'data.result.items');
    }

    public function test_excel_checks_export_and_report_permissions_and_filters(): void
    {
        $this->getJson($this->excel($this->daily(['page' => 1])))->assertUnprocessable();
        $this->getJson($this->excel($this->individual()))->assertUnprocessable();
        $this->getJson($this->excel($this->daily(['_excel' => 1])))->assertUnprocessable();
        $this->actingAs(User::factory()->create()->assignRole('secretaria'), 'api');
        $this->getJson($this->excel($this->statistics()))->assertForbidden();
        $this->getJson($this->excel($this->risk()))->assertForbidden();
        Role::findByName('secretaria', 'api')->revokePermissionTo('reportes.exportar_excel');
        $this->getJson($this->daily())->assertOk();
        $this->getJson($this->excel($this->daily()))->assertForbidden();
    }

    public function test_excel_preserves_assigned_scope_and_does_not_combine_roles(): void
    {
        $p = Person::create(['document_type' => 'DNI', 'document_number' => '98765432', 'first_names' => 'Eva', 'paternal_surname' => 'Díaz', 'maternal_surname' => 'Paz']);
        $employee = Employee::create(['person_id' => $p->id, 'employee_code' => 'E2600789', 'is_active' => true]);
        $employee->positions()->attach(Position::where('code', 'AUXILIAR_EDUCACION')->firstOrFail()->id);
        $assistant = User::factory()->create(['person_id' => $p->id])->assignRole('auxiliar');
        $other = GradeSection::where('id', '!=', $this->room->id)->firstOrFail();
        $assignment = AssistantAssignment::create(['employee_id' => $employee->id, 'grade_section_id' => $this->room->id, 'start_date' => '2026-12-10', 'end_date' => '2026-12-10', 'is_active' => true]);
        $e = $this->enroll();
        $this->enroll($other);
        $this->service->close($this->date);
        $this->actingAs($assistant, 'api');
        $xml = $this->spreadsheet($this->daily());
        $this->assertStringContainsString('A2600001', $xml);
        $this->assertStringNotContainsString('A2600002', $xml);
        $this->getJson($this->excel($this->daily(['grade_section_id' => $other->id])))->assertNotFound();
        $assistant->assignRole('secretaria');
        Role::findByName('secretaria', 'api')->revokePermissionTo('reportes.exportar_excel');
        $this->getJson($this->excel($this->daily()))->assertForbidden();
    }

    public function test_excel_keeps_literal_text_and_leading_zeroes(): void
    {
        $e = $this->enroll();
        $e->student->person->update(['paternal_surname' => '=1+2 & <texto>']);
        $e->student->update(['student_code' => '00000001']);
        $sheet = $this->spreadsheet($this->daily());
        $this->assertStringContainsString('=1+2 &amp; &lt;texto&gt;', $sheet);
        $this->assertStringContainsString('00000001', $sheet);
        $this->assertStringNotContainsString('<f>', $sheet);
    }

    private function pdfUrl(string $url): string
    {
        return str_replace('?', '/pdf?', $url);
    }

    private function pdfText(string $url): string
    {
        $bytes = $this->getJson($this->pdfUrl($url))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->getContent();
        return $this->extractPdfText($bytes);
    }

    private function extractPdfText(string $bytes): string
    {
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertStringEndsWith('%%EOF', trim($bytes));
        preg_match_all('/stream\n(.*?)\nendstream/s', $bytes, $streams);
        $text = [];
        foreach ($streams[1] as $stream) {
            $raw = str_contains($bytes, 'FlateDecode') ? gzuncompress($stream) : $stream;
            preg_match_all('/<([0-9a-f]+)> Tj/', $raw, $matches);
            $text[] = implode(' ', array_map('hex2bin', $matches[1]));
        }
        $this->assertNotEmpty($text);

        return iconv('Windows-1252', 'UTF-8', implode(' ', $text));
    }

    public function test_pdf_exports_all_seven_reports_and_honors_filters(): void
    {
        $first = $this->marked(2);
        $this->requestFor($first, 'pending', $first->marks()->first()->id);
        for ($i = 0; $i < 16; $i++) {
            $this->requestFor($this->marked(0), 'pending');
        }
        $this->service->close($this->date);
        foreach ([$this->daily(), $this->monthly(), $this->incidents(), $this->justifications(), $this->risk(['streak' => 1, 'late' => 1])] as $url) {
            $text = $this->pdfText($url);
            $this->assertStringContainsString('Página 1 de', $text);
            $this->assertStringContainsString('A2600017', $text, $url);
            $this->assertStringNotContainsString('privado', $text);
            $this->assertStringNotContainsString('Conservar', $text);
        }
        $this->assertStringNotContainsString('A2600001', $this->pdfText($this->statistics()));
        $student = $first->enrollment->student_id;
        $history = $this->pdfText($this->individual(['student_id' => $student, 'period' => '2026-12']));
        $this->assertStringContainsString('A2600001', $history);
        $this->assertStringNotContainsString('A2600017', $history);
        $filtered = $this->pdfText($this->daily(['q' => 'A2600012']));
        $this->assertStringContainsString('A2600012', $filtered);
        $this->assertStringNotContainsString('A2600017', $filtered);
    }

    public function test_pdf_permissions_are_independent_and_invalid_filters_are_rejected(): void
    {
        foreach ([$this->daily(['page' => 1]), $this->individual(), $this->daily(['_export' => 1])] as $url) {
            $this->getJson($this->pdfUrl($url))->assertUnprocessable();
        }
        $this->actingAs(User::factory()->create()->assignRole('secretaria'), 'api');
        $this->getJson($this->pdfUrl($this->risk()))->assertForbidden();
        $role = Role::findByName('secretaria', 'api');
        $role->revokePermissionTo('reportes.exportar_excel');
        $this->getJson($this->pdfUrl($this->daily()))->assertOk();
        $role->givePermissionTo('reportes.exportar_excel');
        $role->revokePermissionTo('reportes.exportar_pdf');
        $this->getJson($this->pdfUrl($this->daily()))->assertForbidden();
        $this->getJson($this->excel($this->daily()))->assertOk();
    }

    public function test_pdf_preserves_assigned_scope_and_does_not_combine_roles(): void
    {
        $p = Person::create(['document_type' => 'DNI', 'document_number' => '98765432', 'first_names' => 'Eva', 'paternal_surname' => 'Díaz', 'maternal_surname' => 'Paz']);
        $employee = Employee::create(['person_id' => $p->id, 'employee_code' => 'E2600789', 'is_active' => true]);
        $employee->positions()->attach(Position::where('code', 'AUXILIAR_EDUCACION')->firstOrFail()->id);
        $assistant = User::factory()->create(['person_id' => $p->id])->assignRole('auxiliar');
        $other = GradeSection::where('id', '!=', $this->room->id)->firstOrFail();
        $assignment = AssistantAssignment::create(['employee_id' => $employee->id, 'grade_section_id' => $this->room->id, 'start_date' => '2026-12-10', 'end_date' => '2026-12-10', 'is_active' => true]);
        $e = $this->enroll();
        $this->enroll($other);
        $this->service->close($this->date);
        $this->actingAs($assistant, 'api');
        $text = $this->pdfText($this->daily());
        $this->assertStringContainsString('A2600001', $text);
        $this->assertStringNotContainsString('A2600002', $text);
        $this->getJson($this->pdfUrl($this->daily(['grade_section_id' => $other->id])))->assertNotFound();
        $assistant->assignRole('secretaria');
        Role::findByName('secretaria', 'api')->revokePermissionTo('reportes.exportar_pdf');
        $this->getJson($this->pdfUrl($this->daily()))->assertForbidden();
    }
    public function test_pdf_keeps_the_last_day_and_repeats_student_identity_in_wide_matrices(): void
    {
        $book = new \App\Services\Attendance\Reports\PdfBook('Colegio de prueba', 'Asistencia mensual', '2026-12');
        $dates = array_map(fn ($day) => sprintf('%02d/12', $day), range(1, 31));
        $headers = ['Código', 'Estudiante', ...$dates, 'A', 'P', 'PJ', 'F', 'FJ', 'PE', 'T', 'TJ', 'SA', 'REV', 'Presencia %'];
        $row = ['00000001', 'Muñoz Díaz', ...array_fill(0, 30, 'A'), 'P+T', ...array_fill(0, 10, 0), 100];
        $book->sheet('Matriz', $headers, [$row]);
        $text = $this->extractPdfText($book->bytes());
        foreach ($dates as $date) {
            $this->assertSame(1, substr_count($text, $date));
        }
        $this->assertSame(3, substr_count($text, '00000001 Muñoz Díaz'));
        $this->assertStringContainsString('31/12 00000001 Muñoz Díaz', $text);
        $this->assertStringContainsString('P+T', $text);
        $this->assertStringContainsString('100 %', $text);
    }
}
