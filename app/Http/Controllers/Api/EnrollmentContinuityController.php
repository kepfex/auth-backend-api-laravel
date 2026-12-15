<?php

namespace App\Http\Controllers\Api;

use App\Models\AcademicYear;
use App\Services\Enrollment\ContinuityPreview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class EnrollmentContinuityController
{
    public function years(): JsonResponse
    {
        $years = AcademicYear::query()->select(['id', 'name', 'is_active'])
            ->withCount('enrollments')->orderByDesc('name')->get();

        return response()->json(['data' => $years]);
    }

    public function classrooms(Request $request, ContinuityPreview $service): JsonResponse
    {
        $filters = $request->validate([
            'academic_year_id' => 'required|integer|exists:academic_years,id',
            'mode' => 'required|in:source,target',
            'educational_level_id' => 'sometimes|integer|exists:educational_levels,id',
            'grade_id' => 'sometimes|integer|exists:grades,id',
            'section_id' => 'sometimes|integer|exists:sections,id',
            'shift' => 'sometimes|string|in:mañana,tarde,mañana y tarde',
        ]);

        return response()->json(['data' => $service->classrooms($filters)]);
    }

    public function preview(Request $request, ContinuityPreview $service): JsonResponse
    {
        $data = $request->validate([
            'source_grade_section_id' => 'required|integer|exists:grade_sections,id',
            'academic_year_id' => 'required|integer|exists:academic_years,id',
            'grade_section_id' => 'nullable|integer|min:1',
            'items' => 'sometimes|array|list',
            'items.*' => 'array:source_enrollment_id,decision,grade_section_id',
            'items.*.source_enrollment_id' => 'required|integer|min:1|distinct',
            'items.*.decision' => ['required', Rule::in(ContinuityPreview::DECISIONS)],
            'items.*.grade_section_id' => 'nullable|integer|min:1',
        ]);

        return response()->json(['data' => $service->build($data)], 200, ['Cache-Control' => 'private, no-store']);
    }
}
