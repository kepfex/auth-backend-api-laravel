<?php

namespace Tests\Feature;

use App\Models\GradeSection;
use App\Models\Person;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class KioskPhotoTest extends TestCase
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
            'name' => 'Horario de prueba del kiosco',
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

    public function test_kiosk_thumbnail_requires_permission_and_recent_valid_scan(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('private/thumb.jpg', 'thumbnail-only');
        $this->student->forceFill(['photo_path' => 'private/full.jpg', 'photo_thumbnail_path' => 'private/thumb.jpg'])->save();
        $url = '/api/attendance/kiosk-photo';
        $qr = ['qr' => $this->card];
        $this->postJson($url, $qr)->assertUnauthorized();
        $this->actingAs(User::factory()->create(), 'api');
        $this->postJson($url, $qr)->assertForbidden();
        $this->actingAs(User::factory()->create()->assignRole('secretaria'), 'api');
        $this->postJson($url, $qr)->assertNoContent();
        $this->postJson('/api/attendance/scan', $qr)->assertCreated()
            ->assertJsonPath('data.result', 'accepted')->assertDontSee('private/', false)
            ->assertJsonMissingPath('data.student.id')->assertJsonMissingPath('data.student.photo');
        $this->postJson($url, $qr)->assertOk()->assertHeader('Content-Type', 'image/jpeg')
            ->assertContent('thumbnail-only');
        $this->travel(21)->seconds();
        $this->postJson($url, $qr)->assertNoContent();
        $this->postJson('/api/attendance/scan', $qr)->assertCreated()->assertJsonPath('data.result', 'duplicate');
        $this->postJson($url, $qr)->assertOk();
        $this->assertDatabaseCount('attendance_marks', 1);
        $this->student->qrCard()->update(['is_active' => false]);
        $this->postJson($url, $qr)->assertNoContent();
    }

    public function test_guest_scan_still_works_without_disclosing_photos(): void
    {
        $this->postJson('/api/attendance/scan', ['qr' => $this->card])
            ->assertCreated()->assertJsonPath('data.result', 'accepted')->assertJsonMissingPath('data.student.photo');
        $this->postJson('/api/attendance/kiosk-photo', ['qr' => $this->card])->assertUnauthorized();
    }
}
