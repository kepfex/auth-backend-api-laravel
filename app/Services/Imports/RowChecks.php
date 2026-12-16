<?php

namespace App\Services\Imports;

use App\Validation\PersonDocumentValidator;

final class RowChecks
{
    private array $seen = [];

    private array $primary = [];

    private array $rooms = [];

    private function roomExists(array $values): bool
    {
        if (! $this->rooms) {
            foreach (SchoolTemplate::rooms() as $room) {
                $this->rooms[json_encode($room)] = true;
            }
            $this->rooms['loaded'] = true;
        }

        return isset($this->rooms[json_encode($values)]);
    }

    public function check(string $sheet, int $n, array &$row): array
    {
        $errors = [];
        $headers = SchoolTemplate::headers($sheet);
        foreach ($headers as $i => $label) {
            if (str_ends_with($label, '*') && $row[$i] === '') {
                $errors[] = 'Falta '.rtrim($label, '*').'.';
            }
        }
        if ($sheet === 'Vinculaciones') {
            $row[4] = mb_strtolower(trim($row[4]));
        }
        foreach (SchoolTemplate::lists($sheet) as $i => $list) {
            if ($row[$i] !== '' && ! in_array($row[$i], $list, true)) {
                $errors[] = 'Valor no permitido en '.rtrim($headers[$i], '*').'.';
            }
        }
        $link = $sheet === 'Vinculaciones';
        $enroll = $sheet === 'Matriculas';
        foreach ($link ? [0, 2] : [0] as $i) {
            $doc = $row[$i + 1] = PersonDocumentValidator::normalize($row[$i + 1]);
            if ($doc !== '' && (($row[$i] === 'DNI' && ! preg_match('/^[0-9]{8}$/D', $doc)) || mb_strlen($doc) > 20)) {
                $errors[] = 'Revisa '.rtrim($headers[$i + 1], '*').'. El DNI debe contener ocho dígitos.';
            }
        }
        $person = array_slice($row, 0, 2);
        $key = hash('sha256', json_encode(array_slice($row, 0, $link ? 4 : ($enroll ? 3 : 2))));
        if (! in_array('', $person, true)) {
            if (isset($this->seen[$sheet][$key])) {
                $errors[] = 'Registro repetido de la fila '.$this->seen[$sheet][$key].'.';
            } else {
                $this->seen[$sheet][$key] = $n;
            }
        }
        if ($link) {
            if ($person === array_slice($row, 2, 2)) {
                $errors[] = 'El estudiante y el apoderado deben ser distintos.';
            }
            if ($row[5] === 'Sí') {
                $student = hash('sha256', json_encode($person));
                if (isset($this->primary[$student])) {
                    $errors[] = 'Hay otro apoderado principal en la fila '.$this->primary[$student].'.';
                } else {
                    $this->primary[$student] = $n;
                }
            }
        } else {
            $date = $row[$enroll ? 7 : 6];
            if ($date !== '' && (! preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $date, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (! $enroll && $date > today()->toDateString()))) {
                $errors[] = 'Fecha inválida. Usa AAAA-MM-DD como texto.';
            }
            if ($enroll) {
                if (! $this->roomExists(array_slice($row, 2, 5))) {
                    $errors[] = 'El aula no está activa o no coincide con el catálogo del año.';
                }
            } else {
                foreach ([2 => 100, 3 => 100, 4 => 100, 7 => 20, 8 => 150, 9 => 255] as $i => $limit) {
                    if (mb_strlen($row[$i]) > $limit) {
                        $errors[] = 'La columna '.rtrim($headers[$i], '*')." supera $limit caracteres.";
                    }
                }
                if ($row[8] !== '' && ! filter_var($row[8], FILTER_VALIDATE_EMAIL)) {
                    $errors[] = 'Correo inválido.';
                }
            }
        }

        return $errors;
    }
}
