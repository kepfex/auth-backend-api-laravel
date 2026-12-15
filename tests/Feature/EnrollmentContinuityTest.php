<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\GradeSection;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EnrollmentContinuityTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/enrollment-continuity/';

    private const URL = self::BASE.'preview';

    private GradeSection $source;

    private GradeSection $target;

    private int $number = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->source = $this->historical('SEC-01');
        $this->target = $this->room('SEC-02');
    }

    private function login(string $role = 'secretaria'): void
    {
        $this->actingAs(User::factory()->create()->assignRole($role), 'api');
    }

    private function room(string $grade, string $section = 'B'): GradeSection
    {
        return GradeSection::whereHas('grade', fn ($q) => $q->where('code', $grade))
            ->whereHas('section', fn ($q) => $q->where('name', $section))
            ->whereHas('academicYear', fn ($q) => $q->where('name', '2026'))->firstOrFail();
    }

    private function historical(string $grade): GradeSection
    {
        $room = $this->room($grade)->replicate();
        $room->unsetRelations();
        $room->academic_year_id = AcademicYear::where('name', '2025')->firstOrFail()->id;
        $room->is_active = false;
        $room->save();

        return $room;
    }

    private function entry(?GradeSection $room = null, string $status = 'culminado', string $state = 'activo'): Enrollment
    {
        $room ??= $this->source;
        $n = ++$this->number;
        $student = Person::create(['document_type' => 'DNI', 'document_number' => (string) (25000000 + $n),
            'first_names' => 'Ana', 'paternal_surname' => 'Díaz', 'maternal_surname' => 'Paz',
        ])->student()->create(['student_code' => sprintf('A25%05d', $n), 'status' => $state]);

        return $room->enrollments()->create(['academic_year_id' => $room->academic_year_id,
            'student_id' => $student->id, 'enrollment_date' => $room->academicYear->name.'-03-10', 'status' => $status]);
    }

    private function payload(array $items = []): array
    {
        return ['source_grade_section_id' => $this->source->id, 'academic_year_id' => $this->target->academic_year_id, 'items' => $items];
    }

    public function test_endpoints_require_authentication_and_all_three_permissions(): void
    {
        $this->getJson(self::BASE.'years')->assertUnauthorized();
        foreach (['auxiliar', 'direccion'] as $role) {
            $this->login($role);
            $this->getJson(self::BASE.'years')->assertForbidden();
            $this->getJson(self::BASE.'classrooms')->assertForbidden();
            $this->postJson(self::URL, $this->payload())->assertForbidden();
        }
        $role = Role::findByName('secretaria', 'api');
        foreach (['matriculas.ver', 'matriculas.gestionar', 'matriculas.continuidad'] as $permission) {
            $role->revokePermissionTo($permission);
            $this->login();
            $this->postJson(self::URL, $this->payload())->assertForbidden();
            $role->givePermissionTo($permission);
        }
        $this->login('administrador');
        $this->getJson(self::BASE.'years')->assertOk()->assertJsonPath('data.0.name', '2026');
    }

    public function test_classroom_filters_keep_historical_rooms_and_only_active_destinations(): void
    {
        $this->login();
        $this->entry();
        $url = self::BASE.'classrooms?';
        $query = ['academic_year_id' => $this->source->academic_year_id, 'grade_id' => $this->source->grade_id,
            'educational_level_id' => $this->source->grade->educational_level_id, 'shift' => 'mañana', 'section_id' => $this->source->section_id];
        $this->getJson($url.http_build_query($query + ['mode' => 'source']))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->source->id)->assertJsonPath('data.0.enrollments_count', 1);
        $this->getJson($url.http_build_query($query + ['mode' => 'target']))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($url.'mode=invalid')->assertUnprocessable();
    }

    public function test_preview_redistributes_twenty_five_without_writes_or_capacity_limits(): void
    {
        $this->login();
        $a = $this->room('SEC-02', 'A');
        $repeat = $this->room('SEC-01');
        $this->target->update(['capacity' => 30]);
        for ($i = 0; $i < 12; $i++) {
            $this->entry($this->target, 'matriculado');
        }
        $this->entry($this->target, 'retirado');
        $items = [];
        for ($i = 1; $i <= 25; $i++) {
            $e = $this->entry();
            if ($i <= 20) {
                continue;
            }
            $items[] = ['source_enrollment_id' => $e->id] + match ($i) {
                21,22 => ['decision' => 'promote', 'grade_section_id' => $a->id],
                23 => ['decision' => 'repeat'],
                default => ['decision' => 'not_continuing']
            };
        }
        $result = $this->postJson(self::URL, $this->payload($items))->assertOk()->assertJsonCount(25, 'data.items')
            ->assertJsonPath('data.summary.promote', 22)->assertJsonPath('data.summary.repeat', 1)
            ->assertJsonPath('data.summary.not_continuing', 2)->assertJsonPath('data.summary.projected_new', 23)
            ->assertJsonPath('data.suggested_grade_section_id', $this->target->id)
            ->assertJsonMissingPath('data.items.0.document_number');
        $rooms = collect($result->json('data.classrooms'))->keyBy('id');
        $this->assertSame(32, $rooms[$this->target->id]['projected']);
        $this->assertTrue($rooms[$this->target->id]['projected_over_capacity']);
        $this->assertSame(2, $rooms[$a->id]['added']);
        $this->assertSame(1, $rooms[$repeat->id]['added']);
        $this->assertDatabaseCount('enrollments', 38);
        $this->assertDatabaseCount('enrollment_batches', 0);
        $this->assertDatabaseCount('enrollment_batch_items', 0);
    }

    public function test_existing_and_inactive_students_are_blocked_and_other_cases_require_review(): void
    {
        $this->login();
        $prior = $this->entry();
        $this->target->enrollments()->create(['student_id' => $prior->student_id, 'academic_year_id' => $this->target->academic_year_id, 'enrollment_date' => '2026-03-10', 'status' => 'retirado']);
        $inactive = $this->entry(state: 'inactivo');
        $this->entry(status: 'trasladado');
        $this->entry(status: 'retirado');
        $unfinished = $this->entry(status: 'matriculado');
        $this->postJson(self::URL, $this->payload())->assertOk()->assertJsonPath('data.summary.blocked', 2)
            ->assertJsonPath('data.summary.exclude', 4)->assertJsonPath('data.summary.pending', 1)
            ->assertJsonPath('data.summary.projected_new', 0);
        foreach ([$prior, $inactive] as $entry) {
            $this->postJson(self::URL, $this->payload([['source_enrollment_id' => $entry->id, 'decision' => 'promote']]))
                ->assertUnprocessable()->assertJsonValidationErrors('items.0.decision');
        }
        $this->postJson(self::URL, $this->payload([['source_enrollment_id' => $unfinished->id, 'decision' => 'repeat']]))
            ->assertOk()->assertJsonPath('data.summary.repeat', 1);
    }

    public function test_level_transition_and_possible_graduation(): void
    {
        $this->login();
        $this->source = $this->historical('PRI-06');
        $this->entry();
        $this->postJson(self::URL, $this->payload())->assertOk()->assertJsonPath('data.next_grade.code', 'SEC-01')
            ->assertJsonPath('data.suggested_grade_section_id', $this->room('SEC-01')->id);
        $this->source = $this->historical('SEC-05');
        $this->entry();
        $this->postJson(self::URL, $this->payload())->assertOk()->assertJsonPath('data.next_grade', null)
            ->assertJsonPath('data.items.0.flags.0', 'possible_graduate')->assertJsonPath('data.summary.pending', 1);
    }

    public function test_invalid_year_foreign_students_and_incompatible_destinations_are_rejected(): void
    {
        $this->login();
        $e = $this->entry();
        $item = ['source_enrollment_id' => $e->id, 'decision' => 'promote'];
        $this->postJson(self::URL, ['academic_year_id' => $this->source->academic_year_id] + $this->payload())->assertUnprocessable();
        $this->postJson(self::URL, $this->payload([$item, $item]))->assertUnprocessable();
        $this->postJson(self::URL, $this->payload([['source_enrollment_id' => $this->entry($this->target)->id] + $item]))->assertUnprocessable();
        $this->target->update(['is_active' => false]);
        foreach ([$this->source, $this->target, $this->room('SEC-03')] as $bad) {
            $this->postJson(self::URL, $this->payload([$item + ['grade_section_id' => $bad->id]]))->assertUnprocessable();
        }
        $this->postJson(self::URL, $this->payload())->assertOk()->assertJsonPath('data.summary.pending', 1);
        $this->postJson(self::URL, ['grade_section_id' => $this->room('SEC-02', 'A')->id] + $this->payload())
            ->assertOk()->assertJsonPath('data.summary.promote', 1);
    }

    public function test_preview_query_count_does_not_grow_per_student(): void
    {
        $this->login();
        $this->entry();
        $this->postJson(self::URL, $this->payload())->assertOk();
        $measure = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->postJson(self::URL, $this->payload())->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $one = $measure();
        for ($i = 0; $i < 49; $i++) {
            $this->entry();
        }
        $this->assertSame($one, $measure());
    }

    public function test_manual_shift_and_section_override_with_pending_and_excluded_students(): void
    {
        $this->login();
        $other = $this->room('SEC-02', 'A');
        $other->update(['shift' => 'tarde']);
        $items = [];
        foreach (['promote', 'pending', 'exclude'] as $decision) {
            $items[] = ['source_enrollment_id' => $this->entry()->id, 'decision' => $decision];
        }
        $items[0]['grade_section_id'] = $other->id;
        $this->entry();
        $response = $this->postJson(self::URL, $this->payload($items))->assertOk()
            ->assertJsonPath('data.summary.projected_new', 2)
            ->assertJsonPath('data.summary.pending', 1)
            ->assertJsonPath('data.summary.exclude', 1);
        $rooms = collect($response->json('data.classrooms'))->keyBy('id');
        $this->assertSame(1, $rooms[$this->target->id]['added']);
        $this->assertSame(1, $rooms[$other->id]['added']);
        $this->assertSame('tarde', $rooms[$other->id]['shift']);
        $items[1]['grade_section_id'] = $other->id;
        $this->postJson(self::URL, $this->payload($items))->assertUnprocessable()
            ->assertJsonValidationErrors('items.1.grade_section_id');
    }

    private const DRAFTS = self::BASE.'drafts';

    private function plan(array $decisions = ['promote']): array
    {
        $items = [];
        foreach ($decisions as $decision) {
            $items[] = ['source_enrollment_id' => $this->entry()->id, 'decision' => $decision];
        }

        return $this->payload($items) + ['enrollment_date' => '2026-03-11'];
    }

    private function draft(array $data): array
    {
        return $this->postJson(self::DRAFTS, $data)->assertCreated()->assertJsonPath('data.status', 'draft')->json('data');
    }

    public function test_draft_redistributes_and_confirms_only_selected_students_once(): void
    {
        $this->login();
        $this->target->update(['capacity' => 1]);
        $plan = $this->plan([...array_fill(0, 22, 'promote'), 'repeat', 'not_continuing', 'not_continuing']);
        $draft = $this->draft($plan);
        $url = self::DRAFTS.'/'.$draft['id'];
        $this->getJson(self::DRAFTS)->assertJsonCount(1, 'data');
        $this->getJson($url)->assertJsonCount(25, 'data.items');
        $this->assertDatabaseCount('enrollments', 25);
        $a = $this->room('SEC-02', 'A');
        $plan['items'][0]['grade_section_id'] = $plan['items'][1]['grade_section_id'] = $a->id;
        $plan['version'] = $draft['version'];
        $version = $this->putJson($url, $plan)->assertOk()->json('data.version');
        $this->assertNotSame($draft['version'], $version);
        $this->putJson($url, $plan)->assertStatus(409);
        $this->postJson($url.'/confirm', ['confirm' => true, 'version' => $draft['version']])->assertStatus(409);
        $this->postJson($url.'/confirm', ['version' => $version])->assertUnprocessable();
        $body = ['confirm' => true, 'version' => $version];
        $this->postJson($url.'/confirm', $body + ['items' => []])->assertUnprocessable();
        $result = $this->postJson($url.'/confirm', $body)->assertOk()->assertJsonPath('data.summary.created', 23)
            ->assertJsonPath('data.summary.not_continuing', 2)->assertJsonPath('data.status', 'completed')->json('data');
        $this->postJson($url.'/confirm', $body)->assertOk()->assertJsonPath('data', $result);
        $this->getJson($url)->assertJsonPath('data.summary.created', 23);
        $this->getJson(self::DRAFTS)->assertJsonCount(0, 'data');
        $this->deleteJson($url, ['version' => $version])->assertStatus(409);
        $this->assertDatabaseCount('enrollments', 48);
        $this->assertSame(20, $this->target->enrollments()->count());
        $this->assertSame(2, $a->enrollments()->count());
        $this->assertSame(1, $this->room('SEC-01')->enrollments()->count());
        $this->assertSame(25, $this->source->enrollments()->where('status', 'culminado')->count());
    }

    public function test_draft_is_private_and_discarding_it_does_not_change_enrollments(): void
    {
        $this->login();
        $owner = auth('api')->user();
        $plan = $this->plan();
        $draft = $this->draft($plan);
        $url = self::DRAFTS.'/'.$draft['id'];
        $v = ['version' => $draft['version']];
        $this->login();
        $this->getJson(self::DRAFTS)->assertJsonCount(0, 'data');
        $this->getJson($url)->assertNotFound();
        $this->putJson($url, $plan + $v)->assertNotFound();
        $this->deleteJson($url, $v)->assertNotFound();
        $this->postJson($url.'/confirm', $v + ['confirm' => true])->assertNotFound();
        $this->login('auxiliar');
        $this->postJson(self::DRAFTS, $plan)->assertForbidden();
        $this->actingAs($owner, 'api')->deleteJson($url, $v)->assertNoContent();
        $this->assertDatabaseCount('enrollment_batch_items', 0);
        $this->assertDatabaseCount('enrollment_batches', 0);
        $this->assertDatabaseCount('enrollments', 1);
    }

    public function test_draft_never_adds_unreviewed_students(): void
    {
        $this->login();
        $plan = $this->plan(['promote', 'pending', 'exclude']);
        $partial = $plan;
        array_pop($partial['items']);
        $this->postJson(self::DRAFTS, $partial)->assertUnprocessable();
        $draft = $this->draft($plan);
        $this->entry();
        $this->postJson(self::DRAFTS.'/'.$draft['id'].'/confirm', ['confirm' => true, 'version' => $draft['version']])->assertStatus(409);
        $this->assertDatabaseCount('enrollments', 4);
    }

    public function test_draft_rechecks_conflicts_before_confirmation(): void
    {
        $this->login();
        $draft = $this->draft($this->plan(['promote', 'promote']));
        $url = self::DRAFTS.'/'.$draft['id'];
        $this->target->enrollments()->create(['academic_year_id' => $this->target->academic_year_id,
            'student_id' => $draft['items'][1]['student_id'], 'enrollment_date' => '2026-03-10', 'status' => 'matriculado']);
        $this->postJson($url.'/confirm', ['confirm' => true, 'version' => $draft['version']])->assertUnprocessable();
        $this->getJson($url)->assertJsonPath('data.status', 'draft');
        $this->assertDatabaseCount('enrollments', 3);
    }

    public function test_draft_skips_pending_and_excluded_and_rejects_empty_confirmation(): void
    {
        $this->login();
        $plan = $this->plan(['pending', 'exclude']);
        $draft = $this->draft($plan);
        $url = self::DRAFTS.'/'.$draft['id'];
        $this->postJson($url.'/confirm', ['confirm' => true, 'version' => $draft['version']])->assertUnprocessable();
        $plan['items'][] = ['source_enrollment_id' => $this->entry()->id, 'decision' => 'promote'];
        $draft = $this->draft($plan);
        $this->postJson(self::DRAFTS.'/'.$draft['id'].'/confirm', ['confirm' => true, 'version' => $draft['version']])
            ->assertOk()->assertJsonPath('data.summary.created', 1);
        $this->assertDatabaseCount('enrollments', 4);
    }

    public function test_draft_rolls_back_first_enrollment_if_second_fails(): void
    {
        $this->login();
        $draft = $this->draft($this->plan(['promote', 'promote']));
        $counter = 0;
        $dispatcher = Enrollment::getEventDispatcher();
        Enrollment::setEventDispatcher(clone $dispatcher);
        try {
            Enrollment::creating(function () use (&$counter) {
                if (++$counter === 2) {
                    throw ValidationException::withMessages(['items' => 'Fallo simulado']);
                }
            });
            $this->postJson(self::DRAFTS.'/'.$draft['id'].'/confirm', ['confirm' => true, 'version' => $draft['version']])
                ->assertUnprocessable()->assertJsonValidationErrors('items');
        } finally {
            Enrollment::setEventDispatcher($dispatcher);
        }
        $this->assertSame(2, $counter);
        $this->assertDatabaseCount('enrollments',2);
        $this->assertDatabaseHas('enrollment_batches',['id' => $draft['id'], 'status' => 'draft']);
        $this->assertDatabaseMissing('enrollment_batch_items',['status' => 'enrolled']);
    }

    public function test_draft_requires_a_new_review_after_withdrawal_even_after_reopening(): void
    {
        $this->login();
        $draft = $this->draft($this->plan());
        $url = self::DRAFTS.'/'.$draft['id'];
        $this->source->enrollments()->update(['status' => 'retirado']);
        $version = $this->getJson($url)->assertOk()->json('data.version');
        $this->postJson($url.'/confirm', ['confirm' => true, 'version' => $version])->assertStatus(409);
        $this->assertDatabaseCount('enrollments', 1);
    }
}
