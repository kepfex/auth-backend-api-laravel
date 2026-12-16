<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class StudentPhotoTest extends TestCase
{
    use RefreshDatabase;

    private Student $student;

    private User $admin;

    private string $url;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAGQAAACWCAIAAACn2roRAAAA5ElEQVR42u3QQREAMAgAoLkWdjOWga3g24MIRFY/dr4CWbJkyZIlS4EsWbJkyZKlQJYsWbJkyVIgS5YsWbJkKZAlS5YsWbIUyJIlS5YsWQpkyZIlS5YsBbJkyZIlS5YCWbJkyZIlS4EsWbJkyZKlQJYsWbJkyVIgS5YsWbJkKZAlS5YsWbIUyJIlS5YsWQpkyZIlS5YsBbJkyZIlS5YCWbJkyZIlS4EsWbJkyZKlQJYsWbJkyVIgS5YsWbJkKZAlS5YsWbIUyJIlS5YsWQpkyZIlS5YsBbJkyZIlS5YCWbJkybppAKb1AjWpS4aBAAAAAElFTkSuQmCC';

    private const JPG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCACWAIwDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAb/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCNAUadAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAf/2Q==';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('administrador');
        $person = Person::create(['document_type' => 'DNI', 'document_number' => '00000010', 'first_names' => 'Ana', 'paternal_surname' => 'Paz', 'maternal_surname' => 'Gil']);
        $this->student = Student::create(['person_id' => $person->id, 'student_code' => 'A2600001', 'status' => 'activo']);
        $this->url = '/api/students/'.$this->student->id.'/photo';
    }

    private function upload(bool $jpg = false)
    {
        return $this->postJson($this->url, ['photo' => UploadedFile::fake()->createWithContent($jpg ? 'test.jpg' : 'test.png', base64_decode($jpg ? self::JPG : self::PNG))]);
    }

    private function needGd(): void
    {
        if (! function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('Activa GD en PHP para verificar el procesamiento.');
        }
    }

    public function test_protects_reads_and_writes(): void
    {
        $this->getJson($this->url)->assertUnauthorized();
        $this->actingAs(User::factory()->create(), 'api');
        $this->getJson($this->url.'/thumbnail')->assertForbidden();
        $this->getJson($this->url)->assertForbidden();
        $this->upload()->assertForbidden();
        $this->deleteJson($this->url)->assertForbidden();
        $reader = User::factory()->create()->givePermissionTo('estudiantes.ver');
        $this->actingAs($reader, 'api');
        $this->getJson($this->url)->assertNotFound();
        $this->upload()->assertForbidden();
        $this->deleteJson($this->url)->assertForbidden();
    }

    public function test_optional_photo_and_invalid_input(): void
    {
        $this->actingAs($this->admin, 'api');
        $this->getJson('/api/students/'.$this->student->id)->assertOk()->assertJsonPath('data.has_photo', false);
        $this->getJson($this->url)->assertNotFound();
        $this->getJson($this->url.'/thumbnail')->assertNotFound();
        foreach ([UploadedFile::fake()->createWithContent('foto.jpg', 'texto'), UploadedFile::fake()->create('foto.png', 2100, 'image/png'), UploadedFile::fake()->createWithContent('foto.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAABQAAACWCAIAAABRkz+JAAAAPElEQVR42u3LMQEAIAgAMKQF3YhlYDrg6fbvVN/Yynggy7Isy7Isy7Isy7Isy7Isy7Isy7Isy7Isy7/nARWZAjVxhXqJAAAAAElFTkSuQmCC'))] as $file) {
            $this->postJson($this->url, ['photo' => $file])->assertUnprocessable()->assertJsonValidationErrors('photo');
        }
        $this->assertEmpty(Storage::disk('local')->allFiles());
    }

    public function test_versions_sizes_replacement_and_qr_preservation(): void
    {
        $this->needGd();
        $this->actingAs($this->admin, 'api');
        $uuid = (string) Str::uuid();
        $this->student->qrCard()->create(['uuid' => $uuid, 'is_active' => true]);
        $version = $this->upload()->assertOk()->assertJsonPath('data.has_photo', true)->assertJsonMissingPath('data.photo_path')->json('data.photo_version');
        $this->assertNotEmpty($version);
        $this->getJson('/api/students')->assertOk()->assertJsonPath('data.0.photo_version', $version)->assertJsonMissingPath('data.0.photo_thumbnail_path');
        $this->assertArrayNotHasKey('photo_path', $this->student->refresh()->toArray());
        $old = Storage::disk('local')->allFiles();
        $this->assertCount(2, $old);
        foreach (['' => [400, 600], '/thumbnail' => [80, 120]] as $suffix => $size) {
            $jpeg = $this->getJson($this->url.$suffix.'?v='.$version)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->getContent();
            $this->assertSame($size, array_slice(getimagesizefromstring($jpeg), 0, 2));
        }
        $new = $this->upload(true)->assertOk()->json('data.photo_version');
        $this->assertNotSame($version, $new);
        Storage::disk('local')->assertMissing($old);
        $this->getJson($this->url.'?v='.$version)->assertStatus(409);
        $this->deleteJson($this->url)->assertOk()->assertJsonPath('data.has_photo', false)->assertJsonPath('data.photo_version', null);
        $this->deleteJson($this->url)->assertOk();
        $this->assertEmpty(Storage::disk('local')->allFiles());
        $this->assertSame($uuid, $this->student->qrCard()->value('uuid'));
    }

    public function test_partial_write_keeps_original_pair(): void
    {
        $this->needGd();
        $this->actingAs($this->admin, 'api');
        $this->upload()->assertOk();
        $disk = Storage::disk('local');
        $old = $disk->allFiles();
        $version = $this->student->refresh()->photoInfo()['photo_version'];
        $mock = \Mockery::mock($disk);
        $mock->shouldReceive('put')->twice()->andReturnUsing(fn ($path, $bytes) => ! str_ends_with($path, '_thumb.jpg') && $disk->put($path, $bytes));
        Storage::set('local', $mock);
        $this->upload(true)->assertStatus(503);
        $this->assertSame($old, $disk->allFiles());
        $this->assertSame($version, $this->student->refresh()->photoInfo()['photo_version']);
    }

    public function test_database_failure_removes_new_files(): void
    {
        $this->needGd();
        $this->actingAs($this->admin, 'api');
        Student::saving(fn () => false);
        $this->upload()->assertStatus(503);
        $this->assertEmpty(Storage::disk('local')->allFiles());
        $this->assertNull($this->student->refresh()->photo_path);
    }

    public function test_filters_photo_before_pagination_and_combines_search_and_status(): void
    {
        $this->actingAs($this->admin, 'api');
        $this->student->forceFill(['photo_path' => 'private/example.jpg'])->save();
        foreach (['activo', 'inactivo'] as $i => $status) {
            $person = Person::create([
                'document_type' => 'DNI', 'document_number' => '0000002'.$i,
                'first_names' => 'Luis', 'paternal_surname' => 'Paz', 'maternal_surname' => 'Gil',
            ]);
            Student::create(['person_id' => $person->id, 'student_code' => 'A260000'.($i + 2), 'status' => $status]);
        }

        $this->getJson('/api/students')->assertOk()->assertJsonPath('meta.total', 3);
        $this->getJson('/api/students?has_photo=1&per_page=1')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $this->student->id)
            ->assertJsonPath('data.0.has_photo', true)->assertJsonMissingPath('data.0.photo_path');
        $this->getJson('/api/students?has_photo=0&per_page=1&page=2')->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.has_photo', false);
        $this->getJson('/api/students?has_photo=0&search=Luis&status=activo')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.student_code', 'A2600002');
        $this->getJson('/api/students?has_photo=1&search=Luis')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/students?has_photo=invalid')->assertUnprocessable()->assertJsonValidationErrors('has_photo');
    }
}
