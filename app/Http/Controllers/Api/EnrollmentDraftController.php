<?php

namespace App\Http\Controllers\Api;

use App\Services\Enrollment\ContinuityDrafts;
use App\Services\Enrollment\ContinuityPreview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class EnrollmentDraftController
{
    public function __construct(private ContinuityDrafts $drafts) {}

    private function response(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status, ['Cache-Control' => 'private, no-store']);
    }

    private function input(Request $request): array
    {
        return $request->validate([
            ...ContinuityPreview::rules(),
            'items' => 'required|array|list',
            'enrollment_date' => 'required|date_format:Y-m-d',
        ]);
    }

    private function version(Request $request): string
    {
        return $request->validate(['version' => 'required|string|size:64'])['version'];
    }

    public function index(Request $request): JsonResponse
    {
        return $this->response($this->drafts->pending($request->user()->id));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->response($this->drafts->read($request->user()->id, $id));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->response($this->drafts->save($request->user()->id, $this->input($request)), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return $this->response($this->drafts->save($request->user()->id, $this->input($request), $id, $this->version($request)));
    }

    public function destroy(Request $request, int $id): Response
    {
        $this->drafts->discard($request->user()->id, $id, $this->version($request));

        return response()->noContent();
    }

    public function confirm(Request $request, int $id): JsonResponse
    {
        $request->validate(['confirm' => 'required|accepted', 'items' => 'missing', 'enrollment_date' => 'missing', 'grade_section_id' => 'missing', 'academic_year_id' => 'missing', 'source_grade_section_id' => 'missing']);

        return $this->response($this->drafts->confirm($request->user()->id, $id, $this->version($request)));
    }
}
