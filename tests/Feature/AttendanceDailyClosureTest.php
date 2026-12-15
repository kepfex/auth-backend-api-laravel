<?php

namespace Tests\Feature;

use App\Models\AttendanceCalendarException;
use App\Models\AttendanceClosureItem;
use App\Models\AttendanceClosureRun;
use App\Models\AttendanceDay;
use App\Models\AttendanceSchedule;
use App\Models\Enrollment;
use App\Models\GradeSection;
use App\Models\Person;
use App\Models\User;
use App\Services\Attendance\AttendanceDailyClosureService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AttendanceDailyClosureTest extends TestCase
{
    use RefreshDatabase;

    private AttendanceDailyClosureService $service;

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
        $this->service = app(AttendanceDailyClosureService::class);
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

    private function marked(int $count): AttendanceDay
    {
        $day = $this->enroll()->attendanceDays()->create([
            'date' => $this->date, 'attendance_schedule_id' => $this->schedule->id,
            'status' => 'pending', 'observation' => 'Conservar',
        ]);
        foreach ($this->schedule->events()->get()->take($count) as $i => $event) {
            $day->marks()->create([
                'attendance_schedule_event_id' => $event->id, 'event_type' => $event->event_type,
                'recorded_at' => $this->date->setTimeFromTimeString($event->expected_time)->addMinutes($i ? 0 : 10),
                'status' => $i ? 'on_time' : 'late', 'source' => $i ? 'manual' : 'qr',
            ]);
        }

        return $day;
    }

    public function test_closes_mixed_roster_without_fabricating_marks_or_sending_push(): void
    {
        $absent = $this->enroll();
        $empty = $this->marked(0);
        $partial = $this->marked(1);
        $full = $this->marked(2);
        $before = $full->marks()->get()->toArray();
        $result = $this->service->close($this->date);
        $this->assertSame(4, $result->evaluated);
        $this->assertSame(4, $result->closed());
        $this->assertSame([2, 1, 1], [$result->absent, $result->partial, $result->present]);
        $this->assertSame([], $result->failedIds);
        $this->assertDatabaseHas('attendance_days', ['enrollment_id' => $absent->id, 'status' => 'absent',
            'closure_source' => 'automatic', 'closed_by_user_id' => null]);
        $this->assertSame('absent', $empty->fresh()->status->value);
        $this->assertSame('partial', $partial->fresh()->status->value);
        $this->assertSame('present', $full->fresh()->status->value);
        $this->assertSame('Conservar', $full->fresh()->observation);
        $this->assertSame($before, $full->marks()->get()->toArray());
        $this->assertDatabaseCount('attendance_marks', 3);
        $this->assertSame(4, AttendanceDay::whereNotNull('closed_at')->count());
        Queue::assertNothingPushed();
    }

    public function test_manual_repeat_preserves_original_closure_and_actor(): void
    {
        $enrollment = $this->enroll();
        $actor = User::factory()->create();
        $this->service->close($this->date, $this->room->id, $actor);
        $day = $enrollment->attendanceDays()->sole();
        $this->assertSame('manual', $day->closure_source);
        $this->assertTrue($day->closedBy->is($actor));
        $this->travel(30)->minutes();
        $second = $this->service->close($this->date);
        $this->assertSame(0, $second->closed());
        $this->assertSame(['already_closed' => 1], $second->skippedByReason);
        $this->assertSame($day->getRawOriginal(), $day->fresh()->getRawOriginal());
        $this->assertDatabaseCount('attendance_days', 1);
    }

    public function test_double_shift_waits_for_final_window_and_margin(): void
    {
        $this->events(['14:00', '16:30'], 2);
        $this->marked(2);
        $this->marked(4);
        $this->enroll();
        $this->travelTo($this->date->setTime(17, 14, 59));
        $this->assertSame(['waiting' => 3], $this->service->close($this->date)->skippedByReason);
        $this->assertDatabaseCount('attendance_days', 2);
        $this->assertSame(0, AttendanceDay::whereNotNull('closed_at')->count());
        $this->travelTo($this->date->setTime(17, 15));
        $result = $this->service->close($this->date);
        $this->assertSame([1, 1, 1], [$result->absent, $result->partial, $result->present]);
    }

    public function test_holiday_missing_schedule_and_future_date_do_not_create_absences(): void
    {
        $enrollment = $this->enroll();
        $exception = AttendanceCalendarException::create([
            'academic_year_id' => $this->room->academic_year_id, 'date' => $this->date,
            'type' => 'non_working', 'name' => 'Suspensión', 'is_active' => true,
        ]);
        $this->assertSame(['non_working_day' => 1], $this->service->close($this->date)->skippedByReason);
        $exception->update(['is_active' => false]);
        $this->assertSame(['future_date' => 1], $this->service->close($this->date->addDay())->skippedByReason);
        $this->assertSame(['no_events' => 1], $this->service->close($this->date->subDay())->skippedByReason);
        $this->schedule->update(['is_active' => false]);
        $this->assertSame([$enrollment->id => 'no_schedule'], $this->service->close($this->date)->issues);
        $this->assertDatabaseCount('attendance_days', 0);
    }

    public function test_room_and_enrollment_scope(): void
    {
        $other = GradeSection::where('academic_year_id', $this->room->academic_year_id)
            ->where('id', '!=', $this->room->id)->firstOrFail();
        $outside = $this->enroll($other);
        $this->enroll()->update(['enrollment_date' => '2026-12-11']);
        $withdrawn = $this->enroll();
        $withdrawn->update(['status' => 'retirado']);
        $this->enroll();
        $result = $this->service->close($this->date, $this->room->id);
        $this->assertSame(3, $result->evaluated);
        $this->assertSame(1, $result->absent);
        $this->assertSame(2, $result->skipped);
        $this->assertSame([$withdrawn->id => 'enrollment_review'], $result->issues);
        $this->assertDatabaseMissing('attendance_days', ['enrollment_id' => $outside->id]);
    }

    public function test_unmatched_mark_requires_review_instead_of_absence(): void
    {
        $day = $this->marked(1);
        $day->marks()->update(['attendance_schedule_event_id' => null, 'status' => 'unmatched']);
        $this->enroll();
        $result = $this->service->close($this->date);
        $this->assertSame([$day->enrollment_id => 'marks_review'], $result->issues);
        $this->assertFalse($day->fresh()->isClosed());
        $this->assertSame(1, $result->absent);
        $this->assertDatabaseCount('attendance_marks', 1);
    }

    public function test_failure_rolls_back_one_enrollment_then_retry_only_closes_that_enrollment(): void
    {
        $first = $this->enroll();
        $this->enroll();
        $simulate = true;
        AttendanceDay::saving(function (AttendanceDay $day) use ($first, &$simulate) {
            if ($simulate && $day->enrollment_id === $first->id && $day->isClosed()) {
                throw new \RuntimeException('Fallo simulado al guardar el cierre.');
            }
        });
        $result = $this->service->close($this->date);
        $this->assertSame([$first->id], $result->failedIds);
        $this->assertSame(1, $result->closed());
        $this->assertDatabaseMissing('attendance_days', ['enrollment_id' => $first->id]);
        $simulate = false;
        $retry = $this->service->close($this->date);
        $this->assertSame(1, $retry->closed());
        $this->assertSame(['already_closed' => 1], $retry->skippedByReason);
        $this->assertDatabaseCount('attendance_days', 2);
    }

    public function test_exception_replaces_regular_schedule_and_can_close_early(): void
    {
        $this->enroll();
        $special = $this->schedule->replicate();
        $special->name = 'Horario especial';
        $special->schedule_type = 'override';
        $special->save();
        $this->schedule = $special;
        $this->events(['08:00', '11:00']);
        AttendanceCalendarException::create([
            'academic_year_id' => $this->room->academic_year_id, 'date' => $this->date,
            'type' => 'schedule_override', 'name' => 'Salida temprana', 'is_active' => true,
            'attendance_schedule_id' => $special->id,
        ]);
        $this->travelTo($this->date->setTime(11, 45));
        $this->assertSame(1, $this->service->close($this->date)->absent);
        $this->assertSame($special->id, AttendanceDay::sole()->attendance_schedule_id);
    }

    public function test_batch_boundary_does_not_skip_enrollments_or_duplicate_days(): void
    {
        for ($n = 0; $n < 101; $n++) {
            $this->enroll();
        }
        $this->assertSame(101, $this->service->close($this->date)->absent);
        $this->assertSame(['already_closed' => 101], $this->service->close($this->date)->skippedByReason);
        $this->assertDatabaseCount('attendance_days', 101);
        $this->assertDatabaseCount('attendance_marks', 0);
    }

    public function test_audit_records_manual_scope_duration_and_per_enrollment_results(): void
    {
        $actor = User::factory()->create();
        $full = $this->marked(2);
        $partial = $this->marked(1);
        $absent = $this->enroll();
        $retired = $this->enroll();
        $retired->update(['status' => 'retirado']);
        $this->enroll()->update(['enrollment_date' => '2026-12-11']);
        $summary = $this->service->close($this->date, $this->room->id, $actor);
        $run = AttendanceClosureRun::findOrFail($summary->runId);
        $this->assertSame('completed', $run->status);
        $this->assertSame('manual', $run->source);
        $this->assertTrue($run->executedBy->is($actor));
        $this->assertTrue($run->classroom->is($this->room));
        $this->assertSame('2026-12-10', $run->attendance_date->toDateString());
        $this->assertTrue($run->finished_at->gte($run->started_at));
        $this->assertGreaterThanOrEqual(0, $run->duration_ms);
        $this->assertSame([5, 1, 1, 1, 2, 1, 0], [
            $run->total_enrollments, $run->present_count, $run->partial_count,
            $run->absent_count, $run->skipped_count, $run->review_count, $run->failed_count,
        ]);
        $items = $run->items->keyBy('enrollment_id');
        $this->assertCount(5, $items);
        $this->assertSame('present', $items[$full->enrollment_id]->outcome);
        $this->assertSame('partial', $items[$partial->enrollment_id]->outcome);
        $this->assertSame('absent', $items[$absent->id]->outcome);
        $this->assertSame('skipped', $items[$retired->id]->outcome);
        $this->assertSame('enrollment_review', $items[$retired->id]->reason);
        $this->assertTrue($items[$retired->id]->requires_review);
        $this->assertTrue($items[$retired->id]->recorded_at->isSameDay($this->date));
        $this->assertSame(1, $run->items()->where('requires_review', true)->count());
    }

    public function test_audit_repeat_has_its_own_history_and_no_duplicate_closure(): void
    {
        $this->enroll();
        $first = $this->service->close($this->date);
        $second = $this->service->close($this->date);
        $this->assertNotSame($first->runId, $second->runId);
        $this->assertDatabaseCount('attendance_days', 1);
        $this->assertDatabaseCount('attendance_closure_items', 2);
        $this->assertDatabaseHas('attendance_closure_runs', [
            'id' => $first->runId, 'source' => 'automatic', 'executed_by_user_id' => null,
            'grade_section_id' => null, 'absent_count' => 1, 'skipped_count' => 0,
        ]);
        $this->assertDatabaseHas('attendance_closure_runs', [
            'id' => $second->runId, 'absent_count' => 0, 'skipped_count' => 1, 'review_count' => 0,
        ]);
        $this->assertDatabaseHas('attendance_closure_items', [
            'run_id' => $second->runId, 'reason' => 'already_closed', 'requires_review' => false,
        ]);
    }

    public function test_audit_empty_run_finishes_with_zero_counts(): void
    {
        $summary = $this->service->close($this->date);
        $run = AttendanceClosureRun::findOrFail($summary->runId);
        $this->assertSame('completed', $run->status);
        $this->assertSame(0, $run->total_enrollments);
        $this->assertNotNull($run->finished_at);
        $this->assertCount(0, $run->items);
    }

    public function test_audit_failure_to_save_item_rolls_back_day_and_keeps_safe_reason(): void
    {
        $first = $this->enroll();
        $this->enroll();
        AttendanceClosureItem::creating(function (AttendanceClosureItem $item) use ($first) {
            if ($item->enrollment_id === $first->id && $item->outcome !== 'failed') {
                throw new \RuntimeException('Detalle privado de prueba');
            }
        });
        $summary = $this->service->close($this->date);
        $run = AttendanceClosureRun::findOrFail($summary->runId);
        $this->assertSame('completed_with_errors', $run->status);
        $this->assertSame([$first->id], $summary->failedIds);
        $this->assertSame([2, 1, 1], [$run->total_enrollments, $run->failed_count, $run->absent_count]);
        $this->assertDatabaseMissing('attendance_days', ['enrollment_id' => $first->id]);
        $this->assertDatabaseHas('attendance_closure_items', [
            'enrollment_id' => $first->id, 'outcome' => 'failed', 'reason' => 'enrollment_failed',
        ]);
        $this->assertStringNotContainsString('Detalle privado', $run->load('items')->toJson());
    }

    public function test_audit_interruption_preserves_committed_progress_and_stops_batch(): void
    {
        $this->enroll();
        $second = $this->enroll();
        $this->enroll();
        AttendanceClosureItem::creating(function (AttendanceClosureItem $item) use ($second) {
            if ($item->enrollment_id === $second->id) {
                throw new \RuntimeException('Auditoría interrumpida');
            }
        });
        try {
            $this->service->close($this->date);
            $this->fail('El cierre debió detenerse.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Auditoría interrumpida', $error->getMessage());
        }
        $run = AttendanceClosureRun::sole();
        $this->assertSame('failed', $run->status);
        $this->assertSame('run_interrupted', $run->error_code);
        $this->assertNotNull($run->finished_at);
        $this->assertSame(1, $run->total_enrollments);
        $this->assertSame(1, $run->absent_count);
        $this->assertCount(1, $run->items);
        $this->assertDatabaseCount('attendance_days', 1);
    }

    public function test_console_preview_uses_only_reads_and_matches_real_results(): void
    {
        $full = $this->marked(2);
        $this->marked(1);
        $this->enroll();
        $this->enroll()->update(['status' => 'retirado']);
        $this->enroll()->update(['enrollment_date' => '2026-12-11']);
        $db = DB::connection();
        $db->flushQueryLog();
        $db->enableQueryLog();
        try {
            $preview = $this->service->preview($this->date);
            $this->artisan('attendance:close', ['--dry-run' => true])
                ->expectsOutputToContain('SIMULACIÓN · 2026-12-10 · Toda la institución')
                ->expectsOutputToContain('Revisar matrícula (enrollment_review) · 1')
                ->expectsOutputToContain('sin guardar jornadas ni historial')
                ->assertSuccessful();
            $queries = array_column($db->getQueryLog(), 'query');
        } finally {
            $db->disableQueryLog();
        }
        $this->assertNotEmpty($queries);
        $this->assertSame([], array_values(array_filter($queries, fn ($sql) => ! preg_match('/^select /i', $sql)
            || stripos($sql, 'for update') !== false)));
        $this->assertNull($preview->runId);
        $this->assertDatabaseCount('attendance_days', 2);
        $this->assertDatabaseCount('attendance_closure_runs', 0);
        $this->assertDatabaseCount('attendance_closure_items', 0);
        $this->assertSame('pending', $full->fresh()->status->value);
        $this->assertSame([1, 1, 1, 2], [$preview->present, $preview->partial, $preview->absent, $preview->skipped]);
        $actual = $this->service->closeFromConsole($this->date);
        foreach (['evaluated', 'present', 'partial', 'absent', 'skipped', 'skippedByReason', 'issues', 'failedIds'] as $key) {
            $this->assertSame($preview->$key, $actual->$key, $key);
        }
        Queue::assertNothingPushed();
    }

    public function test_console_confirmation_and_repeat_keep_console_origin(): void
    {
        $this->enroll();
        $options = ['--date' => '2026-12-10', '--classroom' => (string) $this->room->id];
        $question = 'Se guardarán los cierres y su auditoría. ¿Continuar?';
        $this->artisan('attendance:close', $options)->expectsConfirmation($question, 'no')->assertFailed();
        $this->assertDatabaseCount('attendance_closure_runs', 0);
        $this->assertDatabaseCount('attendance_days', 0);
        $this->artisan('attendance:close', $options)->expectsConfirmation($question, 'yes')
            ->expectsOutputToContain('CIERRE REAL · 2026-12-10 · Aula #'.$this->room->id)
            ->expectsOutputToContain('Ejecución #')->assertSuccessful();
        $this->assertDatabaseHas('attendance_days', ['closure_source' => 'console', 'closed_by_user_id' => null]);
        $this->assertDatabaseHas('attendance_closure_runs', [
            'source' => 'console', 'grade_section_id' => $this->room->id, 'executed_by_user_id' => null,
        ]);
        $this->artisan('attendance:close', $options + ['--dry-run' => true])
            ->expectsOutputToContain('Jornada ya cerrada (already_closed) · 1')->assertSuccessful();
        $this->assertDatabaseCount('attendance_closure_runs', 1);
        $this->artisan('attendance:close', $options + ['--force' => true])->assertSuccessful();
        $this->assertDatabaseCount('attendance_days', 1);
        $this->assertDatabaseCount('attendance_closure_runs', 2);
    }

    public function test_console_invalid_options_never_widen_scope_or_write(): void
    {
        $this->enroll();
        foreach ([
            ['--date' => '2026-12-11'], ['--date' => '2026-02-29'], ['--date' => '2026-1-2'],
            ['--date' => ''], ['--classroom' => ''], ['--classroom' => '0'], ['--classroom' => '-1'],
            ['--classroom' => '1x'], ['--classroom' => '9999999'], ['--dry-run' => true],
        ] as $options) {
            $this->artisan('attendance:close', $options + ['--force' => true])->assertExitCode(2);
        }
        $this->assertDatabaseCount('attendance_days', 0);
        $this->assertDatabaseCount('attendance_closure_runs', 0);
    }

    public function test_console_force_respects_time_and_classroom_scope(): void
    {
        $this->enroll();
        $other = GradeSection::where('academic_year_id', $this->room->academic_year_id)
            ->where('id', '!=', $this->room->id)->firstOrFail();
        $this->enroll($other);
        $this->travelTo($this->date->setTime(12, 0));
        $this->artisan('attendance:close', ['--classroom' => $this->room->id, '--force' => true])
            ->expectsOutputToContain('(waiting) · 1')->assertSuccessful();
        $this->assertDatabaseCount('attendance_days', 0);
        $this->assertDatabaseHas('attendance_closure_runs', ['total_enrollments' => 1, 'skipped_count' => 1]);
    }

    public function test_console_fails_on_individual_errors_and_prints_run_number(): void
    {
        $this->enroll();
        AttendanceDay::saving(fn () => throw new \RuntimeException('Fallo controlado'));
        $this->artisan('attendance:close', ['--force' => true])
            ->expectsOutputToContain('Matrículas fallidas')->expectsOutputToContain('Ejecución #')->assertExitCode(1);
        $this->assertDatabaseHas('attendance_closure_runs', ['status' => 'completed_with_errors', 'failed_count' => 1]);
    }

    public function test_console_preview_past_date_respects_no_events_and_unmatched_marks(): void
    {
        $day = $this->marked(1);
        $day->marks()->update(['attendance_schedule_event_id' => null, 'status' => 'unmatched']);
        $this->artisan('attendance:close', ['--date' => '2026-12-09', '--dry-run' => true])
            ->expectsOutputToContain('(no_events) · 1')->assertSuccessful();
        $this->artisan('attendance:close', ['--dry-run' => true])
            ->expectsOutputToContain('(marks_review) · 1')->assertSuccessful();
        $this->assertDatabaseCount('attendance_closure_runs', 0);
        $this->assertFalse($day->fresh()->isClosed());
    }

    private function scheduleMode(string $mode = 'live', string $start = '2026-12-10', int $days = 2): void
    {
        config(['attendance.scheduler_mode' => $mode, 'attendance.scheduler_start' => $start,
            'attendance.catch_up_days' => $days]);
    }

    public function test_scheduler_frequency_and_disabled_mode(): void
    {
        $this->enroll();
        $this->scheduleMode('disabled');
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains($event->command ?? '', 'attendance:scheduled'));
        $this->assertNotNull($event);
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertSame('America/Lima', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertFalse($event->filtersPass(app()));
        $this->artisan('attendance:scheduled')->assertSuccessful();
        $this->assertDatabaseCount('attendance_days', 0);
        $this->scheduleMode('preview');
        $this->assertTrue($event->filtersPass(app()));
        $this->artisan('attendance:scheduled')->expectsOutputToContain('Simulación · 2026-12-10 · 1 evaluadas · 1 cierres')->assertSuccessful();
        $this->assertDatabaseCount('attendance_closure_runs', 0);
        $this->assertDatabaseCount('attendance_days', 0);
    }

    public function test_scheduler_invalid_configuration_and_future_start_do_not_write(): void
    {
        $this->enroll();
        foreach ([['live', '', 2], ['live', '2026-02-29', 2], ['live', '2026-12-10', 8],
            ['live', '2026-12-10', -1], ['unknown', '2026-12-10', 1]] as $values) {
            $this->scheduleMode(...$values);
            $this->artisan('attendance:scheduled')->assertExitCode(2);
        }
        $this->scheduleMode('live', '2026-12-11');
        $this->artisan('attendance:scheduled')->assertSuccessful();
        $this->assertDatabaseCount('attendance_closure_runs', 0);
        $this->assertDatabaseCount('attendance_days', 0);
    }

    public function test_scheduler_waits_for_window_and_does_not_repeat_finished_runs(): void
    {
        $this->scheduleMode();
        $this->enroll();
        $this->marked(2);
        $this->travelTo($this->date->setTime(13, 44));
        $this->artisan('attendance:scheduled')->assertSuccessful();
        $this->assertDatabaseCount('attendance_closure_runs', 0);
        $this->travelTo($this->date->setTime(13, 45));
        $this->artisan('attendance:scheduled')->assertSuccessful();
        $this->travel(5)->minutes();
        $this->artisan('attendance:scheduled')->assertSuccessful();
        $this->assertDatabaseCount('attendance_closure_runs', 1);
        $this->assertDatabaseCount('attendance_closure_items', 2);
        $this->assertDatabaseHas('attendance_closure_runs', [
            'source' => 'automatic', 'present_count' => 1, 'absent_count' => 1, 'status' => 'completed',
        ]);
        Queue::assertNothingPushed();
    }

    public function test_scheduler_limits_recovery_to_lookback_and_start_date(): void
    {
        $this->enroll();
        $this->travelTo($this->date->addDays(2)->setTime(10, 0));
        $this->scheduleMode('live', '2026-12-01', 1);
        $this->artisan('attendance:scheduled')->assertSuccessful();
        $this->scheduleMode('live', '2026-12-11', 7);
        $this->artisan('attendance:scheduled')->assertSuccessful();
        $this->assertDatabaseCount('attendance_closure_runs', 0);
        $this->scheduleMode('live', '2026-12-10', 2);
        $this->artisan('attendance:scheduled')->assertSuccessful();
        $this->assertSame('2026-12-10', AttendanceDay::sole()->date->toDateString());
        $this->assertSame('2026-12-10', AttendanceClosureRun::sole()->attendance_date->toDateString());
    }

    public function test_scheduler_avoids_overlapping_commands(): void
    {
        $this->enroll();
        $this->scheduleMode();
        $lock = Cache::lock('attendance:scheduled:lock', 1800);
        $this->assertTrue($lock->get());
        try {
            $this->artisan('attendance:scheduled')->expectsOutputToContain('en curso')->assertSuccessful();
            $this->assertDatabaseCount('attendance_closure_runs', 0);
        } finally {
            $lock->release();
        }
        $this->artisan('attendance:scheduled')->assertSuccessful();
        $this->assertDatabaseCount('attendance_days', 1);
    }

    public function test_scheduler_only_marks_stale_automatic_runs_and_preserves_progress(): void
    {
        $e = $this->enroll();
        $make = fn ($source, $minutes) => DB::table('attendance_closure_runs')->insertGetId([
            'source' => $source, 'status' => 'running', 'attendance_date' => '2026-12-10',
            'started_at' => now()->subMinutes($minutes),
        ]);
        $old = $make('automatic', 90);
        $console = $make('console', 90);
        $recent = $make('automatic', 10);
        $active = $make('automatic', 120);
        foreach ([$old => 80, $active => 3] as $id => $ago) {
            DB::table('attendance_closure_items')->insert([
                'run_id' => $id, 'enrollment_id' => $e->id, 'grade_section_id' => $this->room->id,
                'outcome' => 'skipped', 'recorded_at' => now()->subMinutes($ago),
            ]);
            DB::table('attendance_closure_runs')->where('id', $id)->update(['total_enrollments' => 1, 'skipped_count' => 1]);
        }
        $this->scheduleMode('preview');
        $this->artisan('attendance:scheduled')->assertSuccessful();
        $this->assertSame(4, AttendanceClosureRun::where('status', 'running')->count());
        $this->scheduleMode();
        $this->artisan('attendance:scheduled')->assertSuccessful();
        $this->assertDatabaseHas('attendance_closure_runs', ['id' => $old, 'status' => 'failed',
            'total_enrollments' => 1, 'error_code' => 'automatic_timeout']);
        foreach ([$console, $recent, $active] as $id) {
            $this->assertDatabaseHas('attendance_closure_runs', ['id' => $id, 'status' => 'running']);
        }
        $this->assertDatabaseCount('attendance_days', 0);
        $this->travel(61)->minutes();
        $this->artisan('attendance:scheduled')->assertSuccessful();
        $this->assertDatabaseCount('attendance_days', 1);
        $this->assertDatabaseHas('attendance_closure_runs', ['id' => $console, 'status' => 'running']);
    }

    public function test_scheduler_does_not_generate_empty_runs_for_holiday_or_inconsistent_marks(): void
    {
        $this->scheduleMode();
        $day = $this->marked(1);
        $holiday = AttendanceCalendarException::create([
            'academic_year_id' => $this->room->academic_year_id, 'date' => $this->date,
            'type' => 'non_working', 'name' => 'Suspensión', 'is_active' => true,
        ]);
        $this->artisan('attendance:scheduled')->assertSuccessful();
        $holiday->update(['is_active' => false]);
        $day->marks()->update(['attendance_schedule_event_id' => null, 'status' => 'unmatched']);
        $this->artisan('attendance:scheduled')->assertSuccessful();
        $this->assertDatabaseCount('attendance_closure_runs', 0);
        $this->assertFalse($day->fresh()->isClosed());
    }
}
