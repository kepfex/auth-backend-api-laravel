<?php

namespace App\Http\Controllers\Api;

use App\Models\AcademicYear;
use App\Models\Student;
use App\Services\Enrollment\BulkEnrollment;
use App\Services\Enrollment\ContinuityPreview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class BulkEnrollmentController
{
    public function options(Request $request, ContinuityPreview $preview): JsonResponse
    {
        $input = $request->validate(['academic_year_id' => 'sometimes|integer|exists:academic_years,id']);
        $years = AcademicYear::orderByDesc('name')->get(['id', 'name', 'is_active']);
        $year = (int) ($input['academic_year_id'] ?? $years->firstWhere('is_active', true)?->id ?? $years->first()?->id);

        return response()->json(['data' => [
            'years' => $years, 'academic_year_id' => $year,
            'classrooms' => $year ? $preview->classrooms(['mode' => 'target', 'academic_year_id' => $year]) : [],
        ]]);
    }

    public function students(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'academic_year_id' => 'required|integer|exists:academic_years,id',
            'page' => 'sometimes|integer|min:1|max:1000000',
            'q' => 'nullable|string|max:100',
        ]);
        $query = Student::query()->select(['id', 'student_code', 'person_id'])
            ->with('person:id,first_names,paternal_surname,maternal_surname')
            ->where('status', 'activo')->whereHas('person')
            ->whereDoesntHave('enrollments', fn ($q) => $q->where('academic_year_id', $filters['academic_year_id']));
        foreach (preg_split('/[\s,]+/u', $filters['q'] ?? '', -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $pattern = '%'.strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($q) => $q->whereRaw("student_code LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('person', fn ($p) => $p->where(fn ($names) => $names
                    ->whereRaw("first_names LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("paternal_surname LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("maternal_surname LIKE ? ESCAPE '!'", [$pattern]))));
        }
        $page = $query->orderBy('student_code')->paginate(15);
        $rows = $page->getCollection()->map(fn ($student) => [
            'id' => $student->id, 'code' => $student->student_code,
            'name' => trim($student->person->paternal_surname.' '.$student->person->maternal_surname.', '.$student->person->first_names),
        ]);

        return response()->json(['data' => $rows, 'total' => $page->total(), 'pages' => $page->lastPage()], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function store(Request $request, BulkEnrollment $service): JsonResponse
    {
        $input = $request->validate([
            'academic_year_id' => 'required|integer|exists:academic_years,id',
            'grade_section_id' => 'required|integer|min:1',
            'enrollment_date' => 'required|date_format:Y-m-d',
            'student_ids' => 'required|array|list|min:1|max:500',
            'student_ids.*' => 'required|integer|min:1|distinct',
            'confirm' => 'required|accepted',
        ]);

        return response()->json(['data' => ['created' => $service->create($input)]], 201);
    }
}
