<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\GradeSection;
use App\Models\Person;
use App\Models\User;
use App\Services\Enrollment\EnrollmentService;
use App\Services\User\SchoolRoles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EnrollmentFoundationTest extends TestCase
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

    public function test_photo_indicator_and_filter_follow_the_current_student_photo(): void
    {
        $service = app(EnrollmentService::class);
        $item = $service->create($this->data());
        $item->student->forceFill(['photo_path' => 'private/example.jpg'])->save();
        for ($i = 0; $i < 6; $i++) {
            $service->create($this->data());
        }

        $url = '/api/enrollments?grade_section_id='.$this->room->id.'&per_page=5';
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 7);
        $this->getJson($url.'&has_photo=1&status=matriculado')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $item->id)
            ->assertJsonPath('data.0.student.has_photo', true)
            ->assertJsonMissingPath('data.0.student.photo_path')
            ->assertJsonMissingPath('data.0.student.photo_version')
            ->assertJsonMissingPath('data.0.student.photo_updated_at');
        $this->getJson($url.'&has_photo=0&page=2')->assertOk()
            ->assertJsonPath('meta.total', 6)->assertJsonPath('data.0.student.has_photo', false);
        $this->getJson($url.'&has_photo=0&search=A2600001')->assertOk()->assertJsonPath('meta.total', 0);
        $item->student->forceFill(['photo_path' => null])->save();
        $this->getJson($url.'&has_photo=0&search=A2600001')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($url.'&has_photo=bad')->assertUnprocessable()->assertJsonValidationErrors('has_photo');
        $this->actingAs(User::factory()->create(), 'api');
        $this->getJson($url.'&has_photo=1')->assertForbidden();
    }

    public function test_credential_print_exposes_only_the_permitted_photo_version(): void
    {
        $enrollment = app(EnrollmentService::class)->create($this->data());
        $student = $enrollment->student;
        $url = '/api/credential-print/students?academic_year_id='.$this->room->academic_year_id.'&grade_section_id='.$this->room->id;
        $this->getJson($url)->assertOk()->assertJsonPath('data.students.0.has_photo', false)
            ->assertJsonPath('data.students.0.photo_version', null);
        $student->forceFill(['photo_path' => 'private/a.jpg'])->save();
        $version = $student->photoInfo()['photo_version'];
        $this->getJson($url)->assertOk()->assertJsonPath('data.students.0.has_photo', true)
            ->assertJsonPath('data.students.0.photo_version', $version)
            ->assertJsonMissingPath('data.students.0.photo_path')->assertDontSee('private/a.jpg', false);
        $student->forceFill(['photo_path' => 'private/b.jpg'])->save();
        $this->assertNotSame($version, $this->getJson($url)->assertOk()->json('data.students.0.photo_version'));
        $this->getJson('/api/students/'.$student->id.'/photo?v='.$version)->assertStatus(409);

        $user = User::factory()->create();
        $this->actingAs($user, 'api');
        $this->getJson($url)->assertForbidden();
        $user->givePermissionTo('credenciales.imprimir');
        $this->getJson($url)->assertOk()->assertJsonPath('data.students.0.has_photo', null)
            ->assertJsonPath('data.students.0.photo_version', null);
        $this->getJson('/api/students/'.$student->id.'/photo')->assertForbidden();
    }

    public function test_capacity_is_informational_for_creation_and_classroom_changes(): void
    {
        $this->room->update(['capacity' => 30]);
        $service = app(EnrollmentService::class);
        for ($i = 0; $i < 30; $i++) {
            $service->create($this->data());
        }
        $this->postJson('/api/enrollments', $this->data())->assertCreated()->assertJsonPath('data.status', 'matriculado');
        $this->assertSame(31, $this->room->enrollments()->count());
        $other = GradeSection::where('academic_year_id', $this->room->academic_year_id)->where('is_active', true)->whereKeyNot($this->room->id)->firstOrFail();
        $item = $service->create(['grade_section_id' => $other->id] + $this->data());
        $this->patchJson('/api/enrollments/'.$item->id, ['grade_section_id' => $this->room->id])->assertOk();
        $this->assertSame(32, $this->room->enrollments()->count());
        $this->assertSame(30, $this->room->refresh()->capacity);
    }

    public function test_duplicate_is_blocked_and_a_new_year_preserves_history(): void
    {
        $data = $this->data();
        $original = app(EnrollmentService::class)->create($data + ['status' => 'culminado']);
        $this->postJson('/api/enrollments', $data)->assertUnprocessable()->assertJsonValidationErrors('student_id');
        $year = AcademicYear::create(['name' => '2097', 'start_date' => '2097-03-01', 'end_date' => '2097-12-20']);
        $new = $this->room->replicate();
        $new->academic_year_id = $year->id;
        $new->save();
        $data['academic_year_id'] = $year->id;
        $data['enrollment_date'] = '2097-03-10';
        $this->postJson('/api/enrollments', $data)->assertUnprocessable()->assertJsonValidationErrors('grade_section_id');
        $data['grade_section_id'] = $new->id;
        $this->postJson('/api/enrollments', $data)->assertCreated();
        $this->assertSame('culminado', $original->refresh()->status->value);
        $this->assertSame(2, Enrollment::where('student_id', $data['student_id'])->count());
        $this->patchJson('/api/enrollments/'.$original->id, ['grade_section_id' => $new->id])->assertUnprocessable();
        $this->patchJson('/api/enrollments/'.$original->id, ['academic_year_id' => $year->id])->assertUnprocessable();
    }

    public function test_inactive_students_and_inactive_rooms_are_rejected(): void
    {
        foreach (['inactivo', 'egresado'] as $status) {
            $this->postJson('/api/enrollments', $this->data($status))->assertUnprocessable()->assertJsonValidationErrors('student_id');
        }
        $this->room->update(['is_active' => false]);
        $this->postJson('/api/enrollments', $this->data())->assertUnprocessable()->assertJsonValidationErrors('grade_section_id');
        $this->assertSame(0, $this->room->enrollments()->count());
    }

    public function test_bulk_permissions_and_restrictions_on_existing_installations(): void
    {
        $permissions = ['importaciones.ver', ...array_keys(SchoolRoles::BULK_REQUIREMENTS)];
        foreach (['administrador', 'secretaria', 'direccion', 'auxiliar'] as $role) {
            $actual = Role::findByName($role, 'api')->permissions->pluck('name')->all();
            $expected = match ($role) {
                'direccion' => ['importaciones.ver'],'auxiliar' => [],default => $permissions
            };
            $this->assertEqualsCanonicalizing($expected, array_intersect($actual, $permissions));
        }
        Permission::where('guard_name', 'api')->whereIn('name', $permissions)->delete();
        $staff = Role::findByName('secretaria', 'api');
        $staff->revokePermissionTo('matriculas.gestionar');
        $this->seed(RolePermissionSeeder::class);
        $staff->refresh();
        $this->assertFalse($staff->hasPermissionTo('matriculas.continuidad'));
        $this->assertTrue($staff->hasPermissionTo('estudiantes.importar'));
        $this->assertTrue($staff->hasPermissionTo('importaciones.cancelar'));
        $staff->revokePermissionTo('estudiantes.importar');
        $this->seed(RolePermissionSeeder::class);
        $this->assertFalse($staff->fresh()->hasPermissionTo('estudiantes.importar'));
        $this->actingAs(User::factory()->create()->assignRole('administrador'), 'api');
        $before = $staff->fresh()->permissions->pluck('name')->all();
        $this->putJson('/api/role-matrix/secretaria', ['previous' => $before, 'permissions' => [...$before, 'matriculas.continuidad']])->assertUnprocessable();
    }

    public function test_a_student_can_only_appear_once_per_batch(): void
    {
        $data = $this->data();
        $id = DB::table('enrollment_batches')->insertGetId(['created_by' => auth('api')->id(), 'request_key' => Str::uuid()->toString(), 'type' => 'manual', 'academic_year_id' => $data['academic_year_id']]);
        $item = ['enrollment_batch_id' => $id, 'student_id' => $data['student_id']];
        DB::table('enrollment_batch_items')->insert($item);
        $this->assertDatabaseHas('enrollment_batches', ['id' => $id, 'status' => 'draft']);
        $this->assertDatabaseMissing('enrollments', ['student_id' => $data['student_id']]);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('enrollment_batch_items')->insert($item);
    }

    public function test_row_number_is_unique_within_each_sheet_of_a_file(): void
    {
        $id = DB::table('import_batches')->insertGetId(['created_by' => auth('api')->id(), 'request_key' => Str::uuid()->toString(), 'type' => 'integral', 'original_name' => 'demo.xlsx', 'file_hash' => hash('sha256', 'demo')]);
        $row = ['import_batch_id' => $id, 'sheet' => 'Estudiantes', 'row_number' => 2];
        DB::table('import_rows')->insert($row);
        DB::table('import_rows')->insert(['sheet' => 'Apoderados'] + $row);
        $this->assertDatabaseCount('import_rows', 2);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('import_rows')->insert($row);
    }
}
