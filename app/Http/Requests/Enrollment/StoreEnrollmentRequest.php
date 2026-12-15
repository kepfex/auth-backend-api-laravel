<?php

namespace App\Http\Requests\Enrollment;

use App\Enums\EnrollmentStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEnrollmentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'student_id' => [
                'required',
                'integer',
                'exists:students,id',
            ],

            'academic_year_id' => [
                'required',
                'integer',
                'exists:academic_years,id',
            ],

            'grade_section_id' => [
                'required',
                'integer',
                'exists:grade_sections,id',
            ],

            'enrollment_date' => [
                'required',
                'date',
            ],

            'status' => [
                'sometimes',
                Rule::enum(EnrollmentStatus::class),
            ],

            'observations' => [
                'nullable',
                'string',
                'max:2000',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'student_id.required' =>
            'Debe seleccionar un estudiante.',

            'student_id.exists' =>
            'El estudiante seleccionado no existe.',

            'academic_year_id.required' =>
            'Debe seleccionar un año académico.',

            'academic_year_id.exists' =>
            'El año académico seleccionado no existe.',

            'grade_section_id.required' =>
            'Debe seleccionar un aula.',

            'grade_section_id.exists' =>
            'El aula seleccionada no existe.',

            'enrollment_date.required' =>
            'La fecha de matrícula es obligatoria.',

            'enrollment_date.date' =>
            'La fecha de matrícula no es válida.',

            'observations.max' =>
            'Las observaciones no pueden superar los 2000 caracteres.',
        ];
    }
}
