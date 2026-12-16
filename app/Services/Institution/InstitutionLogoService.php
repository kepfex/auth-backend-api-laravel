<?php

namespace App\Services\Institution;

use App\Models\InstitutionSetting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class InstitutionLogoService
{
    public function change(?UploadedFile $file): InstitutionSetting
    {
        $new = null;
        if ($file) {
            $ext = $file->getMimeType() === 'image/png' ? 'png' : 'jpg';
            $new = $file->storeAs('institution/logo', Str::uuid().'.'.$ext, 'local');
            abort_unless($new, 503, 'No se pudo guardar la insignia.');
        }
        try {
            [$setting, $old] = DB::transaction(function () use ($new) {
                $setting = InstitutionSetting::lockForUpdate()->find(InstitutionSetting::SINGLETON_ID);
                abort_unless($setting, 409, 'Guarda primero los datos generales de la institución.');
                $old = $setting->logo_path;
                $setting->logo_path = $new;
                $setting->logo_updated_at = $new ? now() : null;
                $setting->saveOrFail();

                return [$setting, $old];
            }, 3);
        } catch (Throwable $error) {
            if ($new) {
                $this->remove($new);
            }
            throw $error;
        }
        if ($old) {
            $this->remove($old);
        }

        return $setting;
    }

    private function remove(string $path): void
    {
        try {
            if (! Storage::disk('local')->delete($path)) {
                logger()->warning('No se pudo retirar una insignia anterior.');
            }
        } catch (Throwable $error) {
            report($error);
        }
    }
}
