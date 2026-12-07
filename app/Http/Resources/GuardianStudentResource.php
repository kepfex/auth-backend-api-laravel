<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GuardianStudentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'student_code' => $this->student_code,
            'first_names' => $this->person->first_names,
            'paternal_surname' => $this->person->paternal_surname,
            'maternal_surname' => $this->person->maternal_surname,
        ];
    }
}
