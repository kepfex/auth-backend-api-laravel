<?php

namespace App\Http\Controllers\Api;

use App\Models\AcademicYear;
use App\Services\Enrollment\ContinuityPreview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
        $data = $request->validate(ContinuityPreview::rules());

        return response()->json(['data' => $service->build($data)], 200, ['Cache-Control' => 'private, no-store']);
    }
}
