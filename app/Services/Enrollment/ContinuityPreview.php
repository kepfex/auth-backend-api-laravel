<?php

namespace App\Services\Enrollment;

use App\Enums\EnrollmentStatus;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\GradeSection;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ContinuityPreview
{
    public const DECISIONS = ['promote', 'repeat', 'not_continuing', 'pending', 'exclude'];

    public function __construct(private EnrollmentService $rules) {}

    public static function rules(): array
    {
        return [
            'source_grade_section_id' => 'required|integer|exists:grade_sections,id',
            'academic_year_id' => 'required|integer|exists:academic_years,id',
            'grade_section_id' => 'nullable|integer|min:1',
            'items' => 'sometimes|array|list',
            'items.*' => 'array:source_enrollment_id,decision,grade_section_id',
            'items.*.source_enrollment_id' => 'required|integer|min:1|distinct',
            'items.*.decision' => ['required', Rule::in(ContinuityPreview::DECISIONS)],
            'items.*.grade_section_id' => 'nullable|integer|min:1',
        ];
    }

    public function classrooms(array $filters): Collection
    {
        $query = GradeSection::query()->where('academic_year_id', $filters['academic_year_id'])
            ->with(['grade.educationalLevel', 'section'])
            ->withCount(['enrollments', 'enrollments as occupied' => fn ($q) => $q->where('status', EnrollmentStatus::Enrolled->value)]);
        if ($filters['mode'] === 'target') {
            $query->where('is_active', true);
        } else {
            // Las aulas históricas pueden haberse desactivado.
            $query->has('enrollments');
        }
        foreach (['grade_id', 'section_id', 'shift'] as $key) {
            if (isset($filters[$key])) {
                $query->where($key, $filters[$key]);
            }
        }
        if (isset($filters['educational_level_id'])) {
            $query->whereHas('grade', fn ($q) => $q->where('educational_level_id', $filters['educational_level_id']));
        }

        return $query->get()->sortBy(fn ($room) => [$room->grade->educationalLevel->order, $room->grade->order, $room->section->name, $room->shift])
            ->values()->map(fn ($room) => $this->describe($room) + [
                'enrollments_count' => $room->enrollments_count, 'occupied' => $room->occupied,
                'over_capacity' => $room->occupied > $room->capacity,
            ]);
    }

    private function describe(GradeSection $room): array
    {
        return ['id' => $room->id, 'academic_year_id' => $room->academic_year_id,
            'educational_level_id' => $room->grade->educational_level_id, 'level' => $room->grade->educationalLevel->name,
            'grade_id' => $room->grade_id, 'grade' => $room->grade->name,
            'section_id' => $room->section_id, 'section' => $room->section->name,
            'shift' => $room->shift, 'is_active' => $room->is_active, 'capacity' => $room->capacity];
    }

    private function nextGrade(Grade $grade): ?Grade
    {
        $next = Grade::where('educational_level_id', $grade->educational_level_id)
            ->where('order', $grade->order + 1)->first();
        if ($next) {
            return $next;
        }
        $code = match ($grade->code) {
            'INI-05' => 'PRI-01','PRI-06' => 'SEC-01',default => null,
        };

        return $code ? Grade::where('code', $code)->first() : null;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    public function build(array $data): array
    {
        $source = GradeSection::with(['academicYear', 'grade.educationalLevel', 'section'])->findOrFail($data['source_grade_section_id']);
        $year = AcademicYear::findOrFail($data['academic_year_id']);
        if ((int) $year->name <= (int) $source->academicYear->name) {
            $this->fail('academic_year_id', 'El año de destino debe ser posterior al de origen.');
        }
        $next = $this->nextGrade($source->grade);
        $rooms = $this->classrooms(['academic_year_id' => $year->id, 'mode' => 'target'])->keyBy('id');
        $same = fn ($r) => $r['section_id'] === $source->section_id && $r['shift'] === $source->shift;
        $suggested = $rooms->first(fn ($r) => $r['grade_id'] === $next?->id && $same($r));
        $repeat = $rooms->first(fn ($r) => $r['grade_id'] === $source->grade_id && $same($r));
        $default = (int) ($data['grade_section_id'] ?? $suggested['id'] ?? 0);
        if ($default && ($rooms->get($default)['grade_id'] ?? 0) !== $next?->id) {
            $this->fail('grade_section_id', 'Selecciona un aula activa del grado siguiente en el año de destino.');
        }

        $roster = $source->enrollments()->where('academic_year_id', $source->academic_year_id)
            ->with(['student:id,person_id,student_code,status', 'student.person:id,first_names,paternal_surname,maternal_surname'])
            ->get()->keyBy('id');
        $existing = Enrollment::where('academic_year_id', $year->id)->whereIn('student_id', $roster->pluck('student_id'))
            ->get(['student_id', 'grade_section_id', 'status'])->keyBy('student_id');
        $choices = [];
        foreach ($data['items'] ?? [] as $i => $item) {
            $id = (int) $item['source_enrollment_id'];
            if (! $roster->has($id) || isset($choices[$id])) {
                $this->fail("items.$i.source_enrollment_id", 'Selecciona una sola vez una matrícula del aula de origen.');
            }
            $choices[$id] = $item + ['index' => $i];
        }

        $rows = [];
        $counts = [];
        foreach ($roster as $id => $enrollment) {
            $student = $enrollment->student;
            $person = $student->person;
            $prior = $existing->get($student->id);
            $choice = $choices[$id] ?? null;
            $completed = $enrollment->status === EnrollmentStatus::Completed;
            $left = in_array($enrollment->status, [EnrollmentStatus::Transferred, EnrollmentStatus::Withdrawn], true);
            $graduating = $source->grade->code === 'SEC-05';
            $blocked = ! $person || (bool) $this->rules->studentErrors($student, $prior !== null);
            $flags = [];
            if ($prior) {
                $flags[] = 'already_enrolled';
            }
            if (! $person) {
                $flags[] = 'missing_person';
            }
            if ($student->status !== 'activo') {
                $flags[] = 'student_'.$student->status;
            }
            if (! $completed) {
                $flags[] = $left ? $enrollment->status->value : 'unfinished';
            }
            if ($graduating) {
                $flags[] = 'possible_graduate';
            }
            if (! $next && ! $graduating) {
                $flags[] = 'missing_next_grade';
            }
            $decision = $choice['decision'] ?? match (true) {
                $blocked || $left => 'exclude',
                ! $completed || ! $default || $graduating => 'pending',
                default => 'promote'
            };
            $target = null;
            if (in_array($decision, ['promote', 'repeat'], true)) {
                $path = 'items.'.($choice['index'] ?? 0);
                if ($blocked) {
                    $this->fail($path.'.decision', 'El estudiante no está habilitado o ya tiene matrícula para el año de destino.');
                }
                $promote = $decision === 'promote';
                $grade = $promote ? $next?->id : $source->grade_id;
                $target = (int) ($choice['grade_section_id'] ?? ($promote ? $default : ($repeat['id'] ?? 0)));
                $room = $rooms->get($target);
                if (! $room || $room['grade_id'] !== $grade) {
                    $this->fail($path.'.grade_section_id', 'El aula debe estar activa y corresponder al año y grado de la decisión.');
                }
                $counts[$target] = ($counts[$target] ?? 0) + 1;
            } elseif (isset($choice['grade_section_id'])) {
                $this->fail('items.'.$choice['index'].'.grade_section_id', 'Esta decisión no requiere aula de destino.');
            }
            $rows[] = ['source_enrollment_id' => $id, 'student_id' => $student->id, 'student_code' => $student->student_code,
                'name' => $person ? trim("$person->paternal_surname $person->maternal_surname, $person->first_names") : null,
                'student_status' => $student->status, 'source_status' => $enrollment->status->value,
                'existing_enrollment' => $prior?->only(['grade_section_id', 'status']),
                'flags' => $flags, 'blocked' => $blocked, 'decision' => $decision, 'grade_section_id' => $target];
        }

        $totals = array_replace(array_fill_keys(self::DECISIONS, 0), array_count_values(array_column($rows, 'decision')));
        $distribution = $rooms->map(function ($room) use ($counts) {
            $added = $counts[$room['id']] ?? 0;
            $projected = $room['occupied'] + $added;

            return $room + ['added' => $added, 'projected' => $projected, 'projected_over_capacity' => $projected > $room['capacity']];
        })->values();

        return ['source' => $this->describe($source) + ['year' => $source->academicYear->name],
            'target_year' => $year->only(['id', 'name', 'is_active']),
            'next_grade' => $next?->only(['id', 'code', 'name', 'educational_level_id']),
            'suggested_grade_section_id' => $suggested['id'] ?? null, 'default_grade_section_id' => $default ?: null,
            'summary' => ['total' => count($rows), 'projected_new' => array_sum($counts), 'blocked' => count(array_filter(array_column($rows, 'blocked')))] + $totals,
            'items' => collect($rows)->sortBy(fn ($row) => [$row['name'], $row['student_code']])->values(),
            'classrooms' => $distribution];
    }
}
