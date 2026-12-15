<?php

namespace App\Services\Enrollment;

use App\Enums\EnrollmentStatus;
use App\Models\Enrollment;
use App\Models\GradeSection;
use App\Models\Student;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EnrollmentService
{
    private const DUPLICATE = 'El estudiante ya cuenta con una matrícula para el año académico seleccionado.';

    // La capacidad es referencial en todos los flujos. No se reservan ni descuentan vacantes.
    public function classroomErrors(?GradeSection $room, int $year): array
    {
        if (! $room) {
            return ['grade_section_id' => ['El aula seleccionada no existe.']];
        }
        $errors = [];
        if ((int) $room->academic_year_id !== $year) {
            $errors['grade_section_id'][] = 'El aula seleccionada no pertenece al año académico indicado.';
        }
        if (! $room->is_active) {
            $errors['grade_section_id'][] = 'El aula seleccionada no se encuentra activa.';
        }

        return $errors;
    }

    // Permite validar precargas por lotes sin ejecutar consultas por cada estudiante.
    public function creationErrors(?Student $student, ?GradeSection $room, int $year, bool $alreadyEnrolled): array
    {
        return $this->classroomErrors($room, $year) + $this->studentErrors($student, $alreadyEnrolled);
    }

    public function studentErrors(?Student $student, bool $alreadyEnrolled): array
    {
        $errors = [];
        if (! $student) {
            $errors['student_id'][] = 'El estudiante seleccionado no existe.';
        } elseif ($student->status !== 'activo') {
            $errors['student_id'][] = 'El estudiante no se encuentra habilitado para una nueva matrícula.';
        }
        if ($alreadyEnrolled) {
            $errors['student_id'][] = self::DUPLICATE;
        }

        return $errors;
    }

    /** Recibe campos validados y vuelve a comprobar el estado al escribir. */
    public function create(array $data): Enrollment
    {
        try {
            return DB::transaction(function () use ($data) {
                $student = Student::query()->lockForUpdate()->find($data['student_id']);
                $room = GradeSection::query()->sharedLock()->find($data['grade_section_id']);
                $year = (int) $data['academic_year_id'];
                $exists = Enrollment::query()->where('student_id', $data['student_id'])
                    ->where('academic_year_id', $year)->exists();
                $errors = $this->creationErrors($student, $room, $year, $exists);
                if ($errors) {
                    throw ValidationException::withMessages($errors);
                }
                $data['status'] ??= EnrollmentStatus::Enrolled->value;

                return Enrollment::create($data);
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'enrollments_student_year_unique')
                && ! str_contains($e->getMessage(), 'enrollments.student_id, enrollments.academic_year_id')) {
                throw $e;
            }
            throw ValidationException::withMessages(['student_id' => self::DUPLICATE]);
        }
    }

    public function update(Enrollment $enrollment, array $data): Enrollment
    {
        unset($data['student_id'], $data['academic_year_id']);

        return DB::transaction(function () use ($enrollment, $data) {
            $current = Enrollment::query()->lockForUpdate()->findOrFail($enrollment->id);
            $room = GradeSection::query()->sharedLock()->find($data['grade_section_id'] ?? $current->grade_section_id);
            $errors = $this->classroomErrors($room, $current->academic_year_id);
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
            $current->update($data);

            return $current;
        }, 3);
    }
}
