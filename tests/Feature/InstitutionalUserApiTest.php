<?php

namespace Tests\Feature;

use App\Models\Guardian;
use App\Models\InstitutionSetting;
use App\Models\Person;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class InstitutionalUserApiTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/institutional-users';
    private User $admin;
    private User $family;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => str_repeat('x', 80)]);
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('administrador');
        $person = Person::create([
            'document_type' => 'DNI', 'document_number' => '10345678',
            'first_names' => 'Andrea', 'paternal_surname' => 'Rojas',
            'maternal_surname' => 'Luna', 'is_active' => true,
        ]);
        Guardian::create(['person_id' => $person->id, 'guardian_code' => 'P2600011', 'is_active' => true]);
        $this->family = User::factory()->create(['person_id' => $person->id]);
        $this->actingAs($this->admin, 'api');
    }

    public function test_list_filters_and_detail_include_only_safe_fields(): void
    {
        $this->getJson(self::BASE.'?per_page=1')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.password');
        foreach (['P2600011', '10345678', 'Rojas', $this->family->email] as $term) {
            $this->getJson(self::BASE.'?search='.urlencode($term).'&profile_type=guardian')
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->family->id);
        }
        $this->getJson(self::BASE.'?role=administrador')->assertJsonCount(1, 'data');
        $this->getJson(self::BASE.'?profile_type=unknown')->assertUnprocessable();
        $this->getJson(self::BASE.'/'.$this->family->id)->assertOk()
            ->assertJsonPath('data.available_profiles.0.code', 'P2600011')
            ->assertJsonMissingPath('data.session_version');
        $this->getJson(self::BASE.'/'.$this->admin->id)->assertOk()
            ->assertJsonPath('data.person', null)->assertJsonPath('data.available_profiles', []);
        $this->getJson('/api/roles')->assertOk()->assertJsonCount(4, 'data');
    }

    public function test_account_creation_rejects_a_second_account_for_the_same_person(): void
    {
        InstitutionSetting::create(['name' => 'Colegio', 'abbreviation' => 'acp']);
        $personId = $this->family->person_id;
        $this->family->delete();
        $payload = [
            'person_id' => $personId, 'profile_type' => 'guardian',
            'password' => 'Prueba2026x', 'password_confirmation' => 'Prueba2026x',
        ];
        $this->postJson(self::BASE, $payload)->assertCreated()
            ->assertJsonPath('data.email', 'p2600011@acp.com')->assertJsonPath('data.roles', []);
        $this->postJson(self::BASE, $payload)->assertUnprocessable()->assertJsonValidationErrors('person_id');
    }

    public function test_non_admin_cannot_manage_accounts_or_view_roles(): void
    {
        $url = self::BASE.'/'.$this->admin->id;
        $this->actingAs($this->family->assignRole('secretaria'), 'api');
        $this->getJson(self::BASE)->assertForbidden();
        $this->getJson($url)->assertForbidden();
        $this->getJson('/api/roles')->assertForbidden();
        $this->patchJson($url.'/password')->assertForbidden();
        $this->patchJson($url.'/status')->assertForbidden();
        $this->putJson($url.'/roles', ['roles' => []])->assertForbidden();
    }

    public function test_last_active_admin_cannot_be_disabled_or_demoted(): void
    {
        $url = self::BASE.'/'.$this->admin->id;
        $other = User::factory()->create(['is_active' => false])->assignRole('administrador');
        $this->patchJson($url.'/status', ['is_active' => false])->assertUnprocessable();
        $this->putJson($url.'/roles', ['roles' => ['direccion']])->assertUnprocessable();
        $this->assertTrue($this->admin->fresh()->hasRole('administrador'));
        $this->patchJson(self::BASE.'/'.$other->id.'/status', ['is_active' => true])->assertOk();
        $this->putJson($url.'/roles', ['roles' => []])->assertOk()->assertJsonPath('data.roles', []);
    }

    public function test_roles_replace_atomically_and_invalid_requests_preserve_assignments(): void
    {
        $url = self::BASE.'/'.$this->family->id;
        $this->putJson($url.'/roles', ['roles' => ['secretaria', 'direccion']])
            ->assertOk()->assertJsonPath('data.roles', ['direccion', 'secretaria']);
        foreach ([['desconocido'], ['direccion', 'direccion']] as $invalid) {
            $this->putJson($url.'/roles', ['roles' => $invalid])->assertUnprocessable();
        }
        $this->assertCount(2, $this->family->fresh()->roles);
        $this->putJson($url.'/roles', ['roles' => []])->assertOk()->assertJsonPath('data.roles', []);
        $this->patchJson($url.'/status', ['is_active' => false])->assertOk();
        $this->getJson(self::BASE.'?is_active=0')->assertJsonCount(1, 'data');
        $this->putJson($url.'/roles', ['roles' => ['direccion']])->assertUnprocessable();
    }

    private function bearer(string $token): array
    {
        Auth::forgetGuards();
        app('tymon.jwt')->unsetToken();
        return ['Authorization' => 'Bearer '.$token];
    }

    public function test_deactivation_and_reactivation_do_not_restore_an_old_web_session(): void
    {
        $token = Auth::guard('api')->login($this->family);
        $url = self::BASE.'/'.$this->family->id.'/status';
        $this->actingAs($this->admin, 'api');
        $this->patchJson($url, ['is_active' => false])->assertOk();
        $this->patchJson($url, ['is_active' => true])->assertOk();
        $this->getJson('/api/auth/me', $this->bearer($token))->assertUnauthorized();
        $this->postJson('/api/auth/refresh', [], $this->bearer($token))->assertUnauthorized();
    }

    public function test_password_reset_revokes_web_mobile_and_push_access(): void
    {
        $web = Auth::guard('api')->login($this->family);
        $mobile = $this->postJson('/api/mobile/auth/login', [
            'installation_key' => str_repeat('a', 64),
            'email' => $this->family->email, 'password' => 'password',
        ])->assertOk()->json();
        $this->putJson('/api/guardian/push-device', ['fcm_token' => 'device'], $this->bearer($mobile['token']))->assertOk();
        $this->bearer('');
        $this->actingAs($this->admin, 'api');
        $url = self::BASE.'/'.$this->family->id.'/password';
        $this->patchJson($url, ['password' => 'short'])->assertUnprocessable();
        $this->assertDatabaseCount('guardian_sessions', 1);
        $this->patchJson($url, [
            'password' => 'NuevaClave987', 'password_confirmation' => 'NuevaClave987',
        ])->assertOk();
        foreach (['guardian_sessions', 'guardian_refresh_tokens', 'guardian_push_devices'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->getJson('/api/auth/me', $this->bearer($web))->assertUnauthorized();
        $this->getJson('/api/guardian/students', $this->bearer($mobile['token']))->assertUnauthorized();
        $this->postJson('/api/mobile/auth/refresh', [], $this->bearer($mobile['refresh_token']))->assertUnauthorized();
        $this->postJson('/api/auth/login', [
            'email' => $this->family->email, 'password' => 'password',
        ])->assertUnauthorized();
        $new = $this->postJson('/api/auth/login', [
            'email' => $this->family->email, 'password' => 'NuevaClave987',
        ])->assertOk()->json('token');
        $refreshed = $this->postJson('/api/auth/refresh', [], $this->bearer($new))->assertOk()->json('token');
        $this->getJson('/api/auth/me', $this->bearer($refreshed))->assertOk();
    }
}
