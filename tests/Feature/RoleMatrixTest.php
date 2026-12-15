<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RoleMatrixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_access_requires_read_and_write_permissions(): void
    {
        $this->getJson('/api/role-matrix')->assertUnauthorized();
        $user = User::factory()->create()->assignRole('direccion');
        $this->actingAs($user, 'api')->getJson('/api/role-matrix')->assertForbidden();
        $user->givePermissionTo('roles.ver');
        $this->getJson('/api/role-matrix')->assertOk()->assertJsonCount(4, 'data');
        $this->putJson('/api/role-matrix/secretaria', [])->assertForbidden();
    }

    public function test_protected_roles_and_out_of_scope_permissions_are_rejected(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('administrador'), 'api');
        $this->putJson('/api/role-matrix/administrador', [])->assertForbidden();
        $this->putJson('/api/role-matrix/otro', [])->assertNotFound();
        foreach (['usuarios.asignar_roles', 'roles.gestionar', 'asistencia.ver', 'justificaciones.revisar'] as $key) {
            $this->putJson('/api/role-matrix/auxiliar', ['previous' => [], 'permissions' => [$key]])
                ->assertUnprocessable();
        }
    }

    public function test_changes_survive_seeding_and_conflicting_edits_are_rejected(): void
    {
        $admin = User::factory()->create()->assignRole('administrador');
        $staff = User::factory()->create()->assignRole('secretaria');
        $this->actingAs($admin, 'api');
        $before = Role::findByName('secretaria', 'api')->permissions->pluck('name')->all();
        $after = array_values(array_diff($before, ['estudiantes.crear', 'estudiantes.importar']));
        $path = '/api/role-matrix/secretaria';
        $this->putJson($path, ['previous' => $before, 'permissions' => $after])
            ->assertOk()->assertJsonPath('data.removed', ['estudiantes.crear', 'estudiantes.importar']);
        $this->putJson($path, ['previous' => $before, 'permissions' => []])->assertStatus(409);
        $this->seed(RolePermissionSeeder::class);
        $this->actingAs($staff->fresh(), 'api')->postJson('/api/students')->assertForbidden();
        $this->actingAs($admin, 'api')->putJson($path, ['previous' => $after, 'permissions' => $before])->assertOk();
        $this->assertTrue($staff->fresh()->can('estudiantes.crear'));
    }

    public function test_auxiliary_matrix_requires_access_without_granting_it_automatically(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('administrador'), 'api');
        $row = collect($this->getJson('/api/role-matrix')->assertOk()->json('data'))->firstWhere('name', 'auxiliar');
        $this->assertSame('asistencia.asignada', $row['requires']['asistencia.registrar_manual']);
        $this->assertSame('asignaciones.propias', $row['requires']['asistencia.asignada']);
        $this->assertSame('asistencia.asignada', $row['requires']['justificaciones.crear']);
        $this->assertSame('asistencia.asignada', $row['requires']['justificaciones.ver']);
        $this->assertSame('reportes.asignados', $row['requires']['reportes.ver']);
        $path = '/api/role-matrix/auxiliar';
        $before = $row['permissions'];
        foreach ($row['requires'] as $permission => $required) {
            $this->putJson($path, ['previous' => $before, 'permissions' => [$permission]])
                ->assertUnprocessable()->assertJsonValidationErrors('permissions');
        }
        $read = ['asignaciones.propias', 'asistencia.asignada', 'justificaciones.ver'];
        $this->putJson($path, ['previous' => $before, 'permissions' => $read])->assertOk();
        $this->putJson($path, ['previous' => $read, 'permissions' => ['asignaciones.propias']])->assertOk();
        $this->putJson($path, ['previous' => ['asignaciones.propias'], 'permissions' => []])->assertOk();
    }
}
