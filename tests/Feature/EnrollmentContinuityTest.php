<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\GradeSection;
use App\Models\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
        $this->assertSame($one,$measure());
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
}
