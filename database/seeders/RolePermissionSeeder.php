<?php

namespace Database\Seeders;

use App\Services\User\SchoolRoles;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $roles = SchoolRoles::defaults();
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();
        DB::transaction(function () use ($roles) {
            // La revisión queda reservada hasta definir quién aprueba.
            Permission::findOrCreate('justificaciones.revisar', 'api');
            foreach ($roles as $name => $permissions) {
                $models = array_map(
                    fn (string $permission) => Permission::findOrCreate($permission, 'api'),
                    $permissions
                );
                $role = Role::findOrCreate($name, 'api');
                if ($role->wasRecentlyCreated || $name === 'administrador') {
                    $role->givePermissionTo($models);
                }
            }
        });
        $registrar->forgetCachedPermissions();
    }
}
