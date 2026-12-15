<?php

namespace Tests\Feature;

use App\Jobs\ValidateSchoolImport;
use App\Models\User;
use App\Services\Imports\SchoolTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use ZipArchive;

class SchoolImportTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/school-imports/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Storage::fake('local');
    }

    private function login(string $role = 'secretaria'): User
    {
        $user = User::factory()->create()->assignRole($role);
        $this->actingAs($user, 'api');

        return $user;
    }

    private function file(array $rows = [], string $type = 'students', ?callable $edit = null): UploadedFile
    {
        $tmp = tempnam(sys_get_temp_dir(), 'test-sheet');
        try {
            file_put_contents($tmp, app(SchoolTemplate::class)->generate($type));
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($tmp));
            foreach ($rows as $index => $sheet) {
                $path = 'xl/worksheets/sheet'.($index + 1).'.xml';
                $xml = $zip->getFromName($path);
                $data = '';
                foreach ($sheet as $k => $values) {
                    $n = 5 + $k;
                    $data .= '<row r="'.$n.'">';
                    foreach ($values as $i => $value) {
                        $ref = chr(65 + $i).$n;
                        $data .= '<c r="'.$ref.'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_XML1).'</t></is></c>';
                    }
                    $data .= '</row>';
                }
                $zip->addFromString($path, str_replace('</sheetData>', $data.'</sheetData>', $xml));
            }
            if ($edit) {
                $zip->close();
                $this->assertTrue($zip->open($tmp));
                $edit($zip);
            }
            $zip->close();

            return UploadedFile::fake()->createWithContent('datos.xlsx', file_get_contents($tmp));
        } finally {
            unlink($tmp);
        }
    }

    private function upload(UploadedFile $file, string $type = 'students'): string
    {
        return $this->postJson(self::API.$type, ['file' => $file])->assertStatus(202)->json('data.key');
    }

    public function test_templates_require_specific_permissions_and_text_format(): void
    {
        $path = self::API.'templates/';
        $this->getJson($path.'students')->assertUnauthorized();
        $this->login('direccion');
        $this->getJson($path.'students')->assertForbidden();
        $this->login();
        foreach (array_keys(SchoolTemplate::TYPES) as $type) {
            $body = $this->get($path.$type)->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')->getContent();
            $this->assertStringStartsWith('PK', $body);
        }
        $this->file([], edit: function ($zip) {
            $this->assertStringContainsString('numFmtId="49"', $zip->getFromName('xl/styles.xml'));
            $this->assertStringContainsString('sqref="A5:A5004"', $zip->getFromName('xl/worksheets/sheet1.xml'));
        });
        Role::findByName('secretaria', 'api')->revokePermissionTo('matriculas.importar');
        $this->login();
        $this->getJson($path.'integral')->assertForbidden();
        $this->getJson($path.'students')->assertOk();
        $this->getJson($path.'unknown')->assertNotFound();
    }

    public function test_integral_preserves_leading_zeroes_siblings_and_academic_records(): void
    {
        $this->login();
        $file = $this->file([
            [['DNI', '00000001', 'Lucía', 'Ríos', 'Díaz'], ['DNI', '00000002', 'José', 'Ríos', 'Díaz']],
            [['DNI', '00000003', 'Ana', 'Díaz', 'Paz']],
            [['DNI', '00000001', 'DNI', '00000003', 'madre', 'Sí', 'Sí'], ['DNI', '00000002', 'DNI', '00000003', 'madre', 'Sí', 'Sí']],
            [['DNI', '00000001', '2026', 'Secundaria', 'Primero', 'B', 'mañana', '2026-03-10'], ['DNI', '00000002', '2026', 'Secundaria', 'Primero', 'B', 'mañana', '2026-03-10']],
        ], 'integral');
        $key = $this->upload($file, 'integral');
        $this->getJson(self::API.$key)->assertOk()->assertJsonPath('data.status', 'ready')->assertJsonPath('data.summary.valid', 7)->assertDontSee('00000001');
        $row = DB::table('import_rows')->orderBy('id')->first();
        $this->assertStringNotContainsString('00000001', $row->encrypted_payload);
        $this->assertSame('00000001', json_decode(Crypt::decryptString($row->encrypted_payload))[1]);
        foreach (['students', 'guardians', 'enrollments', 'student_guardians'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertEmpty(Storage::disk('local')->allFiles());
    }

    public function test_duplicate_formula_and_bad_date_are_reported_by_row(): void
    {
        $this->login();
        $good = ['DNI', '00000001', 'José', 'Paz', 'Gil'];
        $key = $this->upload($this->file([[$good, $good, ['DNI', '456', 'Ana', 'Paz', 'Gil', 'F', '2010-02-31'], ['DNI', '00000004', 'ZZZ', 'Paz', 'Gil']]], edit: function ($zip) {
            $p = 'xl/worksheets/sheet1.xml';
            $zip->addFromString($p, str_replace('<is><t>ZZZ</t></is>', '<f>1+1</f><v>2</v>', $zip->getFromName($p)));
        }));
        $this->getJson(self::API.$key)->assertJsonPath('data.status', 'needs_review')->assertJsonPath('data.summary.invalid', 3)
            ->assertJsonPath('data.issues.data.0.row_number', 6)->assertJsonCount(2, 'data.issues.data.1.errors')
            ->assertJsonPath('data.issues.data.2.errors.0', 'C8 contiene una fórmula. Pega solo valores.');
    }

    public function test_only_owner_can_read_and_expired_rows_are_purged(): void
    {
        $this->login();
        $key = $this->upload($this->file([[['DNI', '00000001', 'Ana', 'Gil', 'Paz']]]));
        $this->login('administrador');
        $this->getJson(self::API.$key)->assertNotFound();
        $this->travel(25)->hours();
        $this->artisan('school-imports:purge')->assertExitCode(0);
        $this->assertDatabaseCount('import_batches', 0);
        $this->assertDatabaseCount('import_rows', 0);
    }

    public function test_invalid_missing_empty_or_modified_workbook_cannot_be_ready(): void
    {
        $this->login();
        $this->postJson(self::API.'students', ['file' => UploadedFile::fake()->createWithContent('bad.xlsx', 'not a zip')])->assertUnprocessable();
        $this->postJson(self::API.'students', [])->assertUnprocessable();
        foreach ([$this->file(), $this->file([], 'links'), $this->file([], edit: fn ($zip) => $zip->addFromString('xl/vbaProject.bin', 'x')),
            $this->file([], edit: function ($zip) {
                $p = 'xl/worksheets/sheet1.xml';
                $zip->addFromString($p, str_replace('Documento*', 'Incorrecto', $zip->getFromName($p)));
            })] as $file) {
            $key = $this->upload($file);
            $this->getJson(self::API.$key)->assertJsonPath('data.status', 'failed');
        }
        $this->assertDatabaseCount('import_rows', 0);
    }

    public function test_queued_job_only_stages_once_and_preserves_shared_text(): void
    {
        Queue::fake();
        $this->login();
        $key = $this->upload($this->file([[['DNI', '00001234', 'Ana', 'Gil', 'Paz']]], edit: function ($zip) {
            $zip->addFromString('xl/sharedStrings.xml', '<sst><si><t>00001234</t></si></sst>');
            $p = 'xl/worksheets/sheet1.xml';
            $zip->addFromString($p, str_replace('t="inlineStr"><is><t>00001234</t></is>', 't="s"><v>0</v>', $zip->getFromName($p)));
        }));
        Queue::assertPushedOn('imports', ValidateSchoolImport::class);
        $this->getJson(self::API.$key)->assertJsonPath('data.status', 'uploaded');
        $job = new ValidateSchoolImport(DB::table('import_batches')->value('id'));
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        $this->assertDatabaseCount('import_rows', 1);
        $this->getJson(self::API.$key)->assertJsonPath('data.status', 'ready');
    }

    public function test_large_file_is_chunked_and_excess_rows_leave_no_partial_results(): void
    {
        $this->login();
        $row = ['DNI', '00000001', 'Ana', 'Gil', 'Paz'];
        $key = $this->upload($this->file([array_fill(0, 205, $row)]));
        $this->getJson(self::API.$key.'?page=5')->assertJsonPath('data.processed', 205)->assertJsonCount(4, 'data.issues.data');
        $key = $this->upload($this->file([array_fill(0, 105, $row)], edit: function ($zip) {
            $p = 'xl/worksheets/sheet1.xml';
            $zip->addFromString($p, str_replace('</sheetData>', '<row r="5005"/></sheetData>', $zip->getFromName($p)));
        }));
        $this->getJson(self::API.$key)->assertJsonPath('data.status', 'failed');
        $this->assertDatabaseCount('import_rows', 205);
    }

    public function test_unknown_room_and_two_primary_guardians_need_review(): void
    {
        $this->login();
        $file = $this->file([[['DNI', '00000001', '2026', 'Secundaria', 'Primero', 'ZZ', 'mañana', '2026-03-01']]], 'enrollments');
        $key = $this->upload($file, 'enrollments');
        $this->getJson(self::API.$key)->assertJsonPath('data.status', 'needs_review')->assertJsonPath('data.issues.data.0.row_number', 5);
        $file = $this->file([[['DNI', '00000001', 'DNI', '00000002', 'padre', 'Sí', 'Sí'], ['DNI', '00000001', 'DNI', '00000003', 'madre', 'Sí', 'Sí']]], 'links');
        $key = $this->upload($file, 'links');
        $this->getJson(self::API.$key)->assertJsonPath('data.summary.invalid', 1)->assertJsonPath('data.issues.data.0.row_number',6);
    }
}
