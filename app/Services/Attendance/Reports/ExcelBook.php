<?php

namespace App\Services\Attendance\Reports;

use Phar;
use PharData;
use RuntimeException;

/** Libro OOXML sin fórmulas ni enlaces. Los textos externos se escriben como inlineStr. */
final class ExcelBook
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const PACKAGE = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.';

    private array $sheets = [];

    public function __construct(private string $institution, private string $title, private string $period) {}

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
    }

    private function column(int $n): string
    {
        $letters = '';
        while ($n > 0) {
            $n--;
            $letters = chr(65 + $n % 26).$letters;
            $n = intdiv($n, 26);
        }

        return $letters;
    }

    private function cell(string $ref, mixed $v, int $style): string
    {
        if ($v === null) {
            return '<c r="'.$ref.'" s="'.$style.'"/>';
        }
        if (is_int($v) || is_float($v)) {
            return '<c r="'.$ref.'" s="'.$style.'"><v>'.$v.'</v></c>';
        }

        return '<c r="'.$ref.'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'.$this->escape((string) $v).'</t></is></c>';
    }

    public function sheet(string $name, array $headers, iterable $rows, array $widths = [], int $freeze = 0, ?array $inputLists = null, ?string $instructions = null): void
    {
        $last = $this->column(count($headers));
        $pane = $freeze ? 'bottomRight' : 'bottomLeft';
        $xml = '<worksheet xmlns="'.self::NS.'"><sheetViews><sheetView workbookViewId="0" showGridLines="0"><pane xSplit="'.$freeze.'" ySplit="4" topLeftCell="'.$this->column($freeze + 1).'5" activePane="'.$pane.'" state="frozen"/></sheetView></sheetViews><cols>';
        foreach ($headers as $i => $label) {
            $n = $i + 1;
            $width = $widths[$i] ?? max(14, mb_strlen($label) + 4);
            $xml .= '<col min="'.$n.'" max="'.$n.'" width="'.$width.'" customWidth="1"'.($inputLists !== null ? ' style="11"' : '').'/>';
        }
        $xml .= '</cols><sheetData>';
        foreach ([$this->institution, $this->title.'  ·  '.$name, $instructions ?? $this->period] as $i => $text) {
            $r = $i + 1;
            $xml .= '<row r="'.$r.'" ht="26" customHeight="1">'.$this->cell('A'.$r, $text, $r).'</row>';
        }
        $xml .= '<row r="4" ht="32" customHeight="1">';
        foreach ($headers as $i => $label) {
            $xml .= $this->cell($this->column($i + 1).'4', $label, 4);
        }
        $xml .= '</row>';
        $r = 4;
        foreach ($rows as $row) {
            $r++;
            $xml .= '<row r="'.$r.'" ht="33" customHeight="1">';
            foreach (array_values($row) as $i => $value) {
                $style = 5 + ($r % 2);
                if ((str_ends_with($headers[$i], '%') || ($name === 'Resumen' && $i === 1 && $row[0] === 'Presencia %')) && is_numeric($value)) {
                    $style += 2;
                    $value /= 100;
                } elseif (in_array($headers[$i], ['Fecha', 'Inicio', 'Fin', 'Último cierre'], true) && is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
                    $style += 4;
                    $value = strtotime($value.' UTC') / 86400 + 25569;
                }
                $xml .= $this->cell($this->column($i + 1).$r, $value, $style);
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData><autoFilter ref="A4:'.$last.$r.'"/><mergeCells count="3">';
        for ($i = 1; $i <= 3; $i++) {
            $xml .= '<mergeCell ref="A'.$i.':'.$last.$i.'"/>';
        }
        $xml .= '</mergeCells>';
        if ($inputLists) {
            $xml .= '<dataValidations count="'.count($inputLists).'">';
            foreach ($inputLists as $index => $options) {
                $col = $this->column($index + 1);
                $xml .= '<dataValidation type="list" allowBlank="1" showErrorMessage="1" sqref="'.$col.'5:'.$col.'5004"><formula1>"'.$this->escape(implode(',', $options)).'"</formula1></dataValidation>';
            }
            $xml .= '</dataValidations>';
        }
        $this->sheets[$name] = $xml.'<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>';
    }

    private function styles(): string
    {
        $xml = '<styleSheet xmlns="'.self::NS.'"><numFmts count="1"><numFmt numFmtId="164" formatCode="dd/mm/yyyy"/></numFmts><fonts count="4">';
        foreach ([['FF20324C', 10], ['FFFFFFFF', 14], ['FFFFFFFF', 11], ['FF394F72', 10]] as $i => [$color,$size]) {
            $xml .= '<font>'.($i === 1 || $i === 2 ? '<b/>' : '').'<sz val="'.$size.'"/><color rgb="'.$color.'"/><name val="Calibri"/></font>';
        }
        $xml .= '</fonts><fills count="7"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>';
        foreach (['182E53', '4046A8', 'E8EEFA', '11736D', 'F1F6FC'] as $color) {
            $xml .= '<fill><patternFill patternType="solid"><fgColor rgb="FF'.$color.'"/><bgColor indexed="64"/></patternFill></fill>';
        }
        $xml .= '</fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="12">';
        foreach ([[0, 0, 0], [1, 2, 0], [2, 3, 0], [3, 4, 0], [2, 5, 0], [0, 6, 0], [0, 0, 0], [0, 6, 10], [0, 0, 10], [0, 6, 164], [0, 0, 164], [0, 0, 49]] as [$font,$fill,$format]) {
            $xml .= '<xf xfId="0" fontId="'.$font.'" fillId="'.$fill.'" borderId="0" numFmtId="'.$format.'" applyNumberFormat="1" applyFill="1" applyFont="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>';
        }

        return $xml.'</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }

    public function bytes(): string
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'attendance-'.bin2hex(random_bytes(16));
        if (! mkdir($dir, 0700)) {
            throw new RuntimeException('No se pudo crear el directorio temporal.');
        }
        $file = $dir.DIRECTORY_SEPARATOR.'book.zip';
        try {
            $zip = new PharData($file);
            $zip->startBuffering();
            $zip['_rels/.rels'] = '<Relationships xmlns="'.self::PACKAGE.'"><Relationship Id="rId1" Type="'.self::REL.'/officeDocument" Target="xl/workbook.xml"/></Relationships>';
            $zip['xl/styles.xml'] = $this->styles();
            $types = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="'.self::MIME.'sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="'.self::MIME.'styles+xml"/>';
            $workbook = '<workbook xmlns="'.self::NS.'" xmlns:r="'.self::REL.'"><sheets>';
            $rels = '<Relationships xmlns="'.self::PACKAGE.'"><Relationship Id="styles" Type="'.self::REL.'/styles" Target="styles.xml"/>';
            $i = 0;
            foreach ($this->sheets as $name => $sheet) {
                $i++;
                $part = 'worksheets/sheet'.$i.'.xml';
                $workbook .= '<sheet name="'.$this->escape($name).'" sheetId="'.$i.'" r:id="rId'.$i.'"/>';
                $types .= '<Override PartName="/xl/'.$part.'" ContentType="'.self::MIME.'worksheet+xml"/>';
                $rels .= '<Relationship Id="rId'.$i.'" Type="'.self::REL.'/worksheet" Target="'.$part.'"/>';
                $zip['xl/'.$part] = $sheet;
            }
            $zip['xl/workbook.xml'] = $workbook.'</sheets></workbook>';
            $zip['xl/_rels/workbook.xml.rels'] = $rels.'</Relationships>';
            $zip['[Content_Types].xml'] = $types.'</Types>';
            $zip->stopBuffering();
            if (extension_loaded('zlib')) {
                $zip->compressFiles(Phar::GZ);
            }

            return file_get_contents($file);
        } finally {
            unset($zip);
            if (is_file($file)) {
                Phar::unlinkArchive($file);
            }
            rmdir($dir);
        }
    }
}
