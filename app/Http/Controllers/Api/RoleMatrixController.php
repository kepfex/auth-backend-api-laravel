<?php

namespace App\Http\Controllers\Api;

use App\Services\User\SchoolRoles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

final class RoleMatrixController
{
    public function index(): JsonResponse
    {
        $defaults = SchoolRoles::defaults();
        $roles = Role::where('guard_name', 'api')->whereIn('name', array_keys($defaults))
            ->with('permissions')->withCount('users')->orderBy('id')->get();

        return response()->json(['data' => $roles->map(fn (Role $role) => [
            'name' => $role->name,
            'requires' => SchoolRoles::prerequisites($role->name),
            'users' => $role->users_count,
            'allowed' => $role->name === 'administrador' ? [] : $defaults[$role->name],
            'permissions' => $role->permissions->pluck('name')->sort()->values(),
        ])]);
    }

    public function update(Request $request, string $name): JsonResponse
    {
        $allowed = SchoolRoles::defaults()[$name] ?? null;
        abort_if(! $allowed, 404);
        abort_if($name === 'administrador', 403, 'El administrador está protegido.');
        $input = $request->validate([
            'previous' => ['present', 'array', 'list'],
            'previous.*' => ['string', 'distinct:strict'],
            'permissions' => ['present', 'array', 'list'],
            'permissions.*' => ['string', 'distinct:strict', Rule::in($allowed)],
        ]);

        $changes = DB::transaction(function () use ($input, $name, $allowed) {
            $role = Role::where('guard_name', 'api')->where('name', $name)->lockForUpdate()->firstOrFail();
            $before = $role->permissions()->pluck('name')->sort()->values()->all();
            abort_if($before !== collect($input['previous'])->sort()->values()->all(), 409,
                'Los permisos cambiaron en otra sesión. Recarga la matriz y vuelve a revisarlos.');
            // Conservar cualquier permiso externo que no administra esta pantalla.
            $after = array_merge(array_diff($before, $allowed), $input['permissions']);
            foreach (SchoolRoles::prerequisites($name) as $permission => $required) {
                if (in_array($permission, $after, true) && ! in_array($required, $after, true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'permissions' => ["Para mantener $permission debes activar $required."],
                    ]);
                }
            }
            $role->syncPermissions($after);

            return ['role' => $name, 'added' => array_values(array_diff($after, $before)),
                'removed' => array_values(array_diff($before, $after))];
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Log::info('Permisos institucionales actualizados', ['actor' => $request->user()->id] + $changes);

        return response()->json(['data' => $changes]);
    }
}
