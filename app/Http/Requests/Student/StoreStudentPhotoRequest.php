<?php

namespace App\Http\Requests\Student;

use Illuminate\Foundation\Http\FormRequest;

final class StoreStudentPhotoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('api')?->can('estudiantes.editar') ?? false;
    }

    public function rules(): array
    {
        return ['photo' => ['bail', 'required', 'file', 'max:2048', 'mimetypes:image/jpeg,image/png', 'dimensions:min_width=80,min_height=120,max_width=2400,max_height=2400']];
    }

    public function messages(): array
    {
        return ['photo.required' => 'Selecciona una fotografía.',
            'photo.max' => 'La fotografía procesada no puede superar 2 MB.',
            'photo.mimetypes' => 'Usa una fotografía JPEG o PNG.',
            'photo.dimensions' => 'Usa una imagen válida de al menos 80 × 120 px y hasta 2400 px por lado.'];
    }
}
