<?php

namespace App\Services;

use App\Enums\InstitutionalCodeType;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class InstitutionalCodeService
{
    private const MAX_SEQUENCE = 99999;

    /**
     * Generar el siguiente código institucional.
     *
     * Debe utilizarse dentro de la misma transacción
     * que registra la entidad correspondiente.
     */
    public function generate(
        InstitutionalCodeType $type,
        ?int $year = null
    ): string {
        return $this->reserve($type, 1, $year)[0];
    }

    /** Reserva un bloque en la misma transacción que dará de alta los perfiles. */
    public function reserve(InstitutionalCodeType $type, int $count, ?int $year = null): array
    {
        if ($count < 1 || $count > self::MAX_SEQUENCE) {
            throw new RuntimeException('Cantidad de códigos inválida.');
        }
        $year ??= (int) now()->year;

        if ($year < 2000 || $year > 2099) {
            throw new RuntimeException(
                'El año está fuera del rango soportado '
                . 'por el formato institucional.'
            );
        }

        return DB::transaction(function () use (
            $type,
            $count,
            $year
        ) {
            $sequenceKey = [
                'entity_type' => $type->value,
                'year' => $year,
            ];

            // Inicializar el contador si todavía no existe.
            // La restricción UNIQUE evita duplicar la fila.
            DB::table('institutional_code_sequences')
                ->insertOrIgnore([
                    ...$sequenceKey,
                    'last_number' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

            // Bloquear la secuencia durante su actualización.
            $sequence = DB::table(
                'institutional_code_sequences'
            )
                ->where($sequenceKey)
                ->lockForUpdate()
                ->first();

            if (! $sequence) {
                throw new RuntimeException(
                    'No se pudo obtener la secuencia institucional.'
                );
            }

            // Compatibilidad con códigos históricos: usar siempre el mayor
            // correlativo ya existente, sin renumerar personas ni sus relaciones.
            $tableAndColumn = match ($type) {
                InstitutionalCodeType::Student => ['students', 'student_code'],
                InstitutionalCodeType::Employee => ['employees', 'employee_code'],
                InstitutionalCodeType::Guardian => ['guardians', 'guardian_code'],
            };
            [$table, $column] = $tableAndColumn;
            $prefixWithYear = $type->prefix() . substr((string) $year, -2);
            $lastExisting = DB::table($table)
                ->where($column, 'like', $prefixWithYear . '%')
                ->pluck($column)
                ->reduce(function (int $max, ?string $code) use ($prefixWithYear): int {
                    if ($code !== null && preg_match('/^' . preg_quote($prefixWithYear, '/') . '([0-9]{5})$/i', $code, $matches)) {
                        return max($max, (int) $matches[1]);
                    }
                    return $max;
                }, 0);

            $nextNumber = max((int) $sequence->last_number, $lastExisting) + 1;

            $lastNumber = $nextNumber + $count - 1;
            if ($lastNumber > self::MAX_SEQUENCE) {
                throw new RuntimeException(
                    'Se agotaron los correlativos '
                    . 'disponibles para este tipo y año.'
                );
            }

            DB::table('institutional_code_sequences')
                ->where('id', $sequence->id)
                ->update([
                    'last_number' => $lastNumber,
                    'updated_at' => now(),
                ]);

            return array_map(
                fn (int $number) => $prefixWithYear.str_pad((string) $number, 5, '0', STR_PAD_LEFT),
                range($nextNumber, $lastNumber)
            );
        }, 3);
    }
}
