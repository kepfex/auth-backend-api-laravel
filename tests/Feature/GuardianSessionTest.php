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
}
