<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexInstitutionalUserRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:120'],
            'is_active' => ['nullable', 'boolean'],
            'role' => ['nullable', 'string', Rule::exists('roles', 'name')->where('guard_name', 'api')],
            'profile_type' => ['nullable', Rule::in(['employee', 'guardian', 'student'])],
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'between:1,100'],
        ];
    }
}
