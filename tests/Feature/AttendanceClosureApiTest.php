<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendanceSchedule;
use App\Models\Enrollment;
use App\Models\GradeSection;
use App\Models\Person;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AttendanceClosureApiTest extends TestCase
{
    use RefreshDatabase;

    private AttendanceSchedule $schedule;

    private GradeSection $room;

    private CarbonImmutable $date;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->date = CarbonImmutable::parse('2026-12-10', 'America/Lima');
        $this->travelTo($this->date->setTime(18, 0));
        config(['attendance.closure_margin_minutes' => 15]);
        $this->seed();
        Queue::fake();
        $this->room = GradeSection::firstOrFail();
        $this->schedule = AttendanceSchedule::create([
            'academic_year_id' => $this->room->academic_year_id,
            'educational_level_id' => $this->room->grade->educational_level_id,
            'name' => 'Regular', 'valid_from' => '2026-03-01', 'valid_until' => '2026-12-20',
            'schedule_type' => 'regular', 'is_active' => true,
        ]);
        $this->events(['07:30', '13:00']);
    }

    private function events(array $times, int $offset = 0): void
    {
        foreach ($times as $i => $time) {
            $this->schedule->events()->create([
                'day_of_week' => 4, 'sequence' => $offset + $i + 1, 'event_type' => $i % 2 ? 'exit' : 'entry',
                'expected_time' => $time.':00', 'window_after_minutes' => 30,
            ]);
        }
    }

    private function enroll(?GradeSection $room = null): Enrollment
    {
        $room ??= $this->room;
        $n = ++$this->sequence;
        $student = Person::create([
            'document_type' => 'DNI', 'document_number' => (string) (20000000 + $n),
            'first_names' => 'Ana', 'paternal_surname' => 'Uno', 'maternal_surname' => 'Dos',
        ])->student()->create(['student_code' => sprintf('A26%05d', $n)]);

        return $room->enrollments()->create([
            'academic_year_id' => $room->academic_year_id, 'student_id' => $student->id,
            'enrollment_date' => '2026-03-10', 'status' => 'matriculado',
        ]);
    }

    private const URL = '/api/attendance-closures';

    private const TARGET = ['date' => '2026-12-10', 'scope' => 'institution'];

    private function login(string $role): User
    {
        $user = User::factory()->create()->assignRole($role);
        $this->actingAs($user, 'api');

        return $user;
    }

    public function test_guest_inactive_and_unrelated_roles_cannot_use_closures(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->postJson(self::URL.'/preview', self::TARGET)->assertUnauthorized();
        $this->postJson(self::URL, self::TARGET + ['confirm' => true])->assertUnauthorized();
        foreach (['auxiliar', 'secretaria'] as $role) {
            $this->login($role);
            $this->getJson(self::URL)->assertForbidden();
            $this->postJson(self::URL.'/preview', self::TARGET)->assertForbidden();
            $this->postJson(self::URL, self::TARGET + ['confirm' => true])->assertForbidden();
        }
        $this->login('administrador')->update(['is_active' => false]);
        $this->getJson(self::URL)->assertForbidden();
        $this->assertDatabaseCount('attendance_closure_runs', 0);
    }

    public function test_direction_previews_without_writes_and_cannot_execute(): void
    {
        $this->enroll();
        $this->login('direccion');
        $this->postJson(self::URL.'/preview', self::TARGET)->assertOk()
            ->assertJsonPath('data.absent_count', 1)->assertJsonPath('data.would_close_count', 1)
            ->assertJsonMissingPath('data.id');
        $this->postJson(self::URL, self::TARGET + ['confirm' => true])->assertForbidden();
        $this->getJson(self::URL)->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('attendance_days', 0);
        $this->assertDatabaseCount('attendance_closure_runs', 0);
        $this->assertDatabaseCount('attendance_closure_items', 0);
    }

    public function test_explicit_target_confirmation_and_date_are_required(): void
    {
        $this->login('administrador');
        foreach ([
            [], self::TARGET, self::TARGET + ['confirm' => false],
            self::TARGET + ['confirm' => true, 'grade_section_id' => $this->room->id],
            self::TARGET + ['confirm' => true, 'executed_by_user_id' => 3],
            self::TARGET + ['confirm' => true, 'force' => true],
            ['date' => '2026-12-10', 'confirm' => true],
            ['scope' => 'classroom', 'date' => '2026-12-10', 'confirm' => true],
            ['scope' => 'classroom', 'date' => '2026-12-10', 'grade_section_id' => 999999, 'confirm' => true],
            ['scope' => 'institution', 'date' => '2026-12-11', 'confirm' => true],
            ['scope' => 'institution', 'date' => '2026-02-29', 'confirm' => true],
        ] as $payload) {
            $this->postJson(self::URL, $payload)->assertUnprocessable();
        }
        $this->assertDatabaseCount('attendance_closure_runs', 0);
    }

    public function test_manual_execution_has_authenticated_actor_and_repeat_is_audited(): void
    {
        $admin = $this->login('administrador');
        $enrollment = $this->enroll();
        $payload = ['scope' => 'classroom', 'grade_section_id' => $this->room->id,
            'date' => '2026-12-10', 'confirm' => true];
        $id = $this->postJson(self::URL, $payload)->assertCreated()->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.executed_by.id', $admin->id)->assertJsonMissingPath('data.executed_by.email')
            ->assertJsonPath('data.classroom.grade', $this->room->grade->name)
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.closed_count', 1)->json('data.id');
        $this->assertDatabaseHas('attendance_days', ['closed_by_user_id' => $admin->id, 'status' => 'absent']);
        $this->postJson(self::URL, $payload)->assertCreated()->assertJsonPath('data.closed_count', 0)
            ->assertJsonPath('data.skipped_count', 1);
        $this->assertDatabaseCount('attendance_days', 1);
        $this->login('direccion');
        $this->getJson(self::URL.'/'.$id)->assertOk()->assertJsonPath('data.id', $id);
        $this->getJson(self::URL.'/'.$id.'/items?outcome=absent')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.enrollment_id', $enrollment->id)->assertJsonMissingPath('data.0.student');
        $this->getJson(self::URL.'/'.$id.'/items?outcome=skipped')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::URL.'/999999')->assertNotFound();
        Queue::assertNothingPushed();
    }

    public function test_detail_and_errors_require_specific_permission(): void
    {
        $this->login('administrador');
        $this->enroll()->update(['status' => 'retirado']);
        $id = $this->postJson(self::URL, self::TARGET + ['confirm' => true])->assertCreated()
            ->assertJsonPath('data.review_count', 1)->json('data.id');
        $staff = $this->login('direccion');
        $this->getJson(self::URL.'/'.$id.'/items?requires_review=1')->assertJsonPath('data.0.reason', 'enrollment_review');
        $staff->roles()->first()->revokePermissionTo('cierres.ver_errores');
        $this->actingAs($staff->fresh(), 'api');
        $this->getJson(self::URL.'/'.$id.'/items')->assertForbidden();
        $this->getJson(self::URL.'/'.$id)->assertOk()->assertJsonMissingPath('data.error_code');
        $this->getJson(self::URL)->assertOk()->assertJsonMissingPath('data.0.error_code');
        $this->postJson(self::URL.'/preview', self::TARGET)->assertOk()->assertJsonPath('data.review_count', 1)
            ->assertJsonMissingPath('data.issues')->assertJsonMissingPath('data.failed_ids')
            ->assertJsonMissingPath('data.skipped_by_reason');
    }

    public function test_filters_pagination_and_date_ranges(): void
    {
        $this->login('administrador');
        $this->enroll();
        $this->postJson(self::URL, self::TARGET + ['confirm' => true])->assertCreated();
        $last = $this->postJson(self::URL, ['scope' => 'classroom', 'grade_section_id' => $this->room->id,
            'date' => '2026-12-09', 'confirm' => true])->assertCreated()->json('data.id');
        $this->getJson(self::URL.'?per_page=1')->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $last);
        $this->getJson(self::URL.'?date=2026-12-10&scope=institution')->assertJsonCount(1, 'data');
        $this->getJson(self::URL.'?source=manual&status=completed&from=2026-12-09&to=2026-12-09')
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $last);
        $this->getJson(self::URL.'?grade_section_id='.$this->room->id)->assertJsonCount(1, 'data');
        foreach (['?per_page=101', '?page=0', '?status=bad', '?from=2026-12-10&to=2026-12-09'] as $query) {
            $this->getJson(self::URL.$query)->assertUnprocessable();
        }
    }

    public function test_busy_scheduler_prevents_manual_execution(): void
    {
        $this->login('administrador');
        $lock = Cache::lock('attendance:scheduled:lock', 1800);
        $this->assertTrue($lock->get());
        try {
            $this->postJson(self::URL, self::TARGET + ['confirm' => true])->assertStatus(409);
        } finally {
            $lock->release();
        }
        $this->assertDatabaseCount('attendance_closure_runs', 0);
    }

    public function test_upgrade_and_repeated_seeding_preserve_custom_roles(): void
    {
        $role = Role::findByName('direccion', 'api');
        $role->revokePermissionTo('personal.ver');
        foreach (Permission::where('name', 'like', 'cierres.%')->get() as $permission) {
            $permission->delete();
        }
        $this->seed(RolePermissionSeeder::class);
        $role->refresh();
        $this->assertFalse($role->hasPermissionTo('personal.ver'));
        foreach (['cierres.ver', 'cierres.simular', 'cierres.ver_errores'] as $permission) {
            $this->assertTrue($role->hasPermissionTo($permission));
        }
        $this->assertFalse($role->hasPermissionTo('cierres.ejecutar'));
        $this->assertFalse($role->hasPermissionTo('cierres.reprocesar'));
        $role->revokePermissionTo('cierres.simular');
        $this->seed(RolePermissionSeeder::class);
        $this->assertFalse($role->fresh()->hasPermissionTo('cierres.simular'));
        $this->login('direccion');
        $this->postJson(self::URL.'/preview', self::TARGET)->assertForbidden();
        $this->getJson(self::URL)->assertOk();
    }

    public function test_matrix_rejects_unavailable_actions_and_missing_prerequisites(): void
    {
        $this->login('administrador');
        $row = collect($this->getJson('/api/role-matrix')->json('data'))->firstWhere('name', 'direccion');
        foreach (['cierres.simular', 'cierres.ver_errores'] as $permission) {
            $this->assertSame('cierres.ver', $row['requires'][$permission]);
        }
        foreach ([['cierres.simular'], ['cierres.ver_errores'], ['cierres.ver', 'cierres.ejecutar'],
            ['cierres.ver', 'cierres.reprocesar']] as $permissions) {
            $this->putJson('/api/role-matrix/direccion', ['previous' => $row['permissions'], 'permissions' => $permissions])
                ->assertUnprocessable();
        }
    }

    public function test_active_run_blocks_the_date_after_cache_lease_expires(): void
    {
        $this->login('administrador');
        DB::table('attendance_closure_runs')->insert([
            'attendance_date' => '2026-12-10', 'source' => 'automatic',
            'status' => 'running', 'started_at' => now()->subMinutes(35),
        ]);
        $this->postJson(self::URL, self::TARGET + ['confirm' => true])->assertStatus(409);
        $this->assertDatabaseCount('attendance_closure_runs', 1);
    }

    public function test_web_token_honors_direction_permissions(): void
    {
        config(['jwt.secret' => str_repeat('a', 80)]);
        $user = User::factory()->create()->assignRole('direccion');
        $response = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        $this->assertContains('cierres.ver', $response->json('permissions'));
        $this->assertNotContains('cierres.ejecutar', $response->json('permissions'));
        $this->withToken($response->json('token'))->getJson(self::URL)->assertOk();
        $this->postJson(self::URL, self::TARGET + ['confirm' => true])->assertForbidden();
    }

    public function test_summary_counts_enrollments_once_even_after_a_repeat(): void
    {
        $this->enroll();
        $this->enroll()->update(['status' => 'retirado']);
        $this->enroll()->update(['enrollment_date' => '2026-12-11']);
        $url = self::URL.'/summary?date=2026-12-10';
        $this->getJson($url)->assertUnauthorized();
        $this->login('auxiliar');
        $this->getJson($url)->assertForbidden();
        $this->login('administrador');
        $this->getJson(self::URL.'/summary?date=2026-12-09')->assertJsonPath('data.counts.pending', 0);
        $this->getJson($url)->assertOk()->assertJsonPath('data.counts.pending', 1)
            ->assertJsonPath('data.counts.absent', 0)->assertJsonPath('data.rooms.0.id', $this->room->id);
        $this->assertDatabaseCount('attendance_days', 0);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson(self::URL, self::TARGET + ['confirm' => true])->assertCreated();
        }
        $staff = $this->login('direccion');
        $this->getJson($url)->assertOk()->assertJsonPath('data.counts.pending', 0)
            ->assertJsonPath('data.counts.absent', 1)->assertJsonPath('data.rooms.0.counts.absent', 1);
        $staff->roles()->first()->revokePermissionTo('aulas.ver');
        $this->actingAs($staff->fresh(), 'api')->getJson($url)->assertOk()
            ->assertJsonPath('data.rooms', [])->assertJsonPath('data.counts.absent', 1);
        $this->getJson(self::URL.'/summary?date=2026-12-11')->assertUnprocessable();
    }

    private function correctionFixture(): array
    {
        $this->enroll();
        $admin = $this->login('administrador');
        $run = $this->postJson(self::URL, self::TARGET + ['confirm' => true])->assertCreated()->json('data.id');
        $item = $this->getJson(self::URL."/$run/items")->json('data.0.id');
        $url = self::URL."/$run/items/$item/corrections";
        $payload = ['event_id' => $this->schedule->events()->min('id'), 'time' => '07:40', 'reason' => 'Registro verificado en portería', 'version' => 0, 'confirm' => true];

        return [$url, $payload, $admin];
    }

    public function test_correction_recalculates_without_reopening_or_changing_history(): void
    {
        [$url,$payload,$actor] = $this->correctionFixture();
        $closed = DB::table('attendance_days')->value('closed_at');
        $this->getJson($url)->assertOk()->assertJsonPath('data.version', 0)->assertJsonCount(2, 'data.events');
        $version = $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.status', 'partial')->assertJsonPath('data.history.0.actor', $actor->name)->json('data.version');
        $this->postJson($url, $payload)->assertConflict();
        $payload['version'] = $version;
        $this->postJson($url, $payload)->assertUnprocessable();
        $payload['time'] = '07:35';
        $version = $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.history.0.old_time', '07:40:00')->json('data.version');
        $payload['version'] = $version;
        $payload['event_id'] = $this->schedule->events()->max('id');
        $payload['time'] = '13:00';
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.status', 'present')->assertJsonCount(3, 'data.history');
        $this->assertDatabaseHas('attendance_days', ['closed_at' => $closed, 'status' => 'present']);
        $this->assertDatabaseHas('attendance_marks', ['recorded_by_user_id' => $actor->id, 'source' => 'manual', 'difference_minutes' => 5]);
        $this->assertDatabaseCount('attendance_marks', 2);
        $this->assertDatabaseHas('attendance_closure_items', ['outcome' => 'absent']);
        $this->getJson(self::URL.'/summary?date=2026-12-10')->assertJsonPath('data.counts.present', 1)->assertJsonPath('data.counts.absent', 0);
        $this->postJson(self::URL, self::TARGET + ['confirm' => true])->assertJsonPath('data.closed_count', 0);
        Queue::assertNothingPushed();
    }

    public function test_correction_checks_payload_scope_and_permissions(): void
    {
        [$url,$payload] = $this->correctionFixture();
        foreach ([['confirm' => false], ['reason' => '   '], ['event_id' => 99999], ['time' => '23:00'], ['status' => 'present'], ['actor_id' => 1]] as $bad) {
            $this->postJson($url, $bad + $payload)->assertUnprocessable();
        }
        $this->postJson(self::URL, self::TARGET + ['confirm' => true])->assertCreated();
        $this->postJson(str_replace('/1/items/', '/2/items/', $url), $payload)->assertNotFound();
        foreach (['direccion', 'auxiliar', 'secretaria'] as $role) {
            $this->login($role);
            $this->getJson($url)->assertForbidden();
            $this->postJson($url, $payload)->assertForbidden();
        }
        $this->assertDatabaseCount('attendance_corrections', 0);
        $this->assertDatabaseCount('attendance_marks', 0);
    }

    public function test_correction_respects_justifications_and_closed_state(): void
    {
        [$url,$payload,$admin] = $this->correctionFixture();
        $day = AttendanceDay::firstOrFail();
        $j = $day->justifications()->create(['submitted_by_user_id' => $admin->id, 'reason' => 'Consulta pendiente', 'status' => 'pending']);
        $this->postJson($url, $payload)->assertConflict();
        $j->update(['status' => 'approved']);
        $this->postJson($url, $payload)->assertConflict();
        $day->forceFill(['closed_at' => null])->save();
        $this->postJson($url, $payload)->assertNotFound();
        $this->assertDatabaseCount('attendance_marks', 0);
    }

    public function test_correction_rolls_back_if_audit_fails(): void
    {
        [$url, $payload] = $this->correctionFixture();
        DB::listen(function ($query) {
            if (str_starts_with(strtolower($query->sql), 'insert') && str_contains($query->sql, 'attendance_corrections')) {
                throw new \RuntimeException('Fallo de auditoría simulado');
            }
        });
        $this->postJson($url, $payload)->assertStatus(500);
        $this->assertDatabaseCount('attendance_corrections', 0);
        $this->assertDatabaseCount('attendance_marks', 0);
        $this->assertDatabaseHas('attendance_days', ['status' => 'absent']);
    }

    public function test_correction_keeps_a_snapshot_of_the_qr_mark(): void
    {
        [$url,$payload] = $this->correctionFixture();
        $version = $this->postJson($url, $payload)->assertOk()->json('data.version');
        DB::table('attendance_marks')->update(['source' => 'qr', 'recorded_by_user_id' => null]);
        $this->postJson($url, ['version' => $version, 'time' => '07:32'] + $payload)->assertOk();
        $old = DB::table('attendance_corrections')->latest('id')->value('previous_mark');
        $this->assertSame('qr', json_decode($old, true)['source']);
        $this->assertDatabaseHas('attendance_marks', ['source' => 'manual']);
        Queue::assertNothingPushed();
    }
}
