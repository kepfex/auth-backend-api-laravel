<?php

namespace Tests\Feature;

use App\Models\Guardian;
use App\Models\Person;
use App\Models\User;
use App\Services\Push\FcmCredentials;
use App\Services\User\InstitutionalUserAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GuardianSessionTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/mobile/auth/';
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'jwt.secret' => str_repeat('x', 80), 'jwt.ttl' => 60, 'jwt.refresh_ttl' => 20160,
            'guardian.sessions.idle_days' => 90, 'guardian.sessions.max_days' => 365,
        ]);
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

    public function test_mobile_profile_returns_only_own_contact_on_login_me_and_refresh(): void
    {
        $this->user->person->update(['phone' => '999000111', 'email' => 'contacto@example.test']);
        $pair = $this->login();
        $expected = [
            'full_name' => 'Alex Mendoza Torres',
            'phone' => '999000111',
            'contact_email' => 'contacto@example.test',
        ];
        $this->assertSame($expected, $pair['guardian_profile']);
        $this->getJson('/api/auth/me', $this->bearer($pair['token']))
            ->assertOk()->assertJsonPath('guardian_profile', $expected);
        $this->user->person->update(['phone' => null, 'email' => null]);
        $this->postJson(self::BASE.'refresh', [], $this->bearer($pair['refresh_token']))
            ->assertOk()
            ->assertJsonPath('guardian_profile.full_name', 'Alex Mendoza Torres')
            ->assertJsonPath('guardian_profile.phone', null)
            ->assertJsonPath('guardian_profile.contact_email', null)
            ->assertJsonMissingPath('guardian_profile.document_number');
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
        $this->getJson('/api/auth/me', $this->bearer($jwt))->assertOk()->assertJsonMissingPath('guardian_profile');
        $this->assertDatabaseCount('guardian_sessions', 0);
    }

    private const DEVICE = '/api/guardian/push-device';

    private function loginInstallation(string $key, ?User $user = null): array
    {
        return $this->postJson(self::BASE.'login', [
            'email' => ($user ?? $this->user)->email, 'password' => 'password', 'installation_key' => $key,
        ])->assertOk()->json();
    }

    public function test_mobile_refresh_extends_inactivity_but_never_absolute_deadline(): void
    {
        $start = now()->startOfDay();
        $this->travelTo($start);
        $pair = $this->loginInstallation(str_repeat('a', 64));
        $this->assertSame(3600, $pair['expires_in']);
        $absolute = $start->copy()->addDays(365);
        $this->assertDatabaseHas('guardian_sessions', [
            'expires_at' => $start->copy()->addDays(90)->toDateTimeString(),
            'absolute_expires_at' => $absolute->toDateTimeString(),
        ]);

        foreach ([60, 120, 180, 240, 300, 360] as $day) {
            $this->travelTo($start->copy()->addDays($day));
            $old = $pair['refresh_token'];
            $pair = $this->postJson(self::BASE.'refresh', [], $this->bearer($old))->assertOk()->json();
            $this->assertNotSame($old, $pair['refresh_token']);
            $this->assertDatabaseHas('guardian_sessions', [
                'expires_at' => $start->copy()->addDays(min($day + 90, 365))->toDateTimeString(),
                'absolute_expires_at' => $absolute->toDateTimeString(),
            ]);
        }
        $this->travelTo($absolute);
        $this->postJson(self::BASE.'refresh', [], $this->bearer($pair['refresh_token']))->assertUnauthorized();
        $this->assertDatabaseCount('guardian_sessions', 0);
        $this->assertDatabaseCount('guardian_refresh_tokens', 0);
        $this->travelBack();
    }

    public function test_push_is_eligible_after_45_days_but_not_after_90_days_without_refresh(): void
    {
        $start = now()->startOfDay();
        $this->travelTo($start);
        $pair = $this->loginInstallation(str_repeat('b', 64));
        $this->putJson(self::DEVICE, ['fcm_token' => 'test-token'], $this->bearer($pair['token']))->assertOk();
        $this->mock(FcmCredentials::class)->shouldReceive('authorize')->once()
            ->andReturn(['project' => 'aula-test', 'access' => 'test-access']);
        Http::preventStrayRequests();
        Http::fake(['https://fcm.googleapis.com/*' => Http::response(['name' => 'projects/aula-test/messages/123'])]);

        $this->travelTo($start->copy()->addDays(45));
        $this->artisan('push:test-guardian P2600001')->expectsOutputToContain('Aceptados por FCM: 1')->assertSuccessful();

        $this->travelTo($start->copy()->addDays(90));
        $this->artisan('push:test-guardian P2600001')->expectsOutputToContain('Elegibles: 0')->assertSuccessful();
        Http::assertSentCount(1);
        $this->postJson(self::BASE.'refresh', [], $this->bearer($pair['refresh_token']))->assertUnauthorized();
        $this->assertDatabaseCount('guardian_push_devices', 0);
        $this->travelBack();
    }

    public function test_existing_sessions_without_absolute_deadline_keep_original_fixed_expiry(): void
    {
        $start = now()->startOfDay();
        $this->travelTo($start);
        $oldInstallation = $this->loginInstallation(str_repeat('c', 64));
        // Simula una fila conservada por la migración sin ampliar su vigencia.
        DB::table('guardian_sessions')->update([
            'absolute_expires_at' => null, 'expires_at' => $start->copy()->addDays(14),
        ]);
        $legacy = $this->login();
        $this->travelTo($start->copy()->addDays(7));
        foreach ([$oldInstallation, $legacy] as $pair) {
            $this->postJson(self::BASE.'refresh', [], $this->bearer($pair['refresh_token']))->assertOk();
        }
        $this->assertSame(2, DB::table('guardian_sessions')
            ->whereNull('absolute_expires_at')->where('expires_at', $start->copy()->addDays(14))->count());
        $this->travelBack();
    }

    public function test_shorter_absolute_limit_caps_the_initial_mobile_session(): void
    {
        config(['guardian.sessions.idle_days' => 90, 'guardian.sessions.max_days' => 30]);
        $start = now()->startOfDay();
        $this->travelTo($start);
        $this->loginInstallation(str_repeat('d', 64));
        $this->assertDatabaseHas('guardian_sessions', [
            'expires_at' => $start->copy()->addDays(30)->toDateTimeString(),
            'absolute_expires_at' => $start->copy()->addDays(30)->toDateTimeString(),
        ]);
        $this->travelBack();
    }

    public function test_password_reset_revokes_mobile_session_and_push_after_several_weeks(): void
    {
        $start = now()->startOfDay();
        $this->travelTo($start);
        $pair = $this->loginInstallation(str_repeat('e', 64));
        $this->putJson(self::DEVICE, ['fcm_token' => 'test-token'], $this->bearer($pair['token']))->assertOk();
        $this->travelTo($start->copy()->addDays(45));
        app(InstitutionalUserAccess::class)->resetPassword($this->user, 'new-password-123');
        $this->mock(FcmCredentials::class)->shouldNotReceive('authorize');
        $this->artisan('push:test-guardian P2600001')->expectsOutputToContain('Elegibles: 0')->assertSuccessful();
        $this->assertDatabaseCount('guardian_sessions', 0);
        $this->assertDatabaseCount('guardian_push_devices', 0);
        $this->postJson(self::BASE.'refresh', [], $this->bearer($pair['refresh_token']))->assertUnauthorized();
        $this->travelBack();
    }

    public function test_replay_after_long_mobile_refresh_revokes_the_session_and_device(): void
    {
        $start = now()->startOfDay();
        $this->travelTo($start);
        $pair = $this->loginInstallation(str_repeat('a', 64));
        $this->putJson(self::DEVICE, ['fcm_token' => 'test-token'], $this->bearer($pair['token']))->assertOk();
        $this->travelTo($start->copy()->addDays(45));
        $new = $this->postJson(self::BASE.'refresh', [], $this->bearer($pair['refresh_token']))->assertOk()->json();
        $this->assertNotSame($pair['refresh_token'], $new['refresh_token']);
        $this->assertDatabaseCount('guardian_push_devices', 1);
        $this->postJson(self::BASE.'refresh', [], $this->bearer($pair['refresh_token']))->assertUnauthorized();
        $this->assertDatabaseCount('guardian_sessions', 0);
        $this->assertDatabaseCount('guardian_push_devices', 0);
        $this->postJson(self::BASE.'refresh', [], $this->bearer($new['refresh_token']))->assertUnauthorized();
        $this->travelBack();
    }

    public function test_absolute_expiry_blocks_access_push_and_refresh_even_if_idle_expiry_is_future(): void
    {
        $pair = $this->loginInstallation(str_repeat('f', 64));
        $this->putJson(self::DEVICE, ['fcm_token' => 'test-token'], $this->bearer($pair['token']))->assertOk();
        DB::table('guardian_sessions')->update(['absolute_expires_at' => now()->subMinute()]);
        $this->getJson('/api/auth/me', $this->bearer($pair['token']))->assertUnauthorized();
        $this->mock(FcmCredentials::class)->shouldNotReceive('authorize');
        $this->artisan('push:test-guardian P2600001')->expectsOutputToContain('Elegibles: 0')->assertSuccessful();
        $this->postJson(self::BASE.'refresh', [], $this->bearer($pair['refresh_token']))->assertUnauthorized();
        $this->assertDatabaseCount('guardian_push_devices', 0);
    }

    public function test_same_token_refreshes_last_confirmation_without_creating_another_device(): void
    {
        $start = now()->startOfDay();
        $this->travelTo($start);
        $pair = $this->loginInstallation(str_repeat('a', 64));
        $this->putJson(self::DEVICE, ['fcm_token' => 'test-token'], $this->bearer($pair['token']))->assertOk();
        $before = DB::table('guardian_push_devices')->first();
        $this->travelTo($start->copy()->addMinutes(10));
        $this->putJson(self::DEVICE, ['fcm_token' => 'test-token'], $this->bearer($pair['token']))->assertOk();
        $this->assertDatabaseCount('guardian_push_devices', 1);
        $after = DB::table('guardian_push_devices')->first();
        $this->assertSame($before->created_at, $after->created_at);
        $this->assertSame($before->fcm_token, $after->fcm_token);
        $this->assertSame($start->copy()->addMinutes(10)->toDateTimeString(), $after->updated_at);
        $this->travelBack();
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
