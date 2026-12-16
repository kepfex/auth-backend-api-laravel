<?php

namespace App\Services\Attendance\Reports;

use App\Models\InstitutionSetting;

final class AttendanceExport
{
    private const TITLES = ['daily' => 'Asistencia diaria', 'monthly' => 'Asistencia mensual', 'individual' => 'Historial del estudiante', 'incidents' => 'Tardanzas y faltas', 'justifications' => 'Justificaciones', 'statistics' => 'Estadísticas institucionales', 'risk' => 'Estudiantes en riesgo'];

    private const FLAGS = ['streak' => 'Faltas consecutivas', 'late' => 'Tardanzas', 'presence' => 'Baja presencia'];

    private const STATUS = ['pending' => 'Pendiente', 'approved' => 'Aprobada', 'rejected' => 'Rechazada', 'late' => 'Tardanza', 'early' => 'Salida anticipada', 'partial' => 'Parcial', 'absent' => 'Falta', 'present' => 'Presente', 'on_time' => 'A tiempo', 'unmatched' => 'Sin coincidencia'];

    private const METRICS = ['Cerradas', 'Completas', 'Parciales', 'Ausencias', 'Presencia %', 'Tardanzas', 'Salidas anticipadas', 'Faltas justificadas', 'Tardanzas justificadas', 'Pendientes', 'Por revisar'];

    private const LEGEND = AttendanceClassificationService::LEGEND + ['REV' => 'Por revisar'];

    private function measures(array $m): array
    {
        return [$m['closed'], $m['complete'], $m['partial'], $m['absent'], $m['percentages']['presence'], $m['incidents']['T'] + $m['incidents']['TJ'], $m['incidents']['SA'], $m['days']['FJ'], $m['incidents']['TJ'], $m['pending'], $m['review_count']];
    }

    private function symbol(?array $cell): ?string
    {
        if (! $cell) {
            return null;
        }
        $codes = array_unique($cell['incidents']);
        if (! $codes || $cell['code'] !== 'A') {
            array_unshift($codes, $cell['code']);
        }

        return implode('+', $codes);
    }

    private function room(array $r): string
    {
        return $r['level'].' · '.$r['grade'].' '.$r['section'].' · '.$r['shift'];
    }

    private function filters(array $q, array $rooms): array
    {
        $labels = ['educational_level_id' => 'Nivel', 'grade_id' => 'Grado', 'grade_section_id' => 'Aula', 'shift' => 'Turno', 'status' => 'Estado', 'kind' => 'Tipo de incidencia', 'justified' => 'Justificación', 'minimum' => 'Mínimo por estudiante', 'target' => 'Tipo de solicitud', 'q' => 'Búsqueda', 'criterion' => 'Criterio', 'streak' => 'Faltas consecutivas', 'late' => 'Tardanzas sin justificar', 'presence' => 'Presencia inferior a (%)', 'min_days' => 'Mínimo de cierres'];
        $rows = [];
        foreach ($labels as $key => $label) {
            if (! isset($q[$key])) {
                continue;
            }
            $v = $q[$key];
            $rows[] = [$label, match ($key) {
                'educational_level_id' => collect($rooms)->firstWhere('level_id', $v)['level'],
                'grade_id' => collect($rooms)->firstWhere('grade_id', $v)['grade'],
                'grade_section_id' => $this->room($rooms[$v]),
                'status' => self::STATUS[$v] ?? self::LEGEND[$v] ?? $v,
                'kind' => $v === 'T' ? 'Tardanzas' : 'Faltas',
                'target' => $v === 'day' ? 'Jornada' : 'Marcación',
                'justified' => $v ? 'Justificadas' : 'Sin justificar',
                'criterion' => self::FLAGS[$v],
                default => $v,
            }];
        }

        return $rows;
    }

    public function build(string $report, array $data, array $q, ?string $period, bool $pdf): string
    {
        $rooms = array_column($data['rooms'] ?? [], null, 'id');
        $room = fn ($id) => $this->room($rooms[$id]);
        $year = isset($data['years']) ? collect($data['years'])->firstWhere('id', $data['year_id'])['name'] :
            ($report === 'monthly' ? $rooms[$q['grade_section_id']]['year'] : collect($rooms)->firstWhere('year_id', $data['year_id'])['year']);
        $dates = $data['date'] ?? $data['month'] ?? $period ?? (isset($data['from']) ? $data['from'].' — '.$data['to'] : 'Año completo');
        $school = InstitutionSetting::find(InstitutionSetting::SINGLETON_ID);
        $writer = $pdf ? PdfBook::class : ExcelBook::class;
        $book = new $writer($school?->name ?: 'Sistema de asistencia escolar', self::TITLES[$report], $year.'   |   '.$dates.'   |   '.($data['scope'] === 'assigned' ? 'Aulas asignadas' : 'Institucional'));
        $r = $data['result'] ?? $data['matrix'] ?? $data['profile'];
        $items = $r['items'] ?? [];
        $notes = [['Generado en Lima', now('America/Lima')->format('d/m/Y H:i')]];
        if ($school?->modular_code) {
            $notes[] = ['Código modular', $school->modular_code];
        }
        if ($report === 'risk') {
            $q += $r['limits'];
        }
        if ($report === 'individual' && isset($q['educational_level_id'])) {
            $notes[] = ['Nivel', $data['level_name']];
            unset($q['educational_level_id']);
        }
        $notes = [...$notes, ...$this->filters($q, $rooms)];
        if ($report === 'individual') {
            $items = array_values(array_filter($r['days'], fn ($d) => ! $period || str_starts_with($d['date'], $period)));
            abort_if($period && ! $items, 404);
            $notes[] = ['Estudiante', $r['name']];
            $notes[] = ['Código', $r['student_code']];
            if ($period) {
                $m = new AttendanceMetrics;
                foreach ($items as $d) {
                    $m->add($d['code'] === 'REV' ? ['review' => 'revision'] : ['code' => $d['code'], 'incidents' => array_map(fn ($c) => ['code' => $c, 'justified' => false], $d['incidents'])]);
                }
                $r['metrics'] = $m->summary();
            }
        }
        if (isset($r['total'])) {
            $notes[] = [$report === 'justifications' ? 'Solicitudes' : 'Estudiantes', $r['total']];
        }
        if (isset($r['students'])) {
            $notes[] = ['Estudiantes', count($r['students'])];
        }
        foreach ($r['counts'] ?? $r['totals'] ?? [] as $key => $value) {
            $notes[] = [$report === 'risk' ? 'Estudiantes · '.self::FLAGS[$key] : (self::STATUS[$key] ?? self::LEGEND[$key]), $value];
        }
        if (isset($r['evaluated'])) {
            $notes[] = ['Evaluados con cierres', $r['evaluated']];
        }
        if (isset($r['metrics'])) {
            foreach ($this->measures($r['metrics']) as $i => $value) {
                $notes[] = [self::METRICS[$i], $i === 4 && $value === null ? 'Sin cierre' : $value];
            }
            $notes[] = ['Cálculo de presencia', 'Jornadas completas y parciales sobre jornadas cerradas válidas.'];
        }
        $book->sheet('Resumen', ['Indicador o filtro', 'Valor'], $notes, [35, 74]);
        if ($report === 'daily' || $report === 'individual') {
            $days = [];
            $marks = [];
            foreach ($items as $d) {
                $who = [$d['date'] ?? $data['date'], $d['student_code'] ?? $r['student_code'], $d['name'] ?? $r['name'], isset($d['room']) ? $this->room($d['room']) : $room($d['room_id'])];
                $days[] = [...$who, self::LEGEND[$d['code']], implode(', ', $d['incidents']), $d['closed'] ? 'Sí' : 'No', implode(' · ', array_column($d['marks'], 'time'))];
                foreach ($d['marks'] as $mark) {
                    $marks[] = [...$who, $mark['type'] === 'entry' ? 'Entrada' : 'Salida', $mark['time'], self::STATUS[$mark['status']] ?? $mark['status'], $mark['source'], $mark['justified'] ? 'Sí' : 'No'];
                }
            }
            $cols = ['Fecha', 'Código', 'Estudiante', 'Aula'];
            $book->sheet('Jornadas', [...$cols, 'Estado', 'Incidencias', 'Cerrada', 'Horas registradas'], $days, [16, 16, 38, 42, 28, 18, 14, 42]);
            $book->sheet('Marcaciones', [...$cols, 'Evento', 'Hora', 'Estado', 'Origen', 'Justificada'], $marks, [16, 16, 38, 42, 15, 14, 23, 20]);
        } elseif ($report === 'monthly') {
            $dates = array_column($r['columns'], 'date');
            $rows = [];
            foreach ($r['students'] as $s) {
                $line = [$s['student_code'], $s['name']];
                foreach ($dates as $date) {
                    $c = $s['cells'][$date] ?? null;
                    $line[] = $this->symbol($c);
                }
                $m = $s['metrics'];
                $rows[] = [...$line, $m['complete'], $m['days']['P'], $m['days']['PJ'], $m['days']['F'], $m['days']['FJ'], $m['pending'], $m['incidents']['T'], $m['incidents']['TJ'], $m['incidents']['SA'], $m['review_count'], $m['percentages']['presence']];
            }
            $book->sheet('Matriz', ['Código', 'Estudiante', ...array_map(fn ($date) => substr($date, 8, 2).'/'.substr($date, 5, 2), $dates), 'A', 'P', 'PJ', 'F', 'FJ', 'PE', 'T', 'TJ', 'SA', 'REV', 'Presencia %'], $rows, [16, 38, ...array_fill(0, count($dates), 10)], 2);
            $book->sheet('Por fecha', ['Fecha', 'Feriado', ...self::METRICS], array_map(fn ($c) => [$c['date'], $c['holiday'], ...$this->measures($c['metrics'])], $r['columns']), [16, 36]);
        } elseif ($report === 'statistics') {
            $book->sheet('Por fecha', ['Fecha', ...self::METRICS], array_map(fn ($d) => [$d['date'], ...$this->measures($d['metrics'])], $r['timeline']));
            $rows = [];
            foreach ($r['classrooms'] as $c) {
                $a = $rooms[$c['grade_section_id']];
                $rows[] = [$a['level'], $a['grade'], $a['section'], $a['shift'], ...$this->measures($c['metrics'])];
            }
            $book->sheet('Por aula', ['Nivel', 'Grado', 'Sección', 'Turno', ...self::METRICS], $rows, [22, 22, 22, 20]);
            foreach (['Nivel', 'Grado', 'Turno'] as $group) {
                $groups = [];
                foreach ($rows as $row) {
                    $key = match ($group) {
                        'Nivel' => $row[0], 'Grado' => $row[0].' · '.$row[1], 'Turno' => $row[3]
                    };
                    $groups[$key] ??= array_fill(0, count(self::METRICS), 0);
                    foreach (array_slice($row, 4) as $index => $value) {
                        if ($index !== 4) {
                            $groups[$key][$index] += $value;
                        }
                    }
                }
                $groupRows = [];
                foreach ($groups as $key => $values) {
                    $values[4] = $values[0] ? round(100 * ($values[1] + $values[2]) / $values[0], 2) : null;
                    $groupRows[] = [$key, ...$values];
                }
                $book->sheet('Por '.strtolower($group), [$group, ...self::METRICS], $groupRows, [38]);
            }
        } elseif ($report === 'justifications') {
            $rows = [];
            foreach ($items as $s) {
                $rows[] = [$s['date'], $s['id'], $s['student_code'], $s['name'], $room($s['room_id']), $s['target'] === 'mark' ? 'Marcación' : 'Jornada', self::STATUS[$s['incident']] ?? 'Sin dato', $s['time'], self::STATUS[$s['status']], $s['submitted_at'], $s['reviewed_at'], $s['closed'] ? 'Sí' : 'No'];
            }
            $book->sheet('Solicitudes', ['Fecha', 'Solicitud', 'Código', 'Estudiante', 'Aula', 'Tipo', 'Incidencia actual', 'Hora', 'Estado', 'Registro', 'Revisión', 'Cerrada'], $rows, [16, 14, 16, 38, 42, 18, 24, 14, 18, 24, 24]);
        } else {
            $rows = [];
            $events = [];
            foreach ($items as $s) {
                $who = [$s['student_code'], $s['name']];
                if ($report === 'risk') {
                    $rows[] = [...$who, $room($s['room_id']), $s['last_closed'], implode(' · ', array_map(fn ($flag) => self::FLAGS[$flag], $s['flags'])), $s['presence'], $s['closed'], $s['present'], $s['justified'], $s['late'], $s['streak'], $s['start'], $s['end'], $s['pending'], $s['review']];
                } else {
                    $rows[] = [...$who, $s['T'], $s['TJ'], $s['F'], $s['FJ'], $s['total']];
                }
                foreach ($s['events'] as $event) {
                    $events[] = [...$who, $event['date'], $room($event['room_id']), self::LEGEND[$event['code']], $event['late'] ?? (int) ($event['code'] === 'T')];
                }
            }
            $cols = $report === 'risk' ? ['Última aula', 'Último cierre', 'Criterios', 'Presencia %', 'Cerradas', 'Presentes', 'Faltas justificadas', 'Tardanzas sin justificar', 'Mayor secuencia', 'Inicio', 'Fin', 'Pendientes', 'Por revisar'] : ['T', 'TJ', 'F', 'FJ', 'Total'];
            $book->sheet('Estudiantes', ['Código', 'Estudiante', ...$cols], $rows, $report === 'risk' ? [16, 38, 42, 17, 46] : [16, 38]);
            $book->sheet('Incidencias', ['Código', 'Estudiante', 'Fecha', 'Aula', 'Estado o incidencia', 'Tardanzas sin justificar'], $events, [16, 38, 16, 42, 28]);
        }
        if (in_array($report, ['daily', 'monthly', 'individual', 'incidents'], true)) {
            $legend = [];
            if ($report === 'monthly') {
                $legend[] = ['+', 'Agrupa los estados e incidencias de una fecha. T, TJ y SA cuentan marcas individuales en los totales.'];
                $legend[] = ['Celda vacía', 'Sin datos disponibles en el período autorizado.'];
            }
            foreach (self::LEGEND as $key => $value) {
                $legend[] = [$key, $value];
            }
            $book->sheet('Leyenda',['Código', 'Significado'],$legend,[24, 72]);
        }

        return $book->bytes();
    }
}
