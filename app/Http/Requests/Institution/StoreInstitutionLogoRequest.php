<?php

namespace App\Http\Requests\Institution;

use Illuminate\Foundation\Http\FormRequest;

final class StoreInstitutionLogoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('api')?->can('configuracion.gestionar') ?? false;
    }

    public function rules(): array
    {
        return ['logo' => ['bail', 'required', 'file', 'max:1536', 'mimetypes:image/png,image/jpeg', 'dimensions:max_width=512,max_height=512']];
    }

    public function messages(): array
    {
        return ['logo.required' => 'Selecciona una imagen.', 'logo.max' => 'La imagen procesada supera 1,5 MB.',
            'logo.mimetypes' => 'La insignia debe ser PNG o JPEG.', 'logo.dimensions' => 'La imagen debe ser válida y medir como máximo 512 × 512 px.'];
    }
}
