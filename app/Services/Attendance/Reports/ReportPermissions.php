<?php

namespace App\Services\Attendance\Reports;

final class ReportPermissions
{
    public const REPORTS = ['diario', 'mensual', 'individual', 'incidencias', 'justificaciones', 'estadisticas', 'riesgo'];

    public const FORMATS = ['excel', 'pdf'];

    public static function forRole(string $role): array
    {
        $reports = match ($role) {
            'administrador', 'direccion' => self::REPORTS,
            'secretaria' => ['diario', 'mensual', 'individual'],
            'auxiliar' => array_diff(self::REPORTS, ['estadisticas']),
            default => [],
        };
        if (! $reports) {
            return [];
        }

        return [
            'reportes.ver',
            $role === 'auxiliar' ? 'reportes.asignados' : 'reportes.institucional',
            ...array_map(fn ($name) => 'reportes.'.$name, $reports),
            ...array_map(fn ($name) => 'reportes.exportar_'.$name, self::FORMATS),
        ];
    }

    public static function requirements(string $role): array
    {
        $permissions = self::forRole($role);
        if (! $permissions) {
            return [];
        }
        $scope = $permissions[1];
        $requires = ['reportes.ver' => $scope];
        if ($role === 'auxiliar') {
            $requires[$scope] = 'asignaciones.propias';
        }

        return $requires + array_fill_keys(array_slice($permissions, 2), 'reportes.ver');
    }
}
