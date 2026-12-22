<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

\Illuminate\Support\Facades\Schedule::call(function () {
    \Illuminate\Support\Facades\DB::table('guardian_sessions')
        ->where('expires_at', '<=', now())
        ->orWhere('absolute_expires_at', '<=', now())->delete();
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

Artisan::command('school-imports:purge', function () {
    $expired = \Illuminate\Support\Facades\DB::table('import_batches')
        ->where('purge_at', '<=', now())
        ->whereIn('status', ['uploaded', 'validating', 'ready', 'needs_review', 'failed', 'completed', 'families_imported'])
        ->where('updated_at', '<=', now()->subMinutes(10))
        ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('enrollment_batches')
            ->whereColumn('import_batch_id', 'import_batches.id'));
    $expired->chunkById(100, function ($batches) {
        foreach ($batches as $batch) {
            if ($batch->private_path && ! \Illuminate\Support\Facades\Storage::disk('local')->delete($batch->private_path)) {
                continue;
            }
            \Illuminate\Support\Facades\DB::table('import_batches')->where('id', $batch->id)->delete();
        }
    });
})->purpose('Elimina validaciones temporales vencidas');

\Illuminate\Support\Facades\Schedule::command('school-imports:purge')->hourly()->withoutOverlapping(15);
