<?php

namespace App\Services\User;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class InstitutionalUserAccess
{
    public function setStatus(User $target, bool $active): User
    {
        return DB::transaction(function () use ($target, $active) {
            $user = $this->lockAccount($target);
            if ($user->is_active === $active) {
                return $user;
            }

            if (!$active) {
                $this->protectLastAdmin($user, 'is_active');
                $this->revokeSessions($user);
            }
            $user->is_active = $active;
            $user->save();

            return $user;
        }, 3);
    }

    public function resetPassword(User $target, string $password): void
    {
        DB::transaction(function () use ($target, $password) {
            $user = User::lockForUpdate()->findOrFail($target->id);
            $user->password = $password;
            $this->revokeSessions($user);
            $user->save();
        }, 3);
    }

    private function revokeSessions(User $user): void
    {
        $user->session_version++;
        DB::table('guardian_sessions')->where('user_id', $user->id)->delete();
    }

    public function syncRoles(User $target, array $roles): User
    {
        return DB::transaction(function () use ($target, $roles) {
            $user = $this->lockAccount($target);
            $this->replaceRoles($user, $roles);
            return $user;
        }, 3);
    }

    public function changeRole(User $target, string $role, bool $remove): void
    {
        DB::transaction(function () use ($target, $role, $remove) {
            $user = $this->lockAccount($target);
            $current = $user->getRoleNames()->all();
            $roles = $remove ? array_diff($current, [$role]) : array_unique([...$current, $role]);
            $this->replaceRoles($user, array_values($roles));
        }, 3);
    }

    private function replaceRoles(User $user, array $roles): void
    {
        if (!$user->is_active && array_diff($roles, $user->getRoleNames()->all())) {
            throw ValidationException::withMessages(['roles' => 'Activa la cuenta antes de añadir roles.']);
        }
        if (!in_array('administrador', $roles, true)) {
            $this->protectLastAdmin($user, 'roles');
        }

        $models = Role::where('guard_name', 'api')->whereIn('name', $roles)->get();
        if ($models->count() !== count($roles)) {
            throw ValidationException::withMessages(['roles' => 'Verifica los roles de la API.']);
        }
        $user->syncRoles($models);
    }

    private function lockAccount(User $target): User
    {
        // Todas las bajas y cambios de rol se serializan antes de contar administradores.
        Role::where('guard_name', 'api')->where('name', 'administrador')->lockForUpdate()->firstOrFail();

        return User::lockForUpdate()->findOrFail($target->id);
    }

    private function protectLastAdmin(User $user, string $field): void
    {
        if ($user->is_active && $user->hasRole('administrador', 'api')
            && !User::role('administrador', 'api')->where('is_active', true)->whereKeyNot($user->id)->exists()) {
            throw ValidationException::withMessages([
                $field => 'Debe quedar al menos un administrador activo.',
            ]);
        }
    }
}
