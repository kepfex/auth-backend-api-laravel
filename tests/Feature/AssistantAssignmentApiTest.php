<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\AssistantAssignment;
use App\Models\EducationalLevel;
use App\Models\Employee;
use App\Models\Grade;
use App\Models\GradeSection;
use App\Models\Person;
use App\Models\Position;
use App\Models\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AssistantAssignmentApiTest extends TestCase
{
    use RefreshDatabase;

    private Employee $employee;
    private GradeSection $classroom;

    protected function setUp(): void
    {
        parent::setUp();

        // Fecha fija para que los tests sean reproducibles.
        $this->travelTo(Carbon::parse('2026-10-25 10:00:00'));

        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $this->actingAs(User::factory()->create()->assignRole('administrador'), 'api');

        $person = Person::create([
            'document_type' => 'DNI',
            'document_number' => '87654321',
            'first_names' => 'Carlos',
            'paternal_surname' => 'Mendoza',
            'maternal_surname' => 'Torres',
            'is_active' => true,
        ]);

        $this->employee = Employee::create([
            'person_id' => $person->id,
            'employee_code' => 'E2600001',
            'is_active' => true,
        ]);

        $position = Position::create([
            'code' => 'AUXILIAR_EDUCACION',
            'name' => 'Auxiliar de Educación',
            'description' => 'Auxiliar',
            'is_active' => true,
        ]);

        $this->employee->positions()->attach($position->id);

        $year = AcademicYear::create([
            'name' => '2026',
            'start_date' => '2026-03-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
        ]);

        $level = EducationalLevel::create([
            'code' => 'SEC',
            'name' => 'Secundaria',
            'order' => 3,
        ]);

        $grade = Grade::create([
            'educational_level_id' => $level->id,
            'code' => 'SEC_1',
            'name' => 'Primero',
            'order' => 1,
        ]);

        $section = Section::create([
            'name' => 'A',
        ]);

        $this->classroom = GradeSection::create([
            'academic_year_id' => $year->id,
            'grade_id' => $grade->id,
            'section_id' => $section->id,
            'shift' => 'mañana',
            'capacity' => 30,
            'is_active' => true,
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'employee_id' => $this->employee->id,
            'grade_section_id' => $this->classroom->id,
            'start_date' => '2026-03-16',
            'end_date' => '2026-12-18',
        ], $overrides);
    }

    private function createAssignment(
        array $overrides = []
    ): AssistantAssignment {
        return AssistantAssignment::create(
            array_merge(
                $this->payload(),
                ['is_active' => true],
                $overrides
            )
        );
    }

    public function test_creates_assignment(): void
    {
        $this->postJson(
            '/api/assistant-assignments',
            $this->payload()
        )
            ->assertCreated()
            ->assertJsonPath(
                'data.employee_id',
                $this->employee->id
            );

        $this->assertDatabaseCount('assistant_assignments', 1);
    }

    public function test_rejects_overlapping_periods(): void
    {
        $this->createAssignment([
            'end_date' => '2026-06-30',
        ]);

        $this->postJson(
            '/api/assistant-assignments',
            $this->payload([
                'start_date' => '2026-05-01',
                'end_date' => '2026-07-31',
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('grade_section_id');

        $this->assertDatabaseCount('assistant_assignments', 1);
    }

    public function test_allows_successive_periods(): void
    {
        $this->createAssignment([
            'end_date' => '2026-06-30',
        ]);

        $this->postJson(
            '/api/assistant-assignments',
            $this->payload([
                'start_date' => '2026-07-01',
                'end_date' => '2026-12-18',
            ])
        )->assertCreated();

        $this->assertDatabaseCount('assistant_assignments', 2);
    }

    public function test_rejects_employee_without_assistant_role(): void
    {
        $this->employee->positions()->detach();

        $this->postJson(
            '/api/assistant-assignments',
            $this->payload()
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('employee_id');
    }

    public function test_rejects_inactive_employee(): void
    {
        $this->employee->update(['is_active' => false]);

        $this->postJson(
            '/api/assistant-assignments',
            $this->payload()
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('employee_id');
    }

    public function test_rejects_inactive_classroom(): void
    {
        $this->classroom->update(['is_active' => false]);

        $this->postJson(
            '/api/assistant-assignments',
            $this->payload()
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('grade_section_id');
    }

    public function test_rejects_dates_outside_academic_year(): void
    {
        $this->postJson(
            '/api/assistant-assignments',
            $this->payload([
                'start_date' => '2027-01-10',
                'end_date' => '2027-02-10',
            ])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('start_date');
    }

    public function test_filters_assignments_by_effective_date(): void
    {
        $this->createAssignment([
            'end_date' => '2026-06-30',
        ]);

        $this->getJson(
            '/api/assistant-assignments?effective_on=2026-05-15'
        )
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson(
            '/api/assistant-assignments?effective_on=2026-07-15'
        )
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_finishes_assignment_preserving_history(): void
    {
        $assignment = $this->createAssignment([
            'end_date' => null,
        ]);

        $this->patchJson(
            "/api/assistant-assignments/{$assignment->id}/finish",
            ['end_date' => '2026-06-30']
        )
            ->assertOk()
            ->assertJsonPath('data.end_date', '2026-06-30')
            ->assertJsonPath('data.is_active', true);

        $this->assertSame(
            1,
            AssistantAssignment::effectiveOn('2026-05-15')->count()
        );

        $this->assertSame(
            0,
            AssistantAssignment::effectiveOn('2026-07-15')->count()
        );
    }

    public function test_cannot_remove_assistant_role_with_pending_assignment(): void
    {
        $this->createAssignment();

        $this->putJson(
            "/api/employees/{$this->employee->id}/positions",
            ['position_ids' => []]
        )
            ->assertUnprocessable();

        $this->assertDatabaseCount('employee_positions', 1);
    }

    public function test_can_remove_assistant_role_after_assignment_ends(): void
    {
        $this->createAssignment([
            'end_date' => '2026-06-30',
        ]);

        $this->putJson(
            "/api/employees/{$this->employee->id}/positions",
            ['position_ids' => []]
        )->assertOk();

        $this->assertDatabaseCount('employee_positions', 0);
        $this->assertDatabaseCount('assistant_assignments', 1);
    }

    public function test_cannot_deactivate_employee_with_pending_assignment(): void
    {
        $this->createAssignment([
            'end_date' => null,
        ]);

        $this->patchJson(
            "/api/employees/{$this->employee->id}/status",
            ['is_active' => false]
        )->assertUnprocessable();

        $this->assertDatabaseHas('employees', [
            'id' => $this->employee->id,
            'is_active' => 1,
        ]);
    }

    public function test_can_deactivate_employee_after_assignment_ends(): void
    {
        $this->createAssignment([
            'end_date' => '2026-06-30',
        ]);

        $this->patchJson(
            "/api/employees/{$this->employee->id}/status",
            ['is_active' => false]
        )->assertOk();

        $this->assertDatabaseHas('employees', [
            'id' => $this->employee->id,
            'is_active' => 0,
        ]);
    }


    public function test_filters_assignments_by_educational_level(): void
    {
        // El aula creada en setUp() pertenece a Secundaria.
        $secondaryLevelId = $this->classroom
            ->grade
            ->educational_level_id;

        // Registrar una asignación al aula de Secundaria.
        $secondaryAssignment = $this->createAssignment();

        // Crear otro nivel educativo.
        $primaryLevel = EducationalLevel::create([
            'code' => 'PRI',
            'name' => 'Primaria',
            'order' => 2,
        ]);

        $primaryGrade = Grade::create([
            'educational_level_id' => $primaryLevel->id,
            'code' => 'PRI_1',
            'name' => 'Primero',
            'order' => 1,
        ]);

        $primarySection = Section::create([
            'name' => 'B',
        ]);

        // Reutilizar el mismo año académico.
        $primaryClassroom = GradeSection::create([
            'academic_year_id' =>
            $this->classroom->academic_year_id,
            'grade_id' => $primaryGrade->id,
            'section_id' => $primarySection->id,
            'shift' => 'mañana',
            'capacity' => 30,
            'is_active' => true,
        ]);

        // Crear asignación de otro nivel.
        AssistantAssignment::create([
            'employee_id' => $this->employee->id,
            'grade_section_id' => $primaryClassroom->id,
            'start_date' => '2026-03-16',
            'end_date' => '2026-12-18',
            'is_active' => true,
        ]);

        // Consultar únicamente asignaciones de Secundaria.
        $this->getJson(
            '/api/assistant-assignments?' .
                http_build_query([
                    'academic_year_id' =>
                    $this->classroom->academic_year_id,
                    'educational_level_id' => $secondaryLevelId,
                    'per_page' => 1,
                    'page' => 1,
                ])
        )
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath(
                'data.0.id',
                $secondaryAssignment->id
            )
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.last_page', 1);
    }

    // conuslta nivel inexistente
    public function test_rejects_nonexistent_educational_level_filter(): void
    {
        $this->getJson(
            '/api/assistant-assignments?educational_level_id=999999'
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('educational_level_id');
    }

    public function test_assistant_is_limited_to_assigned_classrooms_and_dates(): void
    {
        $this->createAssignment();
        $user = User::factory()->create(['person_id' => $this->employee->person_id])
            ->assignRole('auxiliar');
        $this->actingAs($user, 'api');
        $this->getJson('/api/students')->assertForbidden();
        $this->getJson('/api/assistant/classrooms')->assertOk()->assertJsonCount(1, 'data');
        $other = $this->classroom->replicate();
        $other->section_id = Section::create(['name' => 'B'])->id;
        $other->save();
        $this->getJson("/api/assistant/classrooms/{$other->id}/students")->assertNotFound();

        $schedule = \App\Models\AttendanceSchedule::create([
            'academic_year_id' => $this->classroom->academic_year_id,
            'educational_level_id' => $this->classroom->grade->educational_level_id,
            'name' => 'Regular', 'valid_from' => '2026-03-01', 'valid_until' => '2026-12-31',
            'schedule_type' => 'regular', 'is_active' => true,
        ]);
        $event = $schedule->events()->create([
            'day_of_week' => 1, 'sequence' => 1, 'event_type' => 'entry', 'expected_time' => '08:00:00',
        ]);
        foreach ([$this->classroom, $other] as $index => $room) {
            $person = $this->employee->person->replicate();
            $person->document_number = '2000000'.$index;
            $person->save();
            $student = $person->student()->create(['student_code' => 'S260000'.$index]);
            $enrollment = $room->enrollments()->create([
                'student_id' => $student->id, 'academic_year_id' => $room->academic_year_id,
                'enrollment_date' => '2026-03-01',
            ]);
            foreach (['2026-03-15', '2026-03-16', '2026-12-18', '2026-12-19'] as $date) {
                $day = $enrollment->attendanceDays()->create([
                    'date' => $date, 'attendance_schedule_id' => $schedule->id,
                ]);
                $allowed = $index === 0 && in_array($date, ['2026-03-16', '2026-12-18']);
                $this->getJson('/api/attendance-days/'.$day->id)->assertStatus($allowed ? 200 : 404);
            }
        }
        $this->getJson("/api/assistant/classrooms/{$this->classroom->id}/students")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.student_code', 'S2600000');
        $this->getJson('/api/attendance-days')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonMissingPath('data.0.enrollment.student.person.document_number');
        $this->postJson('/api/attendance-marks/manual', [
            'enrollment_id' => $enrollment->id, 'attendance_schedule_event_id' => $event->id,
            'recorded_at' => '2026-10-26 08:00:00',
        ])->assertNotFound();
        $this->postJson('/api/attendance-justifications', [
            'attendance_day_id' => $day->id, 'reason' => 'Justificación de prueba',
        ])->assertNotFound();
        $this->getJson('/api/attendance-justifications')->assertOk()->assertJsonCount(0, 'data');
        $ownDay = \App\Models\AttendanceDay::whereDate('date', '2026-03-16')->orderBy('id')->firstOrFail();
        $ownDay->update(['status' => 'absent']);
        $justification = $this->postJson('/api/attendance-justifications', [
            'attendance_day_id' => $ownDay->id, 'reason' => 'Justificación de asistencia',
        ])->assertCreated()->json('data.id');
        $this->getJson('/api/attendance-justifications/'.$justification)->assertOk();
        $this->patchJson("/api/attendance-justifications/$justification/review")->assertForbidden();
        $this->postJson('/api/attendance-marks/manual', [
            'enrollment_id' => $ownDay->enrollment_id, 'attendance_schedule_event_id' => $event->id,
            'recorded_at' => '2026-10-19 08:00:00',
        ])->assertCreated()->assertJsonMissingPath('data.enrollment.student.person.document_number');
        $this->employee->positions()->detach();
        $this->getJson('/api/assistant/classrooms')->assertForbidden();
    }

    public function test_daily_roster_only_returns_today_and_permitted_mark_fields(): void
    {
        $this->createAssignment();
        $user = User::factory()->create(['person_id' => $this->employee->person_id])->assignRole('auxiliar');
        $this->actingAs($user, 'api');
        $room = $this->classroom;
        $url = "/api/assistant/classrooms/{$room->id}/students";
        $person = $this->employee->person->replicate();
        $person->document_number = '20004002';
        $person->save();
        $student = $person->student()->create(['student_code' => 'A2600009']);
        $enrollment = $room->enrollments()->create([
            'student_id' => $student->id, 'academic_year_id' => $room->academic_year_id,
            'enrollment_date' => '2026-03-01',
        ]);
        $this->getJson($url)->assertOk()->assertJsonPath('attendance', [])
            ->assertJsonPath('schedule_reason', 'no_schedule');
        $schedule = \App\Models\AttendanceSchedule::create([
            'academic_year_id' => $room->academic_year_id,
            'educational_level_id' => $room->grade->educational_level_id,
            'name' => 'Regular', 'valid_from' => '2026-03-01', 'valid_until' => '2026-12-31',
            'schedule_type' => 'regular', 'is_active' => true,
        ]);
        $event = $schedule->events()->create([
            'day_of_week' => 7, 'sequence' => 1, 'event_type' => 'entry', 'expected_time' => '08:00:00',
        ]);
        foreach (['2026-10-24', '2026-10-25'] as $date) {
            $day = $enrollment->attendanceDays()->create([
                'date' => $date, 'attendance_schedule_id' => $schedule->id, 'status' => 'partial',
            ]);
        }
        $day->marks()->create([
            'attendance_schedule_event_id' => $event->id, 'recorded_at' => '2026-10-25 08:19:00',
            'event_type' => 'entry', 'status' => 'late', 'difference_minutes' => 19,
            'source' => 'manual', 'recorded_by_user_id' => $user->id,
        ]);
        $this->getJson($url.'?date=2026-10-24')->assertOk()->assertJsonPath('date', '2026-10-25')
            ->assertJsonCount(1, 'attendance')->assertJsonPath('attendance.0.status', 'partial')
            ->assertJsonPath('attendance.0.marks.0.time', '08:19')
            ->assertJsonPath('attendance.0.marks.0.status', 'late')
            ->assertJsonMissingPath('attendance.0.marks.0.recorded_by_user_id');
        $user->roles()->first()->revokePermissionTo('asistencia.asignada');
        $this->actingAs($user->fresh(), 'api')->getJson($url)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('attendance', null);
    }

    public function test_manual_entry_and_exit_are_ordered_unique_and_attributed(): void
    {
        $this->createAssignment();
        $user = User::factory()->create(['person_id' => $this->employee->person_id])->assignRole('auxiliar');
        $this->actingAs($user, 'api');
        $room = $this->classroom;
        $person = $this->employee->person->replicate();
        $person->document_number = '20004002';
        $person->save();
        $student = $person->student()->create(['student_code' => 'A2600009']);
        $enrollment = $room->enrollments()->create([
            'student_id' => $student->id, 'academic_year_id' => $room->academic_year_id,
            'enrollment_date' => '2026-10-20',
        ]);
        $schedule = \App\Models\AttendanceSchedule::create([
            'academic_year_id' => $room->academic_year_id,
            'educational_level_id' => $room->grade->educational_level_id,
            'name' => 'Regular', 'valid_from' => '2026-10-20', 'valid_until' => '2026-12-31',
            'schedule_type' => 'regular', 'is_active' => true,
        ]);

        foreach (['entry', 'exit'] as $i => $type) {
            $events[$i] = $schedule->events()->create([
                'day_of_week' => 7, 'sequence' => $i + 1, 'event_type' => $type,
                'expected_time' => $i ? '09:30:00' : '08:00:00', 'tolerance_minutes' => 5,
            ]);
        }
        $post = fn ($i, $date) => $this->postJson('/api/attendance-marks/manual', [
            'enrollment_id' => $enrollment->id, 'attendance_schedule_event_id' => $events[$i]->id,
            'recorded_at' => $date, 'observation' => 'Olvidó su credencial',
        ]);
        $post(0, '2026-10-18 08:00:00')->assertUnprocessable()->assertJsonValidationErrors('enrollment_id');
        $post(0, '2026-10-25 10:01:00')->assertUnprocessable()->assertJsonValidationErrors('recorded_at');
        $this->assertDatabaseCount('attendance_days', 0);
        $post(0, '2026-10-25 08:13:00')->assertCreated()->assertJsonPath('data.status', 'partial');
        $this->assertDatabaseHas('attendance_marks', [
            'source' => 'manual', 'recorded_by_user_id' => $user->id, 'status' => 'late',
            'observation' => 'Olvidó su credencial',
        ]);
        $post(0, '2026-10-25 08:14:00')->assertUnprocessable()->assertJsonValidationErrors('attendance_schedule_event_id');
        $post(1, '2026-10-25 08:12:00')->assertUnprocessable()->assertJsonValidationErrors('recorded_at');
        $post(1, '2026-10-25 09:30:00')->assertCreated()->assertJsonPath('data.status', 'present');
        $this->assertDatabaseCount('attendance_marks', 2);
        $enrollment->update(['status' => 'retirado']);
        $post(0, '2026-10-25 08:01:00')->assertUnprocessable()->assertJsonValidationErrors('enrollment_id');
    }

    public function test_assistant_incidents_history_and_private_attachment(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->createAssignment();
        $user = User::factory()->create(['person_id' => $this->employee->person_id])->assignRole('auxiliar');
        $this->actingAs($user, 'api');
        $room = $this->classroom;
        $url = "/api/assistant/classrooms/{$room->id}/students";
        $person = $this->employee->person->replicate();
        $person->document_number = '20004002';
        $person->save();
        $student = $person->student()->create(['student_code' => 'A2600009']);
        $enrollment = $room->enrollments()->create([
            'student_id' => $student->id, 'academic_year_id' => $room->academic_year_id,
            'enrollment_date' => '2026-03-01',
        ]);
        $this->getJson($url)->assertOk()->assertJsonPath('attendance', [])
            ->assertJsonPath('schedule_reason', 'no_schedule');
        $schedule = \App\Models\AttendanceSchedule::create([
            'academic_year_id' => $room->academic_year_id,
            'educational_level_id' => $room->grade->educational_level_id,
            'name' => 'Regular', 'valid_from' => '2026-03-01', 'valid_until' => '2026-12-31',
            'schedule_type' => 'regular', 'is_active' => true,
        ]);
        $event = $schedule->events()->create([
            'day_of_week' => 7, 'sequence' => 1, 'event_type' => 'entry', 'expected_time' => '08:00:00',
        ]);
        foreach (['2026-10-24', '2026-10-25'] as $date) {
            $day = $enrollment->attendanceDays()->create([
                'date' => $date, 'attendance_schedule_id' => $schedule->id, 'status' => 'partial',
            ]);
        }
        $day->marks()->create([
            'attendance_schedule_event_id' => $event->id, 'recorded_at' => '2026-10-25 08:19:00',
            'event_type' => 'entry', 'status' => 'late', 'difference_minutes' => 19,
            'source' => 'manual', 'recorded_by_user_id' => $user->id,
        ]);

        $cases = "/api/assistant/enrollments/{$enrollment->id}/incidents?date=";
        $this->getJson($cases.'2026-10-26')->assertUnprocessable();
        $this->getJson($cases.'2026-10-25')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.mark_id', null)->assertJsonPath('data.1.label', 'Tardanza · 08:19');
        $mark = $day->marks()->firstOrFail();
        $payload = ['attendance_day_id' => $day->id, 'attendance_mark_id' => $mark->id,
            'reason' => 'Atención médica durante la mañana'];
        $path = '/api/attendance-justifications';
        $this->postJson($path, $payload + ['attachment' => \Illuminate\Http\UploadedFile::fake()
            ->create('otro.txt', 20, 'text/plain')])->assertUnprocessable();
        $id = $this->postJson($path, $payload + ['attachment' => \Illuminate\Http\UploadedFile::fake()
            ->create('cita.pdf', 20, 'application/pdf')])->assertCreated()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.attachment.exists', true)
            ->assertJsonMissingPath('data.attachment_path')->json('data.id');
        $this->getJson("$path/$id/attachment")->assertOk()->assertDownload('cita.pdf');
        $this->postJson($path, $payload)->assertUnprocessable();
        $this->getJson($cases.'2026-10-25')->assertJsonPath('data.0.blocked', false)->assertJsonPath('data.1.blocked', true);
        $this->getJson($path.'?enrollment_id='.$enrollment->id)->assertJsonCount(1, 'data');
        $this->getJson($path.'?enrollment_id=9999')->assertJsonCount(0, 'data');
        $this->employee->assistantAssignments()->update(['end_date' => '2026-10-24']);
        $this->getJson($cases.'2026-10-25')->assertJsonCount(0, 'data');
        $this->getJson($cases.'2026-10-24')->assertJsonCount(1, 'data');
        $this->getJson("$path/$id/attachment")->assertNotFound();
        $this->getJson($path)->assertJsonCount(0, 'data');
    }

    public function test_assistant_workflow_from_manual_mark_to_history_and_permission_changes(): void
    {
        $this->createAssignment();
        $user = User::factory()->create(['person_id' => $this->employee->person_id])->assignRole('auxiliar');
        $role = $user->roles()->firstOrFail();
        $this->actingAs($user, 'api');
        $room = $this->classroom;
        $person = $this->employee->person->replicate();
        $person->document_number = '20004002';
        $person->save();
        $student = $person->student()->create(['student_code' => 'A2600009']);
        $enrollment = $room->enrollments()->create([
            'student_id' => $student->id, 'academic_year_id' => $room->academic_year_id,
            'enrollment_date' => '2026-03-01',
        ]);
        $schedule = \App\Models\AttendanceSchedule::create([
            'academic_year_id' => $room->academic_year_id,
            'educational_level_id' => $room->grade->educational_level_id,
            'name' => 'Regular', 'valid_from' => '2026-03-01', 'valid_until' => '2026-12-31',
            'schedule_type' => 'regular', 'is_active' => true,
        ]);
        $event = $schedule->events()->create([
            'day_of_week' => 7, 'sequence' => 1, 'event_type' => 'entry', 'expected_time' => '08:00:00',
        ]);
        $rooms = '/api/assistant/classrooms';
        $roster = "$rooms/{$room->id}/students";
        $manual = '/api/attendance-marks/manual';
        $cases = "/api/assistant/enrollments/{$enrollment->id}/incidents?date=2026-10-25";
        $path = '/api/attendance-justifications';
        $mark = ['enrollment_id' => $enrollment->id, 'attendance_schedule_event_id' => $event->id,
            'recorded_at' => '2026-10-25 08:23:00'];
        $this->getJson($rooms)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($roster)->assertOk()->assertJsonPath('attendance', []);
        $this->postJson($manual, $mark)->assertCreated();
        $id = $this->getJson($roster)->assertJsonPath('attendance.0.marks.0.status', 'late')
            ->json('attendance.0.marks.0.id');
        $case = collect($this->getJson($cases)->assertOk()->json('data'))->firstWhere('mark_id', $id);
        $this->assertNotNull($case);
        $payload = ['attendance_day_id' => $case['day_id'], 'attendance_mark_id' => $id,
            'reason' => 'Cita médica por la mañana'];
        $record = $this->postJson($path, $payload)->assertCreated()->assertJsonPath('data.status', 'pending')
            ->json('data.id');
        $this->getJson($path.'?enrollment_id='.$enrollment->id)->assertJsonPath('data.0.id', $record);
        $this->getJson($cases)->assertJsonFragment(['mark_id' => $id, 'blocked' => true]);

        $all = $role->permissions()->pluck('name')->all();
        $remove = function (string $permission) use ($role, $all, $user) {
            $role->syncPermissions(array_values(array_diff($all, [$permission])));
            $this->actingAs($user->fresh(), 'api');
        };
        $remove('asistencia.registrar_manual');
        $this->postJson($manual, $mark)->assertForbidden();
        $this->getJson($cases)->assertOk();
        $remove('justificaciones.crear');
        $this->postJson($path, $payload)->assertForbidden();
        $this->getJson($cases)->assertForbidden();
        $this->getJson("$path/$record")->assertOk();
        $remove('justificaciones.ver');
        $this->getJson($cases)->assertOk();
        $this->getJson($path)->assertForbidden();
        $this->getJson("$path/$record/attachment")->assertForbidden();

        foreach (['asistencia.asignada', 'asignaciones.propias'] as $permission) {
            $remove($permission);
            if ($permission === 'asistencia.asignada') {
                $this->getJson($roster)->assertOk()->assertJsonPath('attendance', null);
            } else {
                $this->getJson($roster)->assertForbidden();
            }
            foreach (['/api/attendance-days', $cases, $path, "$path/$record", "$path/$record/attachment"] as $url) {
                $this->getJson($url)->assertForbidden();
            }
            $this->postJson($manual, $mark)->assertForbidden();
            $this->postJson($path, $payload)->assertForbidden();
        }
        $this->assertDatabaseCount('attendance_marks', 1);
        $this->assertDatabaseCount('attendance_justifications', 1);
        $this->assertDatabaseHas('attendance_marks', ['id' => $id, 'status' => 'late']);
    }
}
