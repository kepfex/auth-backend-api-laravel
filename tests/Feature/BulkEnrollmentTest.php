<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\GradeSection;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BulkEnrollmentTest extends TestCase
{
    use RefreshDatabase;

    private GradeSection $room;

    private int $number = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->room = GradeSection::where('is_active', true)->firstOrFail();
        $this->actingAs(User::factory()->create()->assignRole('secretaria'), 'api');
    }

    private function data(string $status = 'activo'): array
    {
        $n = ++$this->number;
        $student = Person::create([
            'document_type' => 'DNI', 'document_number' => (string) (20000000 + $n),
            'first_names' => 'Ana', 'paternal_surname' => 'Uno', 'maternal_surname' => 'Dos',
        ])->student()->create(['student_code' => sprintf('A26%05d', $n), 'status' => $status]);

        return ['academic_year_id' => $this->room->academic_year_id, 'grade_section_id' => $this->room->id,
            'student_id' => $student->id, 'enrollment_date' => '2026-03-10'];
    }

    private const URL = '/api/bulk-enrollments';

    private function payload(array $ids): array
    {
        return ['student_ids' => $ids, 'academic_year_id' => $this->room->academic_year_id, 'grade_section_id' => $this->room->id, 'enrollment_date' => '2026-03-10', 'confirm' => true];
    }

    private function search(string $suffix = ''): string
    {
        return self::URL.'/students?academic_year_id='.$this->room->academic_year_id.$suffix;
    }

    public function test_permission_is_independent_of_continuity(): void
    {
        $role = Role::findByName('secretaria', 'api');
        $role->revokePermissionTo('matriculas.continuidad');
        $this->getJson(self::URL.'/options')->assertOk()->assertJsonPath('data.academic_year_id', $this->room->academic_year_id);
        foreach (['matriculas.ver', 'matriculas.gestionar', 'matriculas.masiva'] as $key) {
            $role->revokePermissionTo($key);
            $this->actingAs(User::factory()->create()->assignRole('secretaria'), 'api');
            $this->getJson(self::URL.'/options')->assertForbidden();
            $this->getJson($this->search())->assertForbidden();
            $this->postJson(self::URL, [])->assertForbidden();
            $role->givePermissionTo($key);
        }
    }

    public function test_search_only_lists_eligible_students_and_supports_paging(): void
    {
        for ($i = 0; $i < 16; $i++) {
            $this->data();
        }
        $this->data('inactivo');
        $this->data('egresado');
        Enrollment::create($this->data() + ['status' => 'retirado']);
        $this->getJson($this->search())->assertOk()->assertJsonCount(15, 'data')->assertJsonPath('total', 16)->assertJsonMissingPath('data.0.document_number');
        $this->getJson($this->search('&page=2'))->assertJsonCount(1, 'data');
        $this->getJson($this->search('&q=ana%20uno%20A2600016'))->assertJsonCount(1, 'data');
        $this->getJson($this->search('&q=%25'))->assertJsonCount(0, 'data');
    }

    public function test_previous_year_is_optional_and_history_is_preserved(): void
    {
        $student = $this->data();
        $other = AcademicYear::where('name', '2025')->firstOrFail();
        $room = $this->room->replicate();
        $room->academic_year_id = $other->id;
        $room->save();
        Enrollment::create(['student_id' => $student['student_id'], 'grade_section_id' => $room->id, 'academic_year_id' => $other->id, 'status' => 'culminado', 'enrollment_date' => '2025-03-01']);
        $this->getJson($this->search())->assertJsonPath('total', 1);
        $this->postJson(self::URL, $this->payload([$student['student_id'], $this->data()['student_id']]))->assertCreated()->assertJsonPath('data.created', 2);
        $this->assertDatabaseCount('enrollments', 3);
        $this->getJson($this->search())->assertJsonPath('total', 0);
    }

    public function test_capacity_is_informational_and_duplicate_submit_is_rejected(): void
    {
        $ids = [];
        for ($i = 0; $i < 105; $i++) {
            $ids[] = $this->data()['student_id'];
        }
        $this->postJson(self::URL, $this->payload($ids))->assertCreated()->assertJsonPath('data.created', 105);
        $this->postJson(self::URL, $this->payload($ids))->assertUnprocessable();
        $this->assertDatabaseCount('enrollments', 105);
        $this->assertSame(30, $this->room->fresh()->capacity);
    }

    public function test_changed_selection_prevents_partial_enrollment(): void
    {
        $id = $this->data()['student_id'];
        $taken = $this->data();
        Enrollment::create($taken + ['status' => 'matriculado']);
        foreach ([$taken['student_id'], $this->data('inactivo')['student_id'], 999999] as $bad) {
            $this->postJson(self::URL, $this->payload([$id, $bad]))->assertUnprocessable()->assertJsonValidationErrors('student_ids.1');
        }
        $this->assertDatabaseCount('enrollments', 1);
    }

    public function test_validates_confirmation_date_group_and_destination(): void
    {
        $id = $this->data()['student_id'];
        $body = $this->payload([$id]);
        foreach ([['confirm' => false], ['student_ids' => []], ['student_ids' => [$id, $id]], ['enrollment_date' => '2026-02-30'], ['grade_section_id' => 99999], ['academic_year_id' => AcademicYear::where('name', '2025')->firstOrFail()->id]] as $bad) {
            $this->postJson(self::URL, $bad + $body)->assertUnprocessable();
        }
        $this->room->update(['is_active' => false]);
        $this->postJson(self::URL, $body)->assertUnprocessable();
        $this->assertDatabaseCount('enrollments',0);
    }
}
