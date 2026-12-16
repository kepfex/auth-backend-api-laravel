<?php

namespace App\Services\Imports;

use App\Enums\GuardianRelationship;
use App\Models\GradeSection;
use App\Models\InstitutionSetting;
use App\Services\Attendance\Reports\ExcelBook;

final class SchoolTemplate
{
    public const TYPES = [
        'students' => ['Estudiantes'],
        'guardians' => ['Apoderados'],
        'links' => ['Vinculaciones'],
        'enrollments' => ['Matriculas'],
        'integral' => ['Estudiantes', 'Apoderados', 'Vinculaciones', 'Matriculas'],
    ];

    public static function permissions(string $type): array
    {
        return match ($type) {
            'students' => ['estudiantes.importar', 'estudiantes.crear'],
            'guardians','links' => ['apoderados.importar', 'apoderados.gestionar'],
            'enrollments' => ['matriculas.importar', 'matriculas.gestionar'],
            'integral' => [...self::permissions('students'), ...self::permissions('guardians'), ...self::permissions('enrollments')],
            default => abort(404)
        };
    }

    public static function headers(string $sheet): array
    {
        return match ($sheet) {
            'Estudiantes','Apoderados' => ['Tipo doc.*', 'Documento*', 'Nombres*', 'Apellido paterno*', 'Apellido materno*', 'Sexo', 'Nacimiento', 'Teléfono', 'Correo', 'Dirección'],
            'Vinculaciones' => ['Tipo estudiante*', 'Doc. estudiante*', 'Tipo apoderado*', 'Doc. apoderado*', 'Parentesco*', 'Principal*', 'Notificar*'],
            'Matriculas' => ['Tipo doc.*', 'Documento*', 'Año*', 'Nivel*', 'Grado*', 'Sección*', 'Turno*', 'Fecha matrícula*'],
        };
    }

    public static function lists(string $sheet): array
    {
        $docs = ['DNI', 'CE', 'PASSPORT'];

        return match ($sheet) {
            'Vinculaciones' => [0 => $docs, 2 => $docs, 4 => GuardianRelationship::values(), 5 => ['Sí', 'No'], 6 => ['Sí', 'No']],
            'Matriculas' => [0 => $docs, 6 => ['mañana', 'tarde', 'mañana y tarde']],
            default => [0 => $docs, 5 => ['M', 'F']],
        };
    }

    public static function rooms(): array
    {
        return GradeSection::where('is_active', true)->with(['academicYear', 'grade.educationalLevel', 'section'])
            ->get()->map(fn ($r) => [$r->academicYear->name, $r->grade->educationalLevel->name, $r->grade->name, $r->section->name, $r->shift])
            ->sort()->values()->all();
    }

    public function generate(string $type): string
    {
        $book = new ExcelBook(InstitutionSetting::value('name') ?: 'Gestión escolar', 'Carga de datos', 'Desde la fila 5  ·  * Obligatorio  ·  Fechas AAAA-MM-DD  ·  Solo valores');
        foreach (self::TYPES[$type] as $sheet) {
            $headers = self::headers($sheet);
            $instructions = $sheet === 'Vinculaciones'
                ? 'Desde la fila 5  ·  Parentesco (E)  ·  '.implode(', ', GuardianRelationship::values())
                : null;
            $book->sheet($sheet, $headers, [], [22, 23, 25, 25, 25, 21, 24, 23, 34, 38], 2, self::lists($sheet), $instructions);
        }
        if (in_array('Matriculas', self::TYPES[$type], true)) {
            $book->sheet('Aulas', ['Año', 'Nivel', 'Grado', 'Sección', 'Turno'], self::rooms(), [18, 24, 26, 26, 26]);
        }
        $book->sheet('Guía', ['Campo', 'Cómo completarlo'], [
            ['Inicio', 'Escribe desde la fila 5. Conserva los nombres de las hojas y los encabezados.'],
            ['Obligatorios', 'Completa las columnas con asterisco. Deja en blanco los opcionales sin datos.'],
            ['Documento', 'Usa texto. El DNI requiere 8 dígitos, incluidos los ceros iniciales.'],
            ['Tipos', 'DNI, CE o PASSPORT. Usa el mismo tipo y número en todas las hojas.'],
            ['Fechas', 'Usa texto en formato AAAA-MM-DD, por ejemplo 2026-03-10.'],
            ['Familias', 'Cada apoderado se registra una vez. Usa una vinculación por cada estudiante.'],
            ['Parentesco', implode(', ', GuardianRelationship::values())],
            ['Principal y notificar', 'Elige Sí o No. Solo un apoderado principal por estudiante.'],
            ['Matrícula', 'Copia los cinco datos de una misma fila de Aulas. La capacidad es referencial.'],
            ['Límites', 'Hasta 5 000 filas por hoja. Pega solo valores, sin fórmulas ni macros.'],
        ], [28, 105]);

        return $book->bytes();
    }
}
