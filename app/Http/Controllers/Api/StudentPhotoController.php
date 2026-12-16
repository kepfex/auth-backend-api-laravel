<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\Student\StoreStudentPhotoRequest;
use App\Enums\QrScanResult;
use App\Models\QrCard;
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

    // La lectura pública del QR nunca devuelve fotografías ni rutas de archivos.
    public function kiosk(Request $request): Response
    {
        $data = $request->validate(['qr' => ['required', 'uuid']]);
        $card = QrCard::usable()->where('uuid', $data['qr'])
            ->whereHas('scans', fn ($query) => $query
                ->whereIn('result', [QrScanResult::Accepted->value, QrScanResult::Duplicate->value])
                ->where('scanned_at', '>=', now()->subSeconds(20)))
            ->with('student')->first();
        $student = $card?->student;
        if (!$student?->photo_thumbnail_path) {
            return response('', 204, ['Cache-Control' => 'private, no-store']);
        }

        return $this->thumbnail($request, $student);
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
