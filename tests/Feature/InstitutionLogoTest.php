<?php

namespace Tests\Feature;

use App\Models\InstitutionSetting;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InstitutionLogoTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/institution-settings/logo';

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAFCAYAAAB4ka1VAAAADElEQVR42mNgGAIAAAClAAFzzAtHAAAAAElFTkSuQmCC';

    private const JPG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAAFAAQDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAj/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFAEBAAAAAAAAAAAAAAAAAAAAAP/EABQRAQAAAAAAAAAAAAAAAAAAAAD/2gAMAwEAAhEDEQA/AJ/AB//Z';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(RolePermissionSeeder::class);
    }

    private function admin(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('administrador'), 'api');
    }

    private function upload(string $image = self::PNG)
    {
        return $this->postJson(self::API, ['logo' => UploadedFile::fake()->createWithContent($image === self::JPG ? 'logo.jpg' : 'logo.png', base64_decode($image))]);
    }

    public function test_replace_delete_and_reject_stale_version(): void
    {
        $this->admin();
        $this->putJson('/api/institution-settings', ['name' => 'Colegio de prueba', 'abbreviation' => 'acp'])->assertCreated();
        $this->getJson(self::API)->assertNotFound();
        $version = $this->upload()->assertOk()->assertJsonMissingPath('data.logo_path')->json('data.logo_version');
        $this->assertNotEmpty($version);
        $old = InstitutionSetting::first()->logo_path;
        $this->getJson(self::API.'?v='.$version)->assertOk()->assertHeader('Content-Type', 'image/png')->assertContent(base64_decode(self::PNG));
        $this->getJson('/api/institution-settings')->assertJsonPath('data.logo_version', $version);
        $second = $this->upload(self::JPG)->assertOk()->json('data.logo_version');
        $this->assertNotSame($version, $second);
        Storage::disk('local')->assertMissing($old);
        $this->getJson(self::API.'?v='.$version)->assertStatus(409);
        $this->getJson(self::API)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->deleteJson(self::API)->assertOk()->assertJsonPath('data.logo_version', null);
        $this->getJson(self::API)->assertNotFound();
        $this->assertEmpty(Storage::disk('local')->allFiles());
    }

    public function test_only_authorized_users_can_change_logo(): void
    {
        $this->getJson(self::API)->assertUnauthorized();
        $this->actingAs(User::factory()->create(), 'api');
        $this->getJson(self::API)->assertForbidden();
        $this->upload()->assertForbidden();
        $this->deleteJson(self::API)->assertForbidden();
    }

    public function test_invalid_images_leave_previous_logo_intact(): void
    {
        $this->admin();
        InstitutionSetting::create(['name' => 'Colegio', 'abbreviation' => 'acp']);
        $v = $this->upload()->assertOk()->json('data.logo_version');
        $this->upload(base64_encode('<svg/>'))->assertUnprocessable();
        $this->upload('iVBORw0KGgoAAAANSUhEUgAAAgEAAAAFCAYAAADc6D9eAAAAIElEQVR42u3BAQ0AAADCoPdPbQ8HFAAAAAAAAAAAAHBjKBkAAe7VyzMAAAAASUVORK5CYII=')->assertUnprocessable();
        $this->postJson(self::API, ['logo' => UploadedFile::fake()->create('large.jpg', 1600, 'image/jpeg')])->assertUnprocessable();
        $this->assertSame($v, InstitutionSetting::first()->logoVersion());
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_missing_institution_leaves_no_files(): void
    {
        $this->admin();
        $this->upload()->assertStatus(409);
        $this->assertEmpty(Storage::disk('local')->allFiles());
    }
}
