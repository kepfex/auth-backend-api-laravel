<?php

namespace App\Services\Student;

use App\Models\Student;
use App\Services\Media\ImageProcessingService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class StudentPhotoService
{
    public function __construct(private ImageProcessingService $images) {}

    public function change(Student $student, ?UploadedFile $file): Student
    {
        $paths = ['photo' => null, 'thumbnail' => null];
        try {
            if ($file) {
                $images = $this->images->portrait($file);
                $base = 'students/photos/'.$student->id.'/'.Str::uuid();
                $paths = ['photo' => $base.'.jpg', 'thumbnail' => $base.'_thumb.jpg'];
                foreach ($paths as $kind => $path) {
                    abort_unless(Storage::disk('local')->put($path, $images[$kind]), 503, 'No se pudieron guardar ambas imágenes. Se conserva la fotografía anterior.');
                }
            }

            return DB::transaction(function () use ($student, $paths) {
                $current = Student::lockForUpdate()->findOrFail($student->id);
                $old = [$current->photo_path, $current->photo_thumbnail_path];
                $current->photo_path = $paths['photo'];
                $current->photo_thumbnail_path = $paths['thumbnail'];
                $current->photo_updated_at = $paths['photo'] ? now() : null;
                if (! $current->save()) {
                    abort(503, 'No se pudo actualizar la fotografía.');
                }
                DB::afterCommit(fn () => $this->remove($old));

                return $current;
            }, 3);
        } catch (Throwable $error) {
            $this->remove($paths);
            throw $error;
        }
    }

    private function remove(array $paths): void
    {
        foreach (array_filter($paths) as $path) {
            try {
                if (! Storage::disk('local')->delete($path)) {
                    logger()->warning('No se pudo retirar una fotografía de estudiante.');
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
