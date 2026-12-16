<?php

namespace App\Services\Media;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

final class ImageProcessingService
{
    /** Recorta al centro como respaldo. El editor entrega el encuadre final 2:3. */
    public function portrait(UploadedFile $file): array
    {
        abort_unless(function_exists('imagecreatefromstring') && function_exists('imagejpeg') && function_exists('imagepng'), 503,
            'El servidor necesita PHP GD con JPEG y PNG para procesar fotografías. Activa extension=gd y reinicia PHP.');
        $source = @imagecreatefromstring($file->get());
        if (! $source) {
            throw ValidationException::withMessages(['photo' => 'No se pudo leer la fotografía. Vuelve a exportarla como JPEG o PNG.']);
        }
        $w = imagesx($source);
        $h = imagesy($source);
        $unit = min(intdiv($w, 2), intdiv($h, 3));
        $left = intdiv($w - 2 * $unit, 2);
        $top = intdiv($h - 3 * $unit, 2);

        // Ambos JPEG se crean desde los píxeles decodificados, sin datos EXIF.
        $result = [];
        foreach (['photo' => [400, 600, 86], 'thumbnail' => [80, 120, 78]] as $key => [$width,$height,$quality]) {
            $target = imagecreatetruecolor($width, $height);
            abort_unless($target, 503, 'No se pudo preparar la fotografía.');
            imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
            abort_unless(imagecopyresampled($target, $source, 0, 0, $left, $top, $width, $height, 2 * $unit, 3 * $unit), 503, 'No se pudo ajustar la fotografía.');
            ob_start();
            try {
                $ok = imagejpeg($target, null, $quality);
                $bytes = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            abort_unless($ok && $bytes && str_ends_with($bytes, "\xff\xd9"), 503, 'No se pudo generar el JPEG.');
            $result[$key] = $bytes;
        }

        return $result;
    }
}
