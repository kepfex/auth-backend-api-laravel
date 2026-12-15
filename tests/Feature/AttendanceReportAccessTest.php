<?php

namespace Tests\Feature;

use App\Models\AssistantAssignment;
use App\Models\AttendanceSchedule;
use App\Models\Employee;
use App\Models\GradeSection;
use App\Models\Person;
use App\Models\Position;
use App\Models\User;
use App\Services\Attendance\Reports\AttendanceReportScope;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AttendanceReportAccessTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/attendance-reports/access?date=2026-10-15&report=';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function assistant(): array
    {
        $p = Person::create(['document_type' => 'DNI', 'document_number' => '12347890', 'first_names' => 'Ana', 'paternal_surname' => 'Rojas', 'maternal_surname' => 'Torres', 'is_active' => true]);
        $employee = Employee::create(['person_id' => $p->id, 'employee_code' => 'E2600456', 'is_active' => true]);
        $employee->positions()->attach(Position::where('code', 'AUXILIAR_EDUCACION')->firstOrFail()->id);
        $room = GradeSection::firstOrFail();
        AssistantAssignment::create(['employee_id' => $employee->id, 'grade_section_id' => $room->id, 'start_date' => '2026-10-10', 'end_date' => '2026-10-15', 'is_active' => true]);

        return [User::factory()->create(['person_id' => $p->id])->assignRole('auxiliar'), $room, $employee];
    }

    public function test_guest_inactive_and_unassigned_accounts_are_denied(): void
    {
        $this->getJson(self::URL.'diario')->assertUnauthorized();
        foreach ([User::factory()->create(), User::factory()->create(['is_active' => false])->assignRole('direccion'), User::factory()->create()->assignRole('auxiliar')] as $user) {
            $this->actingAs($user, 'api')->getJson(self::URL.'diario')->assertForbidden();
        }
    }

    public function test_institutional_matrix_and_validation(): void
    {
        foreach (['administrador', 'direccion', 'secretaria'] as $name) {
            $this->actingAs(User::factory()->create()->assignRole($name), 'api');
            foreach (['diario', 'mensual', 'individual', 'incidencias', 'justificaciones', 'riesgo', 'estadisticas'] as $report) {
                $res = $this->getJson(self::URL.$report.'&format=pdf');
                if ($name === 'secretaria' && ! in_array($report, ['diario', 'mensual', 'individual'])) {
                    $res->assertForbidden();
                } else {
                    $res->assertOk()->assertJsonPath('data.scope', 'institution')->assertJsonCount(11, 'data.legend');
                }
            }
        }
        $this->getJson(self::URL.'diario&format=csv')->assertUnprocessable();
        $this->getJson(self::URL.'ver')->assertUnprocessable();
        $this->getJson(str_replace('10-15', '02-30', self::URL).'diario')->assertUnprocessable();
    }

    public function test_assistant_scope_is_inclusive_and_cannot_be_overridden(): void
    {
        [$user,$room,$employee] = $this->assistant();
        $this->actingAs($user, 'api');
        foreach (['09' => [], '10' => [$room->id], '15' => [$room->id], '16' => []] as $day => $ids) {
            $this->getJson(str_replace('10-15', '10-'.$day, self::URL).'individual&format=excel&scope=institution')
                ->assertOk()->assertJsonPath('data.scope', 'assigned')->assertJsonPath('data.grade_section_ids', $ids);
        }
        $this->getJson(self::URL.'estadisticas')->assertForbidden();
        $this->getJson(self::URL.'diario&grade_section_id='.GradeSection::where('id', '!=', $room->id)->firstOrFail()->id)->assertNotFound();
        $employee->update(['is_active' => false]);
        $this->actingAs($user->fresh(), 'api')->getJson(self::URL.'diario')->assertForbidden();
    }

    public function test_multiple_roles_do_not_mix_scope_or_export_rights(): void
    {
        [$user,$room] = $this->assistant();
        $user->assignRole('secretaria');
        $this->actingAs($user, 'api');
        $this->getJson(self::URL.'diario')->assertJsonPath('data.scope', 'institution');
        $this->getJson(self::URL.'incidencias')->assertJsonPath('data.scope', 'assigned')->assertJsonPath('data.grade_section_ids', [$room->id]);
        Role::findByName('auxiliar', 'api')->revokePermissionTo('reportes.exportar_pdf');
        $this->getJson(self::URL.'incidencias&format=pdf')->assertForbidden();
        $this->getJson(self::URL.'incidencias&format=excel')->assertOk();
    }

    public function test_range_scope_filters_each_day(): void
    {
        [$user,$room] = $this->assistant();
        $student = Person::create(['document_type' => 'DNI', 'document_number' => '22221111', 'first_names' => 'Juan', 'paternal_surname' => 'Torres', 'maternal_surname' => 'Paz'])->student()->create(['student_code' => 'A2600034']);
        $enrollment = $room->enrollments()->create(['academic_year_id' => $room->academic_year_id, 'student_id' => $student->id, 'enrollment_date' => '2026-03-10', 'status' => 'matriculado']);
        $schedule = AttendanceSchedule::create(['academic_year_id' => $room->academic_year_id, 'educational_level_id' => $room->grade->educational_level_id, 'name' => 'Regular', 'valid_from' => '2026-03-01', 'valid_until' => '2026-12-20', 'schedule_type' => 'regular', 'is_active' => true]);
        foreach (['09', '10', '15', '16'] as $d) {
            $enrollment->attendanceDays()->create(['date' => '2026-10-'.$d, 'attendance_schedule_id' => $schedule->id, 'status' => 'pending']);
        }
        $scope = app(AttendanceReportScope::class);
        $this->assertSame(['10', '15'], $scope->days($user, 'mensual')->orderBy('date')->get()->map(fn ($row) => $row->date->format('d'))->all());
    }

    public function test_installation_and_reseeding_preserve_revocations(): void
    {
        $role = Role::findByName('secretaria', 'api');
        $role->revokePermissionTo('estudiantes.crear');
        Role::findByName('auxiliar', 'api')->syncPermissions([]);
        foreach (Permission::where('name', 'like', 'reportes.%')->get() as $p) {
            $p->delete();
        }
        $this->seed(RolePermissionSeeder::class);
        $this->assertSame(12, Permission::where('guard_name', 'api')->where('name', 'like', 'reportes.%')->count());
        $this->assertFalse(Role::findByName('auxiliar', 'api')->hasPermissionTo('reportes.ver'));
        $this->assertTrue($role->refresh()->hasPermissionTo('reportes.diario'));
        $role->revokePermissionTo('reportes.diario');
        $this->seed(RolePermissionSeeder::class);
        $this->assertFalse($role->refresh()->hasPermissionTo('reportes.diario'));
        $this->assertFalse($role->hasPermissionTo('estudiantes.crear'));
    }

    public function test_role_editor_rejects_elevated_scope_and_missing_permissions(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('administrador'), 'api');
        $before = Role::findByName('auxiliar', 'api')->permissions->pluck('name')->all();
        foreach ([['reportes.institucional'], ['reportes.ver'], ['reportes.exportar_excel'], ['reportes.asignados'], ['reportes.estadisticas']] as $permissions) {
            $this->putJson('/api/role-matrix/auxiliar',['previous' => $before, 'permissions' => $permissions])->assertUnprocessable();
        }
    }
}
