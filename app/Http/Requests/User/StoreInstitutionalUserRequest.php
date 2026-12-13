<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Rule;

class StoreInstitutionalUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('api')?->can('usuarios.crear') ?? false;
    }

    public function rules(): array
    {
        return [
            'person_id' => ['required', 'integer', Rule::exists('persons', 'id')],
            'profile_type' => ['required', Rule::in(['employee', 'student', 'guardian'])],
            'password' => ['required', 'string', 'confirmed', Password::min(10)->letters()->numbers()],
        ];
    }
}
