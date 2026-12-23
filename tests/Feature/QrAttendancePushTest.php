<?php

namespace Tests\Feature;

use App\Enums\AttendanceMarkStatus;
use App\Enums\AttendanceScheduleEventType;
use App\Enums\QrScanResult;
use App\Models\AttendanceMark;
use App\Models\GradeSection;
use App\Models\Guardian;
use App\Models\Person;
use App\Models\Student;
use App\Models\User;
use App\Services\Push\AttendanceNoticeDetails;
use App\Services\Push\FcmCredentials;
use App\Services\Qr\QrAttendanceScanService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class QrAttendancePushTest extends TestCase
{
    use RefreshDatabase;

    private Student $student;

    private string $card;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 08:00', 'America/Lima'));
        $this->seed();
        Http::preventStrayRequests();
        $room = GradeSection::firstOrFail();
        $this->student = Student::create(['person_id' => $this->person(1)->id, 'student_code' => 'A2600001']);
        $this->card = (string) Str::uuid();
        $this->student->qrCard()->create(['uuid' => $this->card]);
        DB::table('enrollments')->insert([
            'student_id' => $this->student->id,
            'grade_section_id' => $room->id,
            'academic_year_id' => $room->academic_year_id,
            'enrollment_date' => '2026-03-01'
        ]);
        $schedule = DB::table('attendance_schedules')->insertGetId([
            'academic_year_id' => $room->academic_year_id,
            'educational_level_id' => $room->grade->educational_level_id,
            'name' => 'M9',
            'valid_from' => '2026-03-01',
            'valid_until' => '2026-12-20'
        ]);
        DB::table('attendance_schedule_events')->insert([
            'attendance_schedule_id' => $schedule,
            'day_of_week' => 4,
            'sequence' => 1,
            'event_type' => 'entry',
            'expected_time' => '08:00:00'
        ]);
    }

    private function person(int $n): Person
    {
        return Person::create([
            'document_type' => 'DNI',
            'document_number' => (string) (20000000 + $n),
            'first_names' => 'Prueba',
            'paternal_surname' => 'Uno',
            'maternal_surname' => 'Dos'
        ]);
    }

    private function phone(int $n, ?bool $consent): Guardian
    {
        $person = $this->person($n);
        $guardian = Guardian::create(['person_id' => $person->id, 'guardian_code' => 'P260000' . $n]);
        if ($consent !== null) {
            $guardian->students()->attach($this->student->id, ['relationship' => 'padre', 'receives_notifications' => $consent]);
        }
        $user = User::factory()->create(['person_id' => $person->id]);
        $this->addDevice($guardian, $user, 'test' . $n);

        return $guardian;
    }

    private function addDevice(Guardian $guardian, User $user, string $token): void
    {
        $sid = (string) Str::uuid();
        DB::table('guardian_sessions')->insert([
            'id' => $sid,
            'guardian_id' => $guardian->id,
            'user_id' => $user->id,
            'generation' => 1,
            'expires_at' => now()->addHour()
        ]);
        DB::table('guardian_push_devices')->insert([
            'session_id' => $sid,
            'token_hash' => hash('sha256', $token),
            'fcm_token' => Crypt::encryptString($token),
            'created_at' => now(),
            'updated_at' => now()
        ]);
    }

    public function test_accepted_qr_queues_only_authorized_devices_and_duplicate_does_not_repeat(): void
    {
        $family = $this->phone(2, true);
        $this->addDevice($family, $family->person->user, 'second-phone');
        $this->phone(3, false);
        $this->phone(4, null);
        $scanner = app(QrAttendanceScanService::class);
        $this->assertSame(QrScanResult::Accepted, $scanner->process($this->card)->result);
        $this->assertSame(QrScanResult::Duplicate, $scanner->process($this->card)->result);
        $this->assertDatabaseCount('attendance_marks', 1);
        $this->assertDatabaseCount('jobs', 2);
        $this->assertDatabaseCount("guardian_notices", 1);
        Http::assertNothingSent();
        $this->mock(FcmCredentials::class)->shouldReceive('authorize')->twice()
            ->andReturn(['project' => 'test-project', 'access' => 'fake']);
        Http::fake(['*' => Http::response(['name' => 'projects/test-project/messages/1'])]);
        Queue::connection('attendance')->pop()->fire();
        Queue::connection('attendance')->pop()->fire();
        $this->assertEqualsCanonicalizing(['test2', 'second-phone'], Http::recorded()
            ->map(fn($pair) => $pair[0]['message']['token'])->all());
        $room = $this->student->enrollments()->firstOrFail()->gradeSection;
        $body = "Entrada de Prueba Uno Dos - {$room->grade->name}  {$room->section->name}. Registrada el 10/12/2026 a las 08:00. Estado: A tiempo.";
        Http::assertSent(fn($request) => $request['message']['token'] === 'test2'
            && $request['message']['notification']['title'] === 'Control de Asistencia ACP'
            && $request['message']['notification']['body'] === $body
            && $request['message']['android']['notification']['visibility'] === 'PRIVATE');
    }

    public function test_notice_text_uses_the_recorded_event_and_schedule_status(): void
    {
        app(QrAttendanceScanService::class)->process($this->card);
        $mark = AttendanceMark::firstOrFail();
        // Probar la representación de una salida anticipada sin cambiar datos de asistencia.
        $mark->event_type = AttendanceScheduleEventType::Exit;
        $mark->status = AttendanceMarkStatus::Early;
        $mark->recorded_at = CarbonImmutable::parse('2026-12-10 12:30', 'America/Lima');
        $room = $this->student->enrollments()->firstOrFail()->gradeSection;
        $this->assertSame(
            "Salida de Prueba Uno Dos - {$room->grade->name}  {$room->section->name}. Registrada el 10/12/2026 a las 12:30. Estado: Anticipado.",
            AttendanceNoticeDetails::body($mark)
        );
    }

    public function test_guardian_who_opts_out_while_job_waits_is_skipped(): void
    {
        $guardian = $this->phone(2, true);
        app(QrAttendanceScanService::class)->process($this->card);
        $guardian->students()->updateExistingPivot($this->student->id, ['receives_notifications' => false]);
        $this->mock(FcmCredentials::class)->shouldNotReceive('authorize');
        Queue::connection('attendance')->pop()->fire();
        Http::assertNothingSent();
    }

    public function test_rollback_discards_scan_and_queued_delivery_together(): void
    {
        $this->phone(2, true);
        DB::beginTransaction();
        app(QrAttendanceScanService::class)->process($this->card);
        $this->assertDatabaseCount('jobs', 1);
        DB::rollBack();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('attendance_marks', 0);
    }

    public function test_mobile_history_and_private_inbox(): void
    {
        config(['jwt.secret' => str_repeat('z', 80)]);
        $owner = $this->phone(2, true);
        $other = $this->phone(3, null);
        DB::table('guardian_push_devices')->delete();
        app(QrAttendanceScanService::class)->process($this->card);
        $this->assertDatabaseCount('guardian_notices', 1);
        $this->assertDatabaseCount('jobs', 0);
        $login = function ($guardian) {
            auth()->forgetGuards();
            app('tymon.jwt')->unsetToken();
            $token = $this->postJson('/api/mobile/auth/login', [
                'email' => $guardian->person->user->email,
                'password' => 'password',
            ])->assertOk()->json('token');
            auth()->forgetGuards();
            app('tymon.jwt')->unsetToken();
            return ['Authorization' => 'Bearer ' . $token];
        };
        $list = '/api/guardian/students/notices';
        $base = '/api/guardian/students/' . $this->student->id . '/attendance';
        $this->getJson($list)->assertUnauthorized();
        $headers = $login($owner);
        foreach (['day' => '10', 'week' => '07', 'month' => '01'] as $period => $start) {
            $this->getJson("$base/$period/2026-12-10", $headers)->assertOk()
                ->assertJsonPath('from', "2026-12-$start")->assertJsonPath('to', '2026-12-10')
                ->assertJsonPath('data.0.marks.0.time', '08:00:00')->assertJsonCount(1, 'data');
        }
        $this->getJson("$base/day/2026-12-09", $headers)->assertJsonCount(0, 'data');
        $this->getJson("$base/day/2026-12-11", $headers)->assertUnprocessable();
        $this->getJson("$base/day/2026-02-30", $headers)->assertUnprocessable();
        $room = $this->student->enrollments()->firstOrFail()->gradeSection;
        $id = $this->getJson($list, $headers)->assertOk()
            ->assertJsonPath('unread', 1)
            ->assertJsonPath('data.0.student_id', $this->student->id)
            ->assertJsonPath('data.0.student_name', 'Prueba Uno Dos')
            ->assertJsonPath('data.0.grade', $room->grade->name)
            ->assertJsonPath('data.0.section', $room->section->name)
            ->assertJsonPath('data.0.event', 'Entrada')
            ->assertJsonPath('data.0.status', 'on_time')
            ->assertJsonPath('data.0.status_label', 'A tiempo')
            ->assertJsonMissingPath('data.0.attendance_mark_id')
            ->json('data.0.id');
        $this->getJson("$list/$id", $headers)->assertJsonCount(0, 'data');
        $this->putJson("$list/$id/read", [], $headers)->assertOk();
        $this->putJson("$list/$id/read", [], $headers)->assertOk();
        $this->getJson($list, $headers)->assertJsonPath('unread', 0);
        $owner->students()->updateExistingPivot($this->student->id, ['receives_notifications' => false]);
        $this->getJson($list, $headers)->assertJsonCount(0, 'data');
        $owner->students()->updateExistingPivot($this->student->id, ['receives_notifications' => true]);
        $headers = $login($other);
        $this->getJson($list, $headers)->assertJsonCount(0, 'data');
        $this->getJson("$base/day/2026-12-10", $headers)->assertNotFound();
        $this->putJson("$list/$id/read", [], $headers)->assertNotFound();
    }
}
