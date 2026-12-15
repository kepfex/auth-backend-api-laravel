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

    try {
        app(\App\Services\User\InstitutionalUserAccess::class)
            ->changeRole($user, $role->name, (bool) $this->option('retirar'));
    } catch (\Illuminate\Validation\ValidationException $exception) {
        $this->error($exception->getMessage());
        return 1;
    }

    $this->info('Roles actualizados para '.$user->email);
    return 0;
})->purpose('Asigna o retira un rol de la API por correo institucional');

\Illuminate\Support\Facades\Schedule::command('attendance:scheduled')
    ->everyFiveMinutes()
    ->timezone(config('app.timezone'))
    ->when(fn () => config('attendance.scheduler_mode') !== 'disabled')
    ->withoutOverlapping(30);
