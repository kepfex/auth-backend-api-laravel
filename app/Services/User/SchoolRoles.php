<?php

namespace App\Services\User;

final class SchoolRoles
{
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
        $oversight = ['personal.ver', 'asignaciones.ver', 'asistencia.ver'];

        return [
            'administrador' => [
                ...$school, ...$office, ...$oversight,
                'configuracion.gestionar', 'aulas.gestionar', 'horarios.gestionar',
                'personal.gestionar', 'asignaciones.gestionar', 'personas.gestionar',
                'estudiantes.eliminar', 'usuarios.crear', 'usuarios.ver',
                'usuarios.estado', 'usuarios.restablecer_clave', 'usuarios.asignar_roles', 'roles.ver', 'roles.gestionar',
            ],
            'direccion' => [...$school, ...$oversight],
            'secretaria' => [...$school, ...$office],
            'auxiliar' => [
                'catalogos.ver', 'asignaciones.propias', 'asistencia.asignada',
                'asistencia.registrar_manual', 'justificaciones.ver', 'justificaciones.crear',
            ],
        ];
    }
}
