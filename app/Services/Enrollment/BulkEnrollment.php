<?php

namespace App\Services\Enrollment;

use App\Enums\EnrollmentStatus;
use App\Models\Enrollment;
use App\Models\GradeSection;
use App\Models\Student;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BulkEnrollment
{
    public function __construct(private EnrollmentService $rules) {}

    public function create(array $input): int
    {
        $ids = array_map('intval', $input['student_ids']);
        $year = (int) $input['academic_year_id'];
        try {
            return DB::transaction(function () use ($input, $ids, $year) {
                $students = Student::whereIn('id', $ids)->whereHas('person')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $room = GradeSection::query()->sharedLock()->find($input['grade_section_id']);
                $errors = $this->rules->classroomErrors($room, $year);
                if ($errors) {
                    throw ValidationException::withMessages($errors);
                }
                $existing = Enrollment::where('academic_year_id', $year)->whereIn('student_id', $ids)->pluck('student_id')->flip();
                $now = now();
                $rows = [];
                foreach ($ids as $i => $id) {
                    $student = $students->get($id);
                    $issues = $this->rules->studentErrors($student, $existing->has($id));
                    if ($issues) {
                        $errors["student_ids.$i"] = ($student?->student_code ?? 'Estudiante').' · '.$issues['student_id'][0];

                        continue;
                    }
                    $rows[] = ['student_id' => $id, 'academic_year_id' => $year, 'grade_section_id' => $room->id,
                        'enrollment_date' => $input['enrollment_date'], 'status' => EnrollmentStatus::Enrolled->value,
                        'created_at' => $now, 'updated_at' => $now];
                }
                if ($errors) {
                    throw ValidationException::withMessages($errors);
                }
                foreach (array_chunk($rows, 100) as $chunk) {
                    Enrollment::insert($chunk);
                }

                return count($rows);
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'enrollments_student_year_unique') && ! str_contains($e->getMessage(), 'enrollments.student_id, enrollments.academic_year_id')) {
                throw $e;
            }
            throw ValidationException::withMessages(['student_ids' => 'Una matrícula cambió mientras confirmabas. Actualiza la lista y revisa el grupo.']);
        }
    }
}
