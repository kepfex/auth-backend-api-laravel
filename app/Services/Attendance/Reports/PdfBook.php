<?php

namespace App\Services\Attendance\Reports;

final class PdfBook
{
    private const INK = '0.08 0.16 0.29';

    private const TEAL = '0.02 0.40 0.40';

    private const SOFT = '0.29 0.36 0.46';

    private const PALE = '0.94 0.96 0.98';

    private const WHITE = '1 1 1';

    private PdfDocument $doc;

    private float $y = 0;

    private string $generated = '';

    private string $context = '';

    private array $summary = [];

    public function __construct(private string $institution, private string $title, private string $period)
    {
        $this->doc = new PdfDocument;
    }

    private function heading(string $text, float $size, string $color, bool $bold = false): void
    {
        foreach (PdfDocument::lines($text, $this->doc->width - 60, $size, $bold) as $line) {
            $this->y += $size + 3;
            $this->doc->text(30, $this->y, $line, $size, $color, $bold);
        }
    }

    private function page(bool $landscape): void
    {
        $p = $this->doc;
        $p->start($landscape);
        $p->rect(0, 0, $p->width, 6, self::INK);
        $p->rect(0, 0, 138, 6, self::TEAL);
        $this->y = 18;
        $this->heading($this->institution, 10, self::TEAL, true);
        $this->y += 3;
        $this->heading($this->title, 19, self::INK, true);
        $this->heading($this->period, 9, self::SOFT);
        if ($this->context !== '') {
            $this->heading($this->context, 9, self::INK, true);
        }
        $this->y += 12;
        if (! $this->summary) {
            return;
        }
        $highlights = [];
        $details = [];
        foreach ($this->summary as [$key,$value]) {
            if (is_numeric($value) && count($highlights) < 4 && ! in_array($key, ['Código modular', 'Código', 'Búsqueda', 'Mínimo por estudiante', 'Faltas consecutivas', 'Tardanzas sin justificar', 'Mínimo de cierres', 'Presencia inferior a (%)'], true)) {
                $highlights[] = [$key, $value];
            } else {
                $details[] = $key.' · '.$value;
            }
        }
        if ($highlights) {
            $width = ($p->width - 60) / count($highlights);
            foreach ($highlights as $i => [$label,$value]) {
                $x = 30 + $i * $width;
                $p->rect($x, $this->y, $width - 4, 58, self::PALE);
                $p->rect($x, $this->y, 2, 58, self::TEAL);
                foreach (PdfDocument::lines($label, $width - 17, 8, true) as $j => $line) {
                    $p->text($x + 9, $this->y + 13 + 10 * $j, $line, 8, self::SOFT, true);
                }
                $p->text($x + 9, $this->y + 46, PdfDocument::encode($value.($label === 'Presencia %' ? ' %' : '')), 16, self::INK, true);
            }
            $this->y += 62;
        }
        $this->heading(implode('     |     ', $details), 8.5, self::SOFT);
        $this->y += 10;
        $this->summary = [];
    }

    private function value(mixed $v, string $label): string
    {
        if ($v === null || $v === '') {
            return '–';
        }
        if (str_ends_with($label, '%') && is_numeric($v)) {
            return $v.' %';
        }
        if (in_array($label, ['Fecha', 'Inicio', 'Fin', 'Último cierre', 'Registro', 'Revisión'], true)) {
            return preg_replace('/^(\d{4})-(\d{2})-(\d{2})/', '$3/$2/$1', (string) $v);
        }

        return (string) $v;
    }

    private function table(string $name, array $headers, array $rows, array $weights, bool $landscape): void
    {
        $p = $this->doc;
        $w = $landscape ? 842 : 595;
        $total = array_sum($weights);
        $widths = array_map(fn ($weight) => ($w - 60) * $weight / $total, $weights);
        $font = count($headers) > 10 ? 8 : 9;
        $wrap = function (array $cells, bool $header) use ($headers, $widths, $font) {
            $lines = [];
            foreach (array_values($cells) as $i => $v) {
                $text = $header ? (string) $v : $this->value($v, $headers[$i]);
                $lines[] = PdfDocument::lines($text, $widths[$i] - 8, $font, $header);
            }

            return $lines;
        };
        $height = fn ($lines) => max(array_map('count', $lines)) * ($font + 2) + 10;
        $draw = function ($lines, $h, $bg, $header) use ($p, $widths, $font) {
            $p->rect(30, $this->y, $p->width - 60, $h, $bg);
            $x = 30;
            foreach ($lines as $i => $cell) {
                foreach ($cell as $j => $line) {
                    $p->text($x + 4, $this->y + 5 + $font + $j * ($font + 2), $line, $font, $header ? self::WHITE : self::INK, $header);
                }
                $x += $widths[$i];
            }
            $this->y += $h;
        };
        $head = $wrap($headers, true);
        $hh = $height($head);
        $first = true;
        if (! $rows) {
            $rows = [array_fill(0, count($headers), null)];
        }
        foreach ($rows as $i => $row) {
            $lines = $wrap($row, false);
            $rh = $height($lines);
            $new = $p->width !== $w || $this->y + $rh + ($first ? 36 + $hh : 0) > $p->height - 45;
            if ($new) {
                $this->page($landscape);
            }
            if ($first || $new) {
                $this->y += 5;
                $this->heading($name.($first ? '' : ' · continuación'), 11, self::TEAL, true);
                $this->y += 7;
                $draw($head, $hh, self::INK, true);
                $first = false;
            }
            if ($this->y + $rh > $p->height - 40) {
                // Una fila excepcionalmente larga se reparte sin perder texto.
                while ($this->y + $height($lines) > $p->height - 40) {
                    $fit = (int) floor(($p->height - 52 - $this->y) / ($font + 2));
                    if ($fit > 0) {
                        $chunk = array_map(fn ($v) => array_slice($v, 0, $fit), $lines);
                        $draw($chunk, $height($chunk), self::PALE, false);
                        $lines = array_map(fn ($v) => array_slice($v, $fit), $lines);
                    }
                    $this->page($landscape);
                    $this->heading($name.' · continuación', 11, self::TEAL, true);
                    $this->y += 7;
                    $draw($head, $hh, self::INK, true);
                }
            }
            $draw($lines, $height($lines), $i % 2 ? self::WHITE : self::PALE, false);
        }
        $this->y += 10;
    }

    public function sheet(string $name, array $headers, iterable $rows, array $widths = [], int $freeze = 0): void
    {
        $rows = is_array($rows) ? array_values($rows) : iterator_to_array($rows, false);
        if ($name === 'Resumen') {
            $context = [];
            foreach ($rows as [$k,$v]) {
                if ($k === 'Generado en Lima') {
                    $this->generated = $v;
                } elseif (in_array($k, ['Estudiante', 'Código', 'Aula', 'Código modular'], true)) {
                    $context[] = $k.' · '.$v;
                } else {
                    $this->summary[] = [$k, $v];
                }
            }
            $this->context = implode('   |   ', $context);

            return;
        }
        if ($name === 'Matriz') {
            $days = count($headers) - 13;
            $parts = max(1, (int) ceil($days / 16));
            $size = (int) ceil($days / $parts);
            for ($i = 0; $i < $parts; $i++) {
                $take = fn ($row) => array_merge(array_slice($row, 0, 2), array_slice($row, 2 + $i * $size, min($size, $days - $i * $size)));
                $labels = $take($headers);
                $this->table('Registro mensual'.($parts > 1 ? ' · bloque '.($i + 1).' de '.$parts : ''), $labels, array_map($take, $rows), [60, 140, ...array_fill(0, count($labels) - 2, 35)], true);
            }
            $totals = fn ($row) => array_merge(array_slice($row, 0, 2), array_slice($row, -11));
            $this->table('Totales del mes', $totals($headers), array_map($totals, $rows), [65, 170, ...array_fill(0, 10, 38), 70], true);

            return;
        }
        if ($name === 'Leyenda') {
            $pairs = [];
            foreach (array_chunk($rows, 2) as $pair) {
                $pairs[] = [...$pair[0], ...($pair[1] ?? ['', ''])];
            }
            $this->table($name, ['Clave', 'Descripción', 'Clave', 'Descripción'], $pairs, [48, 210, 48, 210], $this->doc->width === 842);

            return;
        }
        if ($name === 'Estudiantes' && in_array('Criterios', $headers, true)) {
            $main = fn ($row) => array_slice($row, 0, 8);
            $detail = fn ($row) => [...array_slice($row, 0, 2), ...array_slice($row, 8)];
            $this->table('Estudiantes y criterios de riesgo', $main($headers), array_map($main, $rows), [68, 165, 135, 75, 145, 65, 65, 64], true);
            $this->table('Detalle de incidencias y mayor secuencia de faltas', $detail($headers), array_map($detail, $rows), [65, 165, 85, 85, 77, 70, 70, 75, 70], true);

            return;
        }
        $landscape = count($headers) >= 8;
        if ($this->title === 'Historial del estudiante' && in_array($name, ['Jornadas', 'Marcaciones'], true)) {
            $trim = fn ($row) => [$row[0], ...array_slice($row, 3)];
            $headers = $trim($headers);
            $rows = array_map($trim, $rows);
            $widths = $trim($widths);
            $landscape = false;
        }
        $names = ['Salidas anticipadas' => 'Salidas ant.', 'Faltas justificadas' => 'Faltas just.', 'Tardanzas justificadas' => 'Tard. just.', 'Tardanzas sin justificar' => 'Tard. sin just.', 'Mayor secuencia' => 'Máx. seguidas', 'Código' => 'Código', 'Por revisar' => 'Revisar', 'Solicitud' => 'N.º'];
        $weights = [];
        foreach ($headers as $i => $label) {
            $weights[] = match ($label) {
                'Fecha','Inicio','Fin','Último cierre' => 60,
                'Código' => 56,'Estudiante' => 135,'Aula','Última aula' => 120,
                'Nivel','Grado','Sección','Turno' => 75,'Criterios' => 105,
                'Horas registradas' => 100,'Registro','Revisión' => 60,
                'Estado o incidencia','Incidencia actual' => 90,
                'Justificada','Evento','Hora','Origen','Tipo' => 52,
                'Estado' => 79,'Cerrada' => 42,'Presencia %' => 64,
                default => count($headers) >= 10 ? 48 : max(40,($widths[$i] ?? 15) * 3)
            };
        }
        $labels = array_map(fn ($v) => $names[$v] ?? $v,$headers);
        $this->table($name.(! $rows ? ' · sin registros' : ''),$labels,$rows,$weights,$landscape);
    }

    public function bytes(): string
    {
        return $this->doc->bytes($this->generated);
    }
}
