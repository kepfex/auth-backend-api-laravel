<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\Student\StoreStudentPhotoRequest;
use App\Models\Student;
use App\Services\Student\StudentPhotoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

final class StudentPhotoController
{
    public function store(StoreStudentPhotoRequest $request, Student $student, StudentPhotoService $photos): JsonResponse
    {
        return response()->json(['data' => $photos->change($student, $request->file('photo'))->photoInfo()]);
    }

    public function destroy(Student $student, StudentPhotoService $photos): JsonResponse
    {
        return response()->json(['data' => $photos->change($student, null)->photoInfo()]);
    }

    public function show(Request $request, Student $student): Response
    {
        return $this->image($request, $student, $student->photo_path);
    }

    public function thumbnail(Request $request, Student $student): Response
    {
        return $this->image($request, $student, $student->photo_thumbnail_path);
    }

    private function image(Request $request, Student $student, ?string $path): Response
    {
        abort_unless($path, 404, 'El estudiante no tiene fotografía.');
        abort_if($request->has('v') && $request->query('v') !== $student->photoInfo()['photo_version'], 409, 'La fotografía cambió. Actualiza la ficha.');
        $bytes = Storage::disk('local')->get($path);
        abort_unless($bytes, 404, 'Fotografía no disponible.');

        return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
