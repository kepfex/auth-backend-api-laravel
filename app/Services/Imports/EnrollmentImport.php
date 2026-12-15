<?php

namespace App\Services\Imports;

use App\Enums\EnrollmentStatus;
use App\Models\GradeSection;
use App\Models\Student;
use App\Services\Enrollment\EnrollmentService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EnrollmentImport
{
    public function __construct(private EnrollmentService $rules) {}

    // El job mantiene una única transacción durante toda la confirmación.
    public function write(int $batchId): array
    {
        $lock = fn ($q) => $q->sharedLock();
        $rooms = GradeSection::where('is_active', true)->sharedLock()
            ->with(['academicYear' => $lock, 'grade' => $lock, 'grade.educationalLevel' => $lock, 'section' => $lock])
            ->get()->groupBy(fn ($r) => json_encode([$r->academicYear->name, $r->grade->educationalLevel->name, $r->grade->name, $r->section->name, $r->shift]));
        $counts = ['created' => 0, 'reused' => 0];
        $errors = [];
        $now = now();
        DB::table('import_rows')->where('import_batch_id', $batchId)->where('sheet', 'Matriculas')
            ->select('id', 'encrypted_payload')->chunkById(100, function (Collection $rows) use ($rooms, &$counts, &$errors, $now) {
                $data = $rows->mapWithKeys(fn ($r) => [$r->id => json_decode(Crypt::decryptString($r->encrypted_payload), true, 512, JSON_THROW_ON_ERROR)]);
                $students = Student::join('persons', 'persons.id', '=', 'students.person_id')
                    ->whereIn('persons.document_number', $data->pluck(1)->unique())
                    ->whereNull('persons.deleted_at')->where('persons.is_active', true)
                    ->select('students.*', 'persons.document_type', 'persons.document_number')
                    ->orderBy('students.id')->lockForUpdate()->get()
                    ->keyBy(fn ($s) => $s->document_type.':'.mb_strtoupper($s->document_number));
                $existing = DB::table('enrollments')->whereIn('student_id', $students->pluck('id'))
                    ->lockForUpdate()->get()->keyBy(fn ($e) => $e->student_id.':'.$e->academic_year_id);
                $insert = [];
                foreach ($data as $id => $v) {
                    $matches = $rooms->get(json_encode(array_slice($v, 2, 5)));
                    if ($matches?->count() !== 1) {
                        $errors[$id] = 'El aula ya no está activa o los datos no identifican un aula única.';

                        continue;
                    }
                    $room = $matches->first();
                    $student = $students->get($v[0].':'.mb_strtoupper($v[1]));
                    $issues = $this->rules->creationErrors($student, $room, $room->academic_year_id, false);
                    if ($issues) {
                        $errors[$id] = array_merge(...array_values($issues));

                        continue;
                    }
                    $old = $existing->get($student->id.':'.$room->academic_year_id);
                    if ($old) {
                        if ($old->status !== EnrollmentStatus::Enrolled->value || $old->grade_section_id != $room->id || $old->enrollment_date !== $v[7]) {
                            $errors[$id] = 'Existe otra matrícula para este año. Revisa aula, fecha y estado en la ficha del estudiante.';
                        } else {
                            $counts['reused']++;
                        }

                        continue;
                    }
                    $insert[] = ['student_id' => $student->id, 'academic_year_id' => $room->academic_year_id, 'grade_section_id' => $room->id,
                        'enrollment_date' => $v[7], 'status' => EnrollmentStatus::Enrolled->value, 'created_at' => $now, 'updated_at' => $now];
                }
                if ($insert && ! $errors) {
                    DB::table('enrollments')->insert($insert);
                    $counts['created'] += count($insert);
                }
            });
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $counts;
    }
}
