<?php

namespace Tests\Feature;

use App\Jobs\ConfirmEnrollmentImport;
use App\Jobs\ConfirmFamilyImport;
use App\Jobs\ValidateSchoolImport;
use App\Models\Person;
use App\Models\User;
use App\Services\Imports\SchoolTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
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

    public function test_father_is_available_in_catalog_and_both_excel_dropdowns(): void
    {
        $this->login();
        $this->getJson('/api/catalogs/guardian-relationships')->assertOk()
            ->assertJsonFragment(['value' => 'padre', 'label' => 'Padre']);
        $values = \App\Enums\GuardianRelationship::values();
        $this->assertContains('padre', $values);
        foreach (['links' => 1, 'integral' => 3] as $type => $index) {
            $this->file([], $type, function (ZipArchive $zip) use ($index, $values) {
                $xml = $zip->getFromName("xl/worksheets/sheet{$index}.xml");
                $this->assertStringContainsString('Parentesco (E)  ·  '.implode(', ', $values), $xml);
                $this->assertStringContainsString('sqref="E5:E5004"><formula1>"'.implode(',', $values).'"</formula1>', $xml);
            });
        }
    }

    public function test_links_import_accepts_father_with_mixed_case_and_keeps_one_link(): void
    {
        $this->login();
        foreach (['students' => '00000001', 'guardians' => '00000003'] as $type => $doc) {
            $file = $this->file([[['DNI', $doc, 'José', 'Ejemplo', 'Prueba']]], $type);
            $this->confirm($this->upload($file, $type))->assertJsonPath('data.status', 'completed');
        }
        foreach (['Padre', 'PADRE', 'padre', 'desconocido'] as $value) {
            $file = $this->file([[['DNI', '00000001', 'DNI', '00000003', $value, 'Sí', 'Sí']]], 'links');
            $key = $this->upload($file, 'links');
            if ($value === 'desconocido') {
                $this->getJson(self::API.$key)->assertJsonPath('data.status', 'needs_review');
            } else {
                $this->confirm($key)->assertJsonPath('data.status', 'completed');
            }
        }
        $this->assertDatabaseCount('student_guardians', 1);
        $this->assertDatabaseHas('student_guardians', ['relationship' => 'padre']);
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
        $this->getJson(self::API.$key)->assertJsonPath('data.summary.invalid', 1)->assertJsonPath('data.issues.data.0.row_number', 6);
    }

    private function familyFile(): UploadedFile
    {
        return $this->file([
            [['DNI', '00000001', 'Lucía', 'Ejemplo', 'Prueba'], ['DNI', '00000002', 'Mateo', 'Ejemplo', 'Prueba']],
            [['DNI', '00000003', 'José', 'Ejemplo', 'Familia']],
            [['DNI', '00000001', 'DNI', '00000003', 'padre', 'Sí', 'Sí'], ['DNI', '00000002', 'DNI', '00000003', 'padre', 'Sí', 'No']],
            [['DNI', '00000001', '2026', 'Secundaria', 'Primero', 'B', 'mañana', '2026-03-10'], ['DNI', '00000002', '2026', 'Secundaria', 'Primero', 'B', 'mañana', '2026-03-10']],
        ], 'integral');
    }

    private function confirm(string $key): TestResponse
    {
        return $this->postJson(self::API.$key.'/confirm-family', ['confirm' => true]);
    }

    public function test_family_import_creates_two_siblings_one_guardian_and_no_enrollments_or_logins(): void
    {
        $this->login();
        $users = User::count();
        $key = $this->upload($this->familyFile(), 'integral');
        $this->confirm($key)->assertOk()->assertJsonPath('data.status', 'families_imported');
        $this->getJson(self::API.$key)->assertJsonPath('data.summary.family.people_created', 3)
            ->assertJsonPath('data.summary.family.students_created', 2)->assertJsonPath('data.summary.family.guardians_created', 1)
            ->assertJsonPath('data.summary.family.links_created', 2)->assertJsonPath('data.summary.pending_enrollments', 2);
        $this->assertDatabaseCount('student_guardians', 2);
        $this->assertSame(1, DB::table('student_guardians')->distinct()->count('guardian_id'));
        $this->assertSame(1, DB::table('student_guardians')->where('receives_notifications', true)->count());
        $this->assertSame(2, DB::table('import_rows')->whereNotNull('encrypted_payload')->count());
        $this->assertDatabaseCount('users', $users);
        $this->assertDatabaseCount('enrollments', 0);
        $this->assertDatabaseHas('persons', ['document_number' => '00000001']);
        $this->assertDatabaseHas('students', ['student_code' => 'A'.now()->format('y').'00002']);
        $this->assertDatabaseHas('guardians', ['guardian_code' => 'P'.now()->format('y').'00001']);
        $cards = DB::table('qr_cards')->orderBy('id')->pluck('uuid')->all();
        $this->assertCount(2, array_unique($cards));
        $this->confirm($key)->assertOk();
        $other = $this->upload($this->familyFile(), 'integral');
        $this->confirm($other)->assertOk();
        $this->getJson(self::API.$other)->assertJsonPath('data.summary.family.students_reused', 2)
            ->assertJsonPath('data.summary.family.links_reused', 2)->assertJsonPath('data.summary.family.guardians_reused', 1);
        $this->assertSame($cards, DB::table('qr_cards')->orderBy('id')->pluck('uuid')->all());
        $this->assertDatabaseCount('guardians', 1);
        $this->assertDatabaseCount('student_guardians', 2);
    }

    public function test_family_import_adds_profile_to_existing_person_without_modifying_contact(): void
    {
        $this->login();
        $p = Person::create(['document_type' => 'DNI', 'document_number' => '00001234', 'first_names' => 'Ana', 'paternal_surname' => 'Díaz', 'maternal_surname' => 'Gil', 'phone' => '999999999']);
        $key = $this->upload($this->file([[['DNI', '00001234', 'ANA', 'Díaz', 'Gil']]]));
        $this->confirm($key)->assertJsonPath('data.status', 'completed');
        $this->assertDatabaseHas('students', ['person_id' => $p->id]);
        $this->assertSame('999999999', $p->fresh()->phone);
        $this->assertSame('Ana', $p->fresh()->first_names);
        $other = $this->upload($this->file([[['DNI', '00001234', 'Rosa', 'Díaz', 'Gil']]], 'guardians'), 'guardians');
        $this->confirm($other)->assertJsonPath('data.status', 'needs_review');
        $this->assertDatabaseCount('guardians', 0);
    }

    public function test_family_import_reverts_all_changes_and_codes_on_broken_link(): void
    {
        $this->login();
        $before = DB::table('institutional_code_sequences')->get()->toJson();
        $key = $this->upload($this->file([
            [['DNI', '00000001', 'Ana', 'Paz', 'Gil']],
            [['DNI', '00000003', 'José', 'Gil', 'Paz']],
            [['DNI', '00000001', 'DNI', '00000004', 'padre', 'Sí', 'Sí']],
        ], 'integral'), 'integral');
        $this->confirm($key)->assertJsonPath('data.status', 'needs_review');
        $this->getJson(self::API.$key)->assertJsonPath('data.issues.data.0.sheet', 'Vinculaciones')->assertJsonPath('data.issues.data.0.row_number', 5);
        foreach (['students', 'guardians', 'student_guardians', 'qr_cards'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseMissing('persons', ['document_number' => '00000001']);
        $this->assertSame($before, DB::table('institutional_code_sequences')->get()->toJson());
    }

    public function test_family_import_protects_primary_and_existing_link_preferences(): void
    {
        $this->login();
        $this->confirm($this->upload($this->familyFile(), 'integral'))->assertOk();
        $this->confirm($this->upload($this->file([[['DNI', '00000004', 'Ana', 'Paz', 'Gil']]], 'guardians'), 'guardians'))->assertJsonPath('data.status', 'completed');
        foreach (['00000003', '00000004'] as $number) {
            $key = $this->upload($this->file([[['DNI', '00000001', 'DNI', $number, 'madre', 'Sí', 'No']]], 'links'), 'links');
            $this->confirm($key)->assertJsonPath('data.status', 'needs_review');
        }
        $this->assertDatabaseCount('student_guardians', 2);
        $this->assertDatabaseHas('student_guardians', ['relationship' => 'padre', 'is_primary' => true, 'receives_notifications' => true]);
        $key = $this->upload($this->file([[['DNI', '00000001', 'DNI', '00000004', 'madre', 'No', 'Sí']]], 'links'), 'links');
        $this->confirm($key)->assertJsonPath('data.status', 'completed');
        $this->assertDatabaseCount('student_guardians', 3);
    }

    public function test_family_import_requires_owner_confirmation_valid_rows_and_current_permissions(): void
    {
        $owner = $this->login();
        $key = $this->upload($this->familyFile(), 'integral');
        $this->postJson(self::API.$key.'/confirm-family')->assertUnprocessable();
        $this->login('administrador');
        $this->confirm($key)->assertNotFound();
        $this->actingAs($owner, 'api');
        $invalid = $this->upload($this->file([[['DNI', '12', 'Ana', 'Paz', 'Gil']]]));
        $this->confirm($invalid)->assertStatus(409);
        Queue::fake();
        $this->confirm($key)->assertStatus(202);
        $this->confirm($key)->assertStatus(202);
        Queue::assertPushed(ConfirmFamilyImport::class, 1);
        Role::findByName('secretaria', 'api')->revokePermissionTo('apoderados.importar');
        $id = DB::table('import_batches')->where('request_key', $key)->value('id');
        app()->call([new ConfirmFamilyImport($id), 'handle']);
        $this->assertDatabaseHas('import_batches', ['id' => $id, 'status' => 'failed']);
        $this->assertDatabaseCount('students', 0);
    }

    public function test_family_import_rejects_expired_or_enrollment_only_batch(): void
    {
        $this->login();
        $key = $this->upload($this->file([[['DNI', '00000001', '2026', 'Secundaria', 'Primero', 'B', 'mañana', '2026-03-10']]], 'enrollments'), 'enrollments');
        $this->confirm($key)->assertUnprocessable();
        $key = $this->upload($this->familyFile(), 'integral');
        $this->travel(25)->hours();
        $this->confirm($key)->assertStatus(410);
    }

    public function test_family_import_crosses_blocks_and_respects_historical_sequence(): void
    {
        $this->login();
        $p = Person::create(['document_type' => 'DNI', 'document_number' => '98765000', 'first_names' => 'Iris', 'paternal_surname' => 'Ríos', 'maternal_surname' => 'Díaz']);
        $prefix = 'A'.now()->format('y');
        $p->student()->create(['student_code' => $prefix.'00120']);
        $rows = [];
        for ($i = 1; $i <= 205; $i++) {
            $rows[] = ['DNI', sprintf('%08d', $i), 'Ana', 'Paz', 'Gil'];
        }
        $this->confirm($this->upload($this->file([$rows])))->assertJsonPath('data.status', 'completed');
        $this->assertDatabaseHas('students', ['student_code' => $prefix.'00325']);
        $this->assertDatabaseCount('qr_cards', 205);
    }

    private function enroll(string $key): TestResponse
    {
        return $this->postJson(self::API.$key.'/confirm-enrollments', ['confirm' => true]);
    }

    private function enrollmentRow(string $doc = '00000001', string $date = '2026-03-10'): array
    {
        return ['DNI', $doc, '2026', 'Secundaria', 'Primero', 'B', 'mañana', $date];
    }

    private function enrollmentUpload(array $rows): string
    {
        return $this->upload($this->file([$rows], 'enrollments'), 'enrollments');
    }

    public function test_excel_enrollment_integral_requires_families_and_allows_over_capacity(): void
    {
        $this->login();
        $key = $this->upload($this->familyFile(), 'integral');
        $this->enroll($key)->assertStatus(409);
        $this->confirm($key)->assertOk();
        DB::table('grade_sections')->update(['capacity' => 1]);
        $this->enroll($key)->assertJsonPath('data.status', 'completed');
        $this->getJson(self::API.$key)->assertJsonPath('data.summary.enrollments.created', 2)
            ->assertJsonPath('data.summary.pending_enrollments', 0)->assertJsonPath('data.summary.family.links_created', 2);
        $this->enroll($key)->assertOk();
        $this->assertDatabaseCount('enrollments', 2);
        $this->assertSame(1, DB::table('enrollments')->distinct()->count('grade_section_id'));
        $this->assertSame(0, DB::table('import_rows')->whereNotNull('encrypted_payload')->count());
        $repeat = $this->enrollmentUpload([$this->enrollmentRow(), $this->enrollmentRow('00000002')]);
        $this->enroll($repeat)->assertOk();
        $this->getJson(self::API.$repeat)->assertJsonPath('data.summary.enrollments.created', 0)->assertJsonPath('data.summary.enrollments.reused', 2);
        $this->assertDatabaseCount('enrollments', 2);
    }

    public function test_excel_enrollment_rechecks_room_after_family_confirmation(): void
    {
        $this->login();
        $key = $this->upload($this->familyFile(), 'integral');
        $this->confirm($key)->assertOk();
        DB::table('grade_sections')->update(['is_active' => false]);
        $this->enroll($key)->assertJsonPath('data.status', 'needs_review');
        $this->getJson(self::API.$key)->assertJsonPath('data.issues.data.0.sheet', 'Matriculas')->assertJsonPath('data.summary.invalid', 2);
        $this->assertDatabaseCount('enrollments', 0);
        $this->assertDatabaseCount('qr_cards', 2);
    }

    public function test_excel_enrollment_rolls_back_first_block_for_unknown_student_on_row_105(): void
    {
        $this->login();
        $students = $rows = [];
        foreach (range(1, 101) as $i) {
            $doc = sprintf('%08d', $i);
            $rows[] = $this->enrollmentRow($doc);
            if ($i <= 100) {
                $students[] = ['DNI', $doc, 'Ana', 'Gil', 'Paz'];
            }
        }
        $this->confirm($this->upload($this->file([$students])))->assertOk();
        $key = $this->enrollmentUpload($rows);
        $this->enroll($key)->assertJsonPath('data.status', 'needs_review');
        $this->getJson(self::API.$key)->assertJsonPath('data.issues.data.0.row_number', 105);
        $this->assertDatabaseCount('enrollments', 0);
        $this->assertDatabaseCount('students', 100);
    }

    public function test_excel_enrollment_never_updates_date_room_or_withdrawal(): void
    {
        $this->login();
        $this->confirm($this->upload($this->familyFile(), 'integral'))->assertOk();
        $this->enroll($this->enrollmentUpload([$this->enrollmentRow()]))->assertJsonPath('data.status', 'completed');
        $changed = $this->enrollmentRow();
        $changed[5] = 'A';
        foreach ([$changed, $this->enrollmentRow('00000001', '2026-03-11')] as $row) {
            $this->enroll($this->enrollmentUpload([$row]))->assertJsonPath('data.status', 'needs_review');
        }
        DB::table('enrollments')->update(['status' => 'retirado']);
        $this->enroll($this->enrollmentUpload([$this->enrollmentRow()]))->assertJsonPath('data.status', 'needs_review');
        $this->assertDatabaseHas('enrollments', ['status' => 'retirado', 'enrollment_date' => '2026-03-10']);
        $this->assertDatabaseCount('enrollments', 1);
    }

    public function test_excel_enrollment_requires_owner_confirmation_valid_type_and_unexpired_batch(): void
    {
        $owner = $this->login();
        $key = $this->enrollmentUpload([$this->enrollmentRow()]);
        $this->postJson(self::API.$key.'/confirm-enrollments')->assertStatus(422);
        $this->login();
        $this->enroll($key)->assertNotFound();
        $this->actingAs($owner, 'api');
        DB::table('import_batches')->update(['purge_at' => now()->subMinute()]);
        $this->enroll($key)->assertStatus(410);
        $this->enroll($this->upload($this->file([[['DNI', '00000001', 'Ana', 'Paz', 'Gil']]])))->assertStatus(422);
    }

    public function test_excel_enrollment_rechecks_permissions_and_queues_once(): void
    {
        $this->login();
        $key = $this->upload($this->familyFile(), 'integral');
        $this->confirm($key)->assertOk();
        Queue::fake();
        $this->enroll($key)->assertStatus(202);
        $this->enroll($key)->assertStatus(202);
        Queue::assertPushed(ConfirmEnrollmentImport::class, 1);
        Role::findByName('secretaria', 'api')->revokePermissionTo('matriculas.importar');
        $id = DB::table('import_batches')->value('id');
        app()->call([new ConfirmEnrollmentImport($id), 'handle']);
        $this->assertDatabaseHas('import_batches',['id' => $id, 'status' => 'failed']);
        $this->assertDatabaseCount('enrollments',0);
    }
}
