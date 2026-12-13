<?php

namespace Tests\Feature;

use App\Models\Guardian;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GuardianSessionTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/mobile/auth/';
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => str_repeat('x', 80), 'jwt.refresh_ttl' => 20160]);
        $person = Person::create([
            'document_type' => 'DNI', 'document_number' => '10000001',
            'first_names' => 'Alex', 'paternal_surname' => 'Mendoza',
            'maternal_surname' => 'Torres', 'is_active' => true,
        ]);
        Guardian::create(['person_id' => $person->id, 'guardian_code' => 'P2600001', 'is_active' => true]);
        $this->user = User::factory()->create(['person_id' => $person->id]);
    }

    private function login(): array
    {
        return $this->postJson(self::BASE.'login', [
            'email' => $this->user->email, 'password' => 'password',
        ])->assertOk()->assertJsonStructure(['token', 'refresh_token', 'available_profiles'])->json();
    }

    private function bearer(string $value): array
    {
        Auth::forgetGuards();
        app('tymon.jwt')->unsetToken();
        return ['Authorization' => 'Bearer '.$value];
    }

    public function test_rotates_and_rejects_replay_only_on_that_installation(): void
    {
        $a = $this->login();
        $b = $this->login();
        $this->getJson('/api/auth/me', $this->bearer($a['token']))->assertOk();
        $headers = $this->bearer($a['refresh_token']);
        $new = $this->postJson(self::BASE.'refresh', [], $headers)->assertOk()->json();
        $this->assertNotSame($a['refresh_token'], $new['refresh_token']);
        $this->getJson('/api/auth/me', $this->bearer($a['token']))->assertUnauthorized();
        $this->getJson('/api/guardian/students', $this->bearer($new['token']))->assertOk();
        $this->postJson(self::BASE.'refresh', [], $headers)->assertUnauthorized();
        $this->getJson('/api/auth/me', $this->bearer($new['token']))->assertUnauthorized();
        $this->getJson('/api/auth/me', $this->bearer($b['token']))->assertOk();
    }

    public function test_logout_revokes_both_credentials_and_is_idempotent(): void
    {
        $pair = $this->login();
        $headers = $this->bearer($pair['refresh_token']);
        $this->postJson(self::BASE.'logout', [], $headers)->assertOk();
        $this->postJson(self::BASE.'logout', [], $headers)->assertOk();
        $this->postJson(self::BASE.'refresh', [], $headers)->assertUnauthorized();
        $this->getJson('/api/auth/me', $this->bearer($pair['token']))->assertUnauthorized();
    }

    public function test_inactive_profile_loses_session(): void
    {
        $pair = $this->login();
        Guardian::query()->update(['is_active' => false]);
        $this->postJson(self::BASE.'refresh', [], $this->bearer($pair['refresh_token']))->assertForbidden();
        $this->assertDatabaseCount('guardian_sessions', 0);
    }

    public function test_expired_session_and_invalid_credentials_are_rejected(): void
    {
        $pair = $this->login();
        $this->postJson('/api/auth/refresh', [], $this->bearer($pair['token']))->assertForbidden();
        $this->postJson(self::BASE.'refresh', [], $this->bearer($pair['token']))->assertUnauthorized();
        DB::table('guardian_sessions')->update(['expires_at' => now()->subMinute()]);
        $this->postJson(self::BASE.'refresh', [], $this->bearer($pair['refresh_token']))->assertUnauthorized();
        $this->assertDatabaseCount('guardian_refresh_tokens', 0);
    }

    public function test_wrong_password_and_non_guardian_never_get_a_session(): void
    {
        $this->postJson(self::BASE.'login', [
            'email' => $this->user->email, 'password' => 'incorrect',
        ])->assertUnauthorized();
        $other = User::factory()->create();
        $this->postJson(self::BASE.'login', [
            'email' => $other->email, 'password' => 'password',
        ])->assertForbidden();
        $this->assertDatabaseCount('guardian_sessions', 0);
    }

    public function test_web_login_and_me_still_work(): void
    {
        $jwt = $this->postJson('/api/auth/login', [
            'email' => $this->user->email, 'password' => 'password',
        ])->assertOk()->assertJsonMissingPath('refresh_token')->json('token');
        $this->getJson('/api/auth/me', $this->bearer($jwt))->assertOk();
        $this->assertDatabaseCount('guardian_sessions', 0);
    }

    private const DEVICE = '/api/guardian/push-device';

    private function loginInstallation(string $key, ?User $user = null): array
    {
        return $this->postJson(self::BASE.'login', [
            'email' => ($user ?? $this->user)->email, 'password' => 'password', 'installation_key' => $key,
        ])->assertOk()->json();
    }

    public function test_register_rotate_and_unlink_a_device(): void
    {
        $pair = $this->loginInstallation(str_repeat('a', 64));
        foreach (['first', 'first', 'second'] as $token) {
            $this->putJson(self::DEVICE, ['fcm_token' => $token], $this->bearer($pair['token']))
                ->assertOk()->assertJsonPath('registered', true);
        }
        $this->assertDatabaseCount('guardian_push_devices', 1);
        $row = DB::table('guardian_push_devices')->first();
        $this->assertSame(hash('sha256', 'second'), $row->token_hash);
        $this->assertSame('second', \Illuminate\Support\Facades\Crypt::decryptString($row->fcm_token));
        $rotated = $this->postJson(self::BASE.'refresh', [], $this->bearer($pair['refresh_token']))->assertOk()->json();
        $this->deleteJson(self::DEVICE, [], $this->bearer($pair['token']))->assertUnauthorized();
        $this->deleteJson(self::DEVICE, [], $this->bearer($rotated['token']))->assertOk();
        $this->assertDatabaseCount('guardian_push_devices', 0);
    }

    public function test_switching_family_preserves_other_phone_and_ignores_late_logout(): void
    {
        $key = str_repeat('b', 64);
        $a = $this->loginInstallation($key);
        $otherPhone = $this->loginInstallation(str_repeat('c', 64));
        $this->putJson(self::DEVICE, ['fcm_token'=>'redmi'], $this->bearer($a['token']))->assertOk();
        $this->putJson(self::DEVICE, ['fcm_token'=>'other'], $this->bearer($otherPhone['token']))->assertOk();
        $person = Person::create(['document_type'=>'DNI','document_number'=>'10000002',
            'first_names'=>'Prueba','paternal_surname'=>'Dos','maternal_surname'=>'Tres','is_active'=>true]);
        Guardian::create(['person_id'=>$person->id,'guardian_code'=>'P2600002','is_active'=>true]);
        $secondUser = User::factory()->create(['person_id'=>$person->id]);
        $b = $this->loginInstallation($key, $secondUser);
        $this->assertDatabaseCount('guardian_push_devices', 1);
        $this->putJson(self::DEVICE, ['fcm_token'=>'redmi'], $this->bearer($b['token']))->assertOk();
        $this->putJson(self::DEVICE, ['fcm_token'=>'late'], $this->bearer($a['token']))->assertUnauthorized();
        $this->postJson(self::BASE.'logout', [], $this->bearer($a['refresh_token']))->assertOk();
        $this->assertDatabaseCount('guardian_push_devices', 2);
        $this->postJson(self::BASE.'logout', [], $this->bearer($b['refresh_token']))->assertOk();
        $this->assertDatabaseCount('guardian_push_devices', 1);
        $this->assertDatabaseHas('guardian_push_devices', ['token_hash'=>hash('sha256','other')]);
    }

    public function test_registration_requires_an_active_mobile_session_and_signed_in_owner(): void
    {
        $this->putJson(self::DEVICE, ['fcm_token'=>'x'])->assertUnauthorized();
        $web = $this->postJson('/api/auth/login',['email'=>$this->user->email,'password'=>'password'])->json('token');
        $this->putJson(self::DEVICE,['fcm_token'=>'x'],$this->bearer($web))->assertForbidden();
        $legacy = $this->login();
        $this->putJson(self::DEVICE,['fcm_token'=>'x'],$this->bearer($legacy['token']))->assertStatus(412);
        $mobile = $this->loginInstallation(str_repeat('d',64));
        $this->putJson(self::DEVICE,['fcm_token'=>'x','guardian_id'=>2],$this->bearer($mobile['token']))->assertUnprocessable();
        Guardian::query()->update(['is_active'=>false]);
        $this->putJson(self::DEVICE,['fcm_token'=>'x'],$this->bearer($mobile['token']))->assertForbidden();
        $this->assertDatabaseCount('guardian_push_devices',0);
    }

    public function test_mobile_session_stays_scoped_even_for_a_web_administrator(): void
    {
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $this->user->assignRole('administrador');
        $token = $this->login()['token'];
        $this->getJson('/api/auth/me', $this->bearer($token))->assertOk()
            ->assertJsonPath('roles', [])->assertJsonPath('permissions', []);
        $this->getJson('/api/students', $this->bearer($token))->assertForbidden();
        $this->getJson('/api/guardian/students', $this->bearer($token))->assertOk();
    }
}
