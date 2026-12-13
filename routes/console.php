<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

\Illuminate\Support\Facades\Schedule::call(function () {
    \Illuminate\Support\Facades\DB::table('guardian_sessions')
        ->where('expires_at', '<=', now())->delete();
})->daily();

Artisan::command('acceso:rol {email} {rol} {--retirar}', function () {
    $user = \App\Models\User::where('email', $this->argument('email'))->first();
    $role = \Spatie\Permission\Models\Role::where('guard_name', 'api')
        ->where('name', $this->argument('rol'))->first();

    if (!$user || !$role) {
        $this->error('Verifica el correo y el rol. Ejecuta primero RolePermissionSeeder.');
        return 1;
    }

    if ($this->option('retirar')) {
        $user->removeRole($role);
        $this->info('Rol retirado.');
        return 0;
    }

    if (!$user->is_active) {
        $this->error('La cuenta está inactiva.');
        return 1;
    }

    $user->assignRole($role);
    $this->info('Rol asignado a '.$user->email);
    return 0;
})->purpose('Asigna o retira un rol de la API por correo institucional');
