<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RolePermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_unassigned_user_has_no_administrative_access(): void
    {
        $this->actingAs(User::factory()->create(), 'api');
        foreach (['students', 'persons', 'enrollments', 'employees', 'credential-print/students',
            'attendance-days', 'attendance-justifications', 'institution-settings', 'assistant/classrooms'] as $path) {
            $this->getJson('/api/'.$path)->assertForbidden();
        }
        $this->postJson('/api/institutional-users')->assertForbidden();
        $this->postJson('/api/attendance-marks/manual')->assertForbidden();
    }

    public function test_secretary_registers_and_updates_but_direction_can_only_read(): void
    {
        $person = Person::create([
            'document_type' => 'DNI', 'document_number' => '12345678',
            'first_names' => 'Luis', 'paternal_surname' => 'Pérez', 'maternal_surname' => 'Ríos',
        ]);
        $this->actingAs(User::factory()->create()->assignRole('secretaria'), 'api');
        $id = $this->postJson('/api/students', ['person_id' => $person->id])
            ->assertCreated()->json('data.id');
        $this->patchJson("/api/students/$id", ['status' => 'inactivo'])->assertOk();
        $this->deleteJson("/api/students/$id")->assertForbidden();
        $this->getJson('/api/employees')->assertForbidden();
        $this->postJson('/api/institutional-users')->assertForbidden();

        $this->actingAs(User::factory()->create()->assignRole('direccion'), 'api');
        $this->getJson('/api/students')->assertOk();
        $this->getJson("/api/students/$id")->assertOk();
        $this->patchJson("/api/students/$id", ['status' => 'activo'])->assertForbidden();
        $this->postJson('/api/students')->assertForbidden();
        $this->getJson("/api/students/$id/qr-card")->assertForbidden();
        $this->getJson('/api/attendance-days')->assertOk();
        $this->assertDatabaseHas('students', ['id' => $id, 'status' => 'inactivo']);
    }

    public function test_role_assignment_is_explicit_repeatable_and_revocable(): void
    {
        $user = User::factory()->create();
        $args = ['email' => $user->email, 'rol' => 'administrador'];
        $this->artisan('acceso:rol', $args)->assertSuccessful();
        $this->seed(RolePermissionSeeder::class);
        $this->artisan('acceso:rol', $args)->assertSuccessful();
        $this->actingAs($user->fresh(), 'api');
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('roles', ['administrador'])
            ->assertJsonFragment(['usuarios.crear']);
        $this->putJson('/api/institution-settings', ['name' => 'Colegio', 'abbreviation' => 'acp'])->assertCreated();
        $this->postJson('/api/institutional-users')->assertUnprocessable();
        $this->postJson('/api/attendance-marks/manual')->assertForbidden();
        $this->artisan('acceso:rol', $args + ['--retirar' => true])->assertFailed();
        User::factory()->create()->assignRole('administrador');
        $this->artisan('acceso:rol', $args + ['--retirar' => true])->assertSuccessful();
        $this->actingAs($user->fresh(), 'api')->getJson('/api/students')->assertForbidden();
    }

    public function test_web_login_returns_permissions_for_the_api_guard(): void
    {
        config(['jwt.secret' => str_repeat('x', 80)]);
        $user = User::factory()->create()->assignRole('direccion');
        $response = $this->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'password',
        ])->assertOk()->assertJsonPath('roles', ['direccion']);
        $this->assertContains('estudiantes.ver', $response->json('permissions'));
        $this->assertNotContains('estudiantes.editar', $response->json('permissions'));
    }

    public function test_public_kiosk_still_validates_scans_without_a_login(): void
    {
        $this->postJson('/api/attendance/scan')->assertUnprocessable()->assertJsonValidationErrors('qr');
    }
}
