<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $school = [
            'catalogos.ver', 'configuracion.ver', 'aulas.ver', 'horarios.ver',
            'estudiantes.ver', 'matriculas.ver',
        ];
        $office = [
            'personas.buscar', 'estudiantes.crear', 'estudiantes.editar',
            'apoderados.ver', 'apoderados.gestionar', 'matriculas.gestionar',
            'credenciales.ver', 'credenciales.imprimir', 'credenciales.estado',
        ];
        $oversight = ['personal.ver', 'asignaciones.ver', 'asistencia.ver'];
        $roles = [
            'administrador' => [
                ...$school, ...$office, ...$oversight,
                'configuracion.gestionar', 'aulas.gestionar', 'horarios.gestionar',
                'personal.gestionar', 'asignaciones.gestionar', 'personas.gestionar',
                'estudiantes.eliminar', 'usuarios.crear', 'usuarios.ver',
                'usuarios.estado', 'usuarios.restablecer_clave', 'usuarios.asignar_roles', 'roles.ver',
            ],
            'direccion' => [...$school, ...$oversight],
            'secretaria' => [...$school, ...$office],
            'auxiliar' => [
                'catalogos.ver', 'asignaciones.propias', 'asistencia.asignada',
                'asistencia.registrar_manual', 'justificaciones.ver', 'justificaciones.crear',
            ],
        ];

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
                Role::findOrCreate($name, 'api')->syncPermissions($models);
            }
        });
        $registrar->forgetCachedPermissions();
    }
}
