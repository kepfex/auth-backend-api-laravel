<?php

namespace App\Services\Imports;

use App\Enums\InstitutionalCodeType;
use App\Services\InstitutionalCodeService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class FamilyImport
{
    private array $counts = [];

    private array $errors = [];

    public function __construct(private InstitutionalCodeService $codes) {}

    /** Debe ejecutarse dentro de la transacción del lote. */
    public function write(int $batchId): array
    {
        $this->errors = [];
        $this->counts = ['people_created' => 0, 'people_reused' => 0, 'students_created' => 0, 'students_reused' => 0,
            'guardians_created' => 0, 'guardians_reused' => 0, 'links_created' => 0, 'links_reused' => 0, 'qr_created' => 0];
        foreach (['Estudiantes', 'Apoderados', 'Vinculaciones'] as $sheet) {
            DB::table('import_rows')->where('import_batch_id', $batchId)->where('sheet', $sheet)
                ->select('id', 'encrypted_payload')->chunkById(100, function (Collection $rows) use ($sheet) {
                    $values = $rows->mapWithKeys(fn ($r) => [$r->id => json_decode(Crypt::decryptString($r->encrypted_payload), true, 512, JSON_THROW_ON_ERROR)])->all();
                    if ($sheet === 'Vinculaciones') {
                        $this->links($values);
                    } else {
                        $this->profiles($values, $sheet === 'Estudiantes');
                    }
                });
            if ($this->errors) {
                throw ValidationException::withMessages($this->errors);
            }
        }

        return $this->counts;
    }

    private function key(array $row, int $offset = 0): string
    {
        return $row[$offset].':'.mb_strtoupper($row[$offset + 1]);
    }

    private function people(array $numbers): Collection
    {
        return DB::table('persons')->whereIn('document_number', array_unique($numbers))->orderBy('id')
            ->lockForUpdate()->get()->keyBy(fn ($p) => $p->document_type.':'.mb_strtoupper($p->document_number));
    }

    private function matches(object $p, array $v): bool
    {
        foreach (['first_names', 'paternal_surname', 'maternal_surname', 'sex', 'birth_date', 'phone', 'email', 'address'] as $i => $field) {
            $old = Str::squish((string) $p->$field);
            $new = Str::squish($v[$i + 2]);
            if ($new !== '' && $old !== '' && mb_strtoupper($new) !== mb_strtoupper($old)) {
                return false;
            }
        }

        return true;
    }

    private function profiles(array $rows, bool $student): void
    {
        $numbers = array_column($rows, 1);
        $people = $this->people($numbers);
        $insert = [];
        $now = now();
        foreach ($rows as $id => $v) {
            $p = $people->get($this->key($v));
            if ($p) {
                if (! $p->is_active || $p->deleted_at || ! $this->matches($p, $v)) {
                    $this->errors[$id] = 'La persona está inactiva, eliminada o sus datos no coinciden. Revisa el documento y la ficha.';
                } else {
                    $this->counts['people_reused']++;
                }

                continue;
            }
            $insert[] = ['document_type' => $v[0], 'document_number' => $v[1], 'first_names' => $v[2],
                'paternal_surname' => $v[3], 'maternal_surname' => $v[4], 'sex' => $v[5] ?: null,
                'birth_date' => $v[6] ?: null, 'phone' => $v[7] !== '' ? $v[7] : null, 'email' => $v[8] ?: null,
                'address' => $v[9] !== '' ? $v[9] : null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now];
        }
        if ($insert) {
            foreach (array_chunk($insert, 50) as $chunk) {
                DB::table('persons')->insert($chunk);
            }
            $this->counts['people_created'] += count($insert);
            $people = $this->people($numbers);
        }
        $table = $student ? 'students' : 'guardians';
        $column = $student ? 'student_code' : 'guardian_code';
        $profiles = DB::table($table)->whereIn('person_id', $people->pluck('id'))->orderBy('id')->lockForUpdate()->get()->keyBy('person_id');
        $missing = [];
        foreach ($rows as $id => $v) {
            if (isset($this->errors[$id])) {
                continue;
            }
            $personId = $people->get($this->key($v))->id;
            $profile = $profiles->get($personId);
            if (! $profile) {
                $missing[] = $personId;
            } elseif ($student ? $profile->status !== 'activo' : (! $profile->is_active || $profile->deleted_at)) {
                $this->errors[$id] = 'El perfil existente no está habilitado. Revísalo antes de importar.';
            } else {
                $this->counts[$table.'_reused']++;
            }
        }
        if (! $missing) {
            return;
        }
        $codes = $this->codes->reserve($student ? InstitutionalCodeType::Student : InstitutionalCodeType::Guardian, count($missing));
        $new = [];
        foreach ($missing as $index => $personId) {
            $new[] = ['person_id' => $personId, $column => $codes[$index], 'created_at' => $now, 'updated_at' => $now]
                + ($student ? ['status' => 'activo'] : ['is_active' => true]);
        }
        DB::table($table)->insert($new);
        $this->counts[$table.'_created'] += count($new);
        if ($student) {
            $ids = DB::table('students')->whereIn('person_id', $missing)->pluck('id');
            DB::table('qr_cards')->insert($ids->map(fn ($id) => ['student_id' => $id, 'uuid' => (string) Str::uuid(),
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now])->all());
            $this->counts['qr_created'] += $ids->count();
        }
    }

    private function links(array $rows): void
    {
        $people = $this->people(array_merge(array_column($rows, 1), array_column($rows, 3)))
            ->filter(fn ($p) => $p->is_active && ! $p->deleted_at);
        $ids = $people->pluck('id');
        $students = DB::table('students')->whereIn('person_id', $ids)->where('status', 'activo')
            ->orderBy('id')->lockForUpdate()->pluck('id', 'person_id');
        $guardians = DB::table('guardians')->whereIn('person_id', $ids)->whereNull('deleted_at')->where('is_active', true)
            ->orderBy('id')->lockForUpdate()->pluck('id', 'person_id');
        $links = DB::table('student_guardians')->whereIn('student_id', $students->values())->lockForUpdate()->get();
        $existing = $links->keyBy(fn ($l) => $l->student_id.':'.$l->guardian_id);
        $primary = $links->where('is_primary', true)->pluck('guardian_id', 'student_id');
        $new = [];
        $now = now();
        foreach ($rows as $id => $v) {
            $s = $students->get($people->get($this->key($v))?->id);
            $g = $guardians->get($people->get($this->key($v, 2))?->id);
            if (! $s || ! $g) {
                $this->errors[$id] = ! $s ? 'No se encontró un estudiante activo.' : 'No se encontró un apoderado activo.';

                continue;
            }
            $old = $existing->get($s.':'.$g);
            $main = $v[5] === 'Sí';
            $notify = $v[6] === 'Sí';
            if ($main && $primary->has($s) && $primary->get($s) != $g) {
                $this->errors[$id] = 'El estudiante ya tiene otro apoderado principal.';
            } elseif ($old) {
                if ($old->relationship !== $v[4] || (bool) $old->is_primary !== $main || (bool) $old->receives_notifications !== $notify) {
                    $this->errors[$id] = 'El vínculo ya existe con otros datos. Revisa parentesco, principal y notificaciones.';
                } else {
                    $this->counts['links_reused']++;
                }
            } else {
                $new[] = ['student_id' => $s, 'guardian_id' => $g, 'relationship' => $v[4], 'is_primary' => $main,
                    'receives_notifications' => $notify, 'created_at' => $now, 'updated_at' => $now];
                if ($main) {
                    $primary->put($s, $g);
                }
            }
        }
        if ($new) {
            DB::table('student_guardians')->insert($new);
        }
        $this->counts['links_created'] += count($new);
    }
}
