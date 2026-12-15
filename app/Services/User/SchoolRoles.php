<?php

namespace App\Services\User;

use App\Services\Attendance\Reports\ReportPermissions;

final class SchoolRoles
{
    public const CLOSURE_READ = ['cierres.ver', 'cierres.simular', 'cierres.ver_errores'];

    public static function prerequisites(string $role): array
    {
        $reports = ReportPermissions::requirements($role);
        if ($role === 'direccion') {
            return $reports + ['cierres.simular' => 'cierres.ver', 'cierres.ver_errores' => 'cierres.ver'];
        }

        return $reports + ($role === 'auxiliar' ? [
            'asistencia.asignada' => 'asignaciones.propias',
            'asistencia.registrar_manual' => 'asistencia.asignada',
            'justificaciones.ver' => 'asistencia.asignada',
            'justificaciones.crear' => 'asistencia.asignada',
        ] : []);
    }

    /** Permisos iniciales y límite de cada función institucional. */
    public static function defaults(): array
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
        $oversight = ['personal.ver', 'asignaciones.ver', 'asistencia.ver', ...self::CLOSURE_READ];

        return [
            'administrador' => [...ReportPermissions::forRole('administrador'),
                ...$school, ...$office, ...$oversight,
                'cierres.ejecutar', 'cierres.reprocesar',
                'configuracion.gestionar', 'aulas.gestionar', 'horarios.gestionar',
                'personal.gestionar', 'asignaciones.gestionar', 'personas.gestionar',
                'estudiantes.eliminar', 'usuarios.crear', 'usuarios.ver',
                'usuarios.estado', 'usuarios.restablecer_clave', 'usuarios.asignar_roles', 'roles.ver', 'roles.gestionar',
            ],
            'direccion' => [...ReportPermissions::forRole('direccion'), ...$school, ...$oversight],
            'secretaria' => [...ReportPermissions::forRole('secretaria'), ...$school, ...$office],
            'auxiliar' => [...ReportPermissions::forRole('auxiliar'),
                'catalogos.ver', 'asignaciones.propias', 'asistencia.asignada',
                'asistencia.registrar_manual', 'justificaciones.ver', 'justificaciones.crear',
            ],
        ];
    }
}
