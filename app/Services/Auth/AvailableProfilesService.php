<?php

namespace App\Services\Auth;

use App\Models\User;

class AvailableProfilesService
{
    /** Datos propios de contacto; no incluir documentos, dirección ni fecha de nacimiento. */
    public function guardianContact(User $user): ?array
    {
        $person = $user->person;
        if (!$person?->is_active || $person->trashed() || !$person->guardian?->is_active) {
            return null;
        }

        $name = implode(' ', array_filter(array_map(
            fn ($part) => trim((string) $part),
            [$person->first_names, $person->paternal_surname, $person->maternal_surname]
        ), fn ($part) => $part !== ''));

        return [
            'full_name' => $name,
            'phone' => $person->phone,
            'contact_email' => $person->email,
        ];
    }

    public function forUser(User $user): array
    {
        $person = $user->person;

        if (!$person || !$person->is_active || $person->trashed()) {
            return [];
        }

        $person->loadMissing(['employee', 'student', 'guardian']);
        $profiles = [];

        if ($person->employee?->is_active) {
            $profiles[] = [
                'type' => 'employee',
                'entity_id' => $person->employee->id,
                'code' => $person->employee->employee_code,
            ];
        }

        // Los perfiles de estudiante requieren una relación Student existente.
        // La autorización para actuar sobre datos de un año concreto se revisará
        // por separado en 7J-A4.1 (no se infiere de esta lista).
        if ($person->student !== null) {
            $profiles[] = [
                'type' => 'student',
                'entity_id' => $person->student->id,
                'code' => $person->student->student_code,
            ];
        }

        if ($person->guardian?->is_active) {
            $profiles[] = [
                'type' => 'guardian',
                'entity_id' => $person->guardian->id,
                'code' => $person->guardian->guardian_code,
            ];
        }

        return $profiles;
    }
}
