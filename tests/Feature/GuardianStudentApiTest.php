<?php

namespace Tests\Feature;

use App\Models\Guardian;
use App\Models\Person;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GuardianStudentApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/guardian/students';

    private function person(string $dni): Person
    {
        return Person::create([
            'document_type' => 'DNI',
            'document_number' => $dni,
            'first_names' => 'Alex',
            'paternal_surname' => 'Mendoza',
            'maternal_surname' => 'Torres',
            'is_active' => true,
        ]);
    }

    private function guardian(string $dni, string $code): Guardian
    {
        return Guardian::create([
            'person_id' => $this->person($dni)->id,
            'guardian_code' => $code,
            'is_active' => true,
        ]);
    }

    private function student(Guardian $guardian, string $dni, string $code): Student
    {
        $student = Student::create([
            'person_id' => $this->person($dni)->id,
            'student_code' => $code,
        ]);
        $guardian->students()->attach($student->id, [
            'relationship' => 'padre',
            'is_primary' => false,
            'receives_notifications' => false,
        ]);

        return $student;
    }

    private function signIn(Guardian $guardian): void
    {
        $this->actingAs(User::factory()->create([
            'person_id' => $guardian->person_id,
            'is_active' => true,
        ]), 'api');
    }

    public function test_guardian_lists_only_linked_students_and_can_read_their_details(): void
    {
        $guardian = $this->guardian('10000001', 'G2600001');
        $other = $this->guardian('10000002', 'G2600002');
        $first = $this->student($guardian, '20000001', 'S2600001');
        $second = $this->student($guardian, '20000002', 'S2600002');
        $this->student($other, '20000003', 'S2600003');
        $this->signIn($guardian);

        $this->getJson('/api/students')->assertForbidden();
        $this->getJson('/api/students/'.$first->id)->assertForbidden();
        $this->getJson(self::URL.'?guardian_id='.$other->id)->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.1.id', $second->id);

        $this->getJson(self::URL.'/'.$second->id)->assertOk()
            ->assertJsonPath('data.student_code', $second->student_code);
    }

    public function test_other_familys_student_is_outside_the_guardians_scope(): void
    {
        $guardian = $this->guardian('10000001', 'G2600001');
        $other = $this->guardian('10000002', 'G2600002');
        $student = $this->student($other, '20000001', 'S2600001');
        $this->signIn($guardian);

        $this->getJson(self::URL)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::URL.'/'.$student->id)->assertNotFound();
    }

    public function test_guest_requires_authentication(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
    }

    public function test_account_without_guardian_profile_is_forbidden(): void
    {
        $this->actingAs(User::factory()->create(['is_active' => true]), 'api');
        $this->getJson(self::URL)->assertForbidden();
    }

    public function test_inactive_guardian_is_forbidden(): void
    {
        $guardian = $this->guardian('10000001', 'G2600001');
        $guardian->update(['is_active' => false]);
        $this->signIn($guardian);
        $this->getJson(self::URL)->assertForbidden();
    }
}
