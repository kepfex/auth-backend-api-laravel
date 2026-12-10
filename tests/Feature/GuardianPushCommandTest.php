<?php

namespace Tests\Feature;

use App\Models\Guardian;
use App\Models\Person;
use App\Models\User;
use App\Services\Push\FcmCredentials;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class GuardianPushCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        Http::preventStrayRequests();
    }

    private function family(int $n): array
    {
        $person = Person::create([
            'document_type' => 'DNI', 'document_number' => (string) (20000000 + $n),
            'first_names' => 'Prueba', 'paternal_surname' => 'Uno', 'maternal_surname' => 'Dos', 'is_active' => true,
        ]);
        $guardian = Guardian::create(['person_id' => $person->id, 'guardian_code' => 'P260000'.$n, 'is_active' => true]);

        return [$guardian, User::factory()->create(['person_id' => $person->id])];
    }

    private function device(array $family, string $token, bool $expired = false): string
    {
        [$guardian, $user] = $family;
        $sid = (string) Str::uuid();
        DB::table('guardian_sessions')->insert(['id' => $sid, 'guardian_id' => $guardian->id,
            'user_id' => $user->id, 'generation' => 1, 'expires_at' => $expired ? now()->subMinute() : now()->addHour()]);
        DB::table('guardian_push_devices')->insert(['session_id' => $sid, 'token_hash' => hash('sha256', $token),
            'fcm_token' => Crypt::encryptString($token), 'created_at' => now(), 'updated_at' => now()]);

        return $sid;
    }

    private function oauth(): void
    {
        $this->mock(FcmCredentials::class)->shouldReceive('authorize')->once()
            ->andReturn(['project' => 'aula-test', 'access' => 'test-access']);
    }

    public function test_sends_only_to_active_devices_of_requested_family(): void
    {
        $a = $this->family(1);
        $b = $this->family(2);
        $this->device($a, 'A1');
        $this->device($a, 'A2');
        $this->device($a, 'expired', true);
        $this->device($b, 'B1');
        $this->oauth();
        Http::fake(function (Request $r) {
            $this->assertSame('https://fcm.googleapis.com/v1/projects/aula-test/messages:send', $r->url());
            $this->assertTrue($r->hasHeader('Authorization', 'Bearer test-access'));

            return Http::response(['name' => 'projects/aula-test/messages/123']);
        });
        $this->artisan('push:test-guardian P2600001')->expectsOutputToContain('Aceptados por FCM: 2')->assertSuccessful();
        $this->assertEqualsCanonicalizing(['A1', 'A2'], Http::recorded()->map(fn ($pair) => $pair[0]['message']['token'])->all());
    }

    public function test_expired_or_inactive_devices_skip_oauth(): void
    {
        $a = $this->family(1);
        $this->device($a, 'inactive');
        $a[1]->update(['is_active' => false]);
        $this->mock(FcmCredentials::class)->shouldNotReceive('authorize');
        $this->artisan('push:test-guardian P2600001')->expectsOutputToContain('Elegibles: 0')->assertSuccessful();
        $this->artisan('push:test-guardian inexistente')->assertFailed();
    }

    public function test_logout_between_lookup_and_send_skips_device(): void
    {
        $sid = $this->device($this->family(1), 'logout');
        $this->mock(FcmCredentials::class)->shouldReceive('authorize')->andReturnUsing(function () use ($sid) {
            DB::table('guardian_sessions')->where('id', $sid)->delete();

            return ['project' => 'aula-test', 'access' => 'test'];
        });
        Http::fake();
        $this->artisan('push:test-guardian P2600001')->expectsOutputToContain('Omitidos: 1')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_only_unregistered_removes_matching_token_and_keeps_rotated_token(): void
    {
        $a = $this->family(1);
        $this->device($a, 'invalid');
        $rotated = $this->device($a, 'old');
        $this->device($a, 'temporary');
        $this->oauth();
        Http::fake(function (Request $request) use ($rotated) {
            $token = $request['message']['token'];
            if ($token === 'temporary') {
                return Http::response([], 503);
            }
            if ($token === 'old') {
                DB::table('guardian_push_devices')->where('session_id', $rotated)->update([
                    'token_hash' => hash('sha256', 'new'), 'fcm_token' => Crypt::encryptString('new')]);
            }

            return Http::response(['error' => ['details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError',
                'errorCode' => 'UNREGISTERED']]]], 404);
        });
        $this->artisan('push:test-guardian P2600001')->expectsOutputToContain('Fallidos: 3')->assertFailed();
        $this->assertDatabaseCount('guardian_push_devices', 2);
        foreach (['new', 'temporary'] as $token) {
            $this->assertDatabaseHas('guardian_push_devices', ['token_hash' => hash('sha256', $token)]);
        }
    }

    public function test_missing_credentials_fails_without_exposing_tokens(): void
    {
        $this->device($this->family(1), 'secret');
        config(['services.fcm.credentials' => null]);
        $this->artisan('push:test-guardian P2600001')->expectsOutputToContain('Revisa FCM_CREDENTIALS')->assertFailed();
    }
}
