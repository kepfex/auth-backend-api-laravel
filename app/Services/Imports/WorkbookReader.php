<?php

namespace App\Services\Imports;

use Generator;
use UnexpectedValueException;
use XMLReader;
use ZipArchive;

/** Lee las hojas declaradas sin extraer archivos ni resolver enlaces externos. */
final class WorkbookReader
{
    private ZipArchive $zip;

    private array $strings = [];

    private function check(bool $ok, string $message = 'El libro no es una plantilla XLSX válida.'): void
    {
        if (! $ok) {
            throw new UnexpectedValueException($message);
        }
    }

    private function xml(string $path): XMLReader
    {
        $text = $this->zip->getFromName($path, 12582913);
        $this->check(is_string($text) && $text !== '' && strlen($text) <= 12582912 && ! str_contains($text, "\0") && stripos($text, '<!DOCTYPE') === false);
        $xml = new XMLReader;
        $this->check($xml->XML($text, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT));

        return $xml;
    }

    private function nodes(string $path): Generator
    {
        $xml = $this->xml($path);
        while ($xml->read()) {
            $this->check($xml->depth <= 40 && $xml->nodeType !== XMLReader::DOC_TYPE);
            if ($xml->nodeType === XMLReader::ELEMENT) {
                yield $xml;
            }
        }
        $this->check(! libxml_get_last_error());
        $xml->close();
    }

    public function rows(string $path, string $type): Generator
    {
        $this->strings = [];
        $this->zip = new ZipArchive;
        $this->check($this->zip->open($path, ZipArchive::RDONLY) === true);
        $old = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $this->check($this->zip->numFiles <= 200);
            $bytes = 0;
            for ($i = 0; $i < $this->zip->numFiles; $i++) {
                $entry = $this->zip->statIndex($i);
                $bytes += $entry['size'];
                $this->check($entry['size'] <= 12582912 && $bytes <= 41943040, 'El contenido descomprimido supera el límite permitido.');
                $this->check(! preg_match('~(vbaProject|externalLinks|embeddings|activeX|\.bin$)~i', $entry['name']), 'El libro contiene macros, vínculos u objetos. Usa la plantilla original.');
            }
            $rels = [];
            foreach ($this->nodes('xl/_rels/workbook.xml.rels') as $x) {
                if ($x->localName === 'Relationship' && str_ends_with((string) $x->getAttribute('Type'), '/worksheet')) {
                    $target = preg_replace('~^/xl/~', '', $x->getAttribute('Target'));
                    $this->check((bool) preg_match('~^worksheets/[a-z0-9_-]+\.xml$~iD', $target));
                    $rels[$x->getAttribute('Id')] = 'xl/'.$target;
                }
            }
            $sheets = [];
            foreach ($this->nodes('xl/workbook.xml') as $x) {
                if ($x->localName !== 'sheet') {
                    continue;
                }
                $name = $x->getAttribute('name');
                $id = $x->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $this->check(isset($rels[$id]) && ! isset($sheets[$name]));
                $sheets[$name] = $rels[$id];
            }
            $this->check(count(array_unique($sheets)) === count($sheets));
            $expected = SchoolTemplate::TYPES[$type];
            $this->check(! array_diff($expected, array_keys($sheets)) && ! array_diff(array_keys($sheets), $expected, ['Guía', 'Aulas']), 'Las hojas no corresponden a la plantilla seleccionada.');
            if ($this->zip->locateName('xl/sharedStrings.xml') !== false) {
                $index = -1;
                foreach ($this->nodes('xl/sharedStrings.xml') as $x) {
                    if ($x->localName === 'si') {
                        $this->check(++$index < 150000);
                        $this->strings[$index] = '';
                    } elseif ($x->localName === 't') {
                        $this->check($index >= 0);
                        $this->strings[$index] .= $x->readString();
                        $this->check(strlen($this->strings[$index]) <= 2000);
                    }
                }
            }
            foreach ($expected as $sheet) {
                yield from $this->sheet($sheet, $sheets[$sheet]);
            }
        } finally {
            $this->zip->close();
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }
    }

    private function sheet(string $sheet, string $path): Generator
    {
        $headers = SchoolTemplate::headers($sheet);
        $last = 0;
        $header = false;
        foreach ($this->nodes($path) as $xml) {
            if ($xml->localName !== 'row') {
                continue;
            }
            $n = (int) $xml->getAttribute('r');
            $this->check($n > $last && $n <= 5004, "$sheet admite hasta 5000 filas de datos en orden.");
            $last = $n;
            if ($n < 4 || $xml->isEmptyElement) {
                continue;
            }
            $values = array_fill(0, count($headers), '');
            $errors = [];
            $seen = [];
            $depth = $xml->depth;
            while ($xml->read() && $xml->depth > $depth) {
                if ($xml->nodeType !== XMLReader::ELEMENT || $xml->localName !== 'c') {
                    continue;
                }
                $ref = $xml->getAttribute('r');
                if ($xml->isEmptyElement) {
                    continue;
                }
                $this->check((bool) preg_match('/^([A-Z]+)'.$n.'$/D', $ref, $m));
                $i = strlen($m[1]) === 1 ? ord($m[1]) - 65 : 100;
                $kind = $xml->getAttribute('t');
                $v = '';
                $level = $xml->depth;
                while ($xml->read() && $xml->depth > $level) {
                    if ($xml->nodeType !== XMLReader::ELEMENT) {
                        continue;
                    }
                    if ($xml->localName === 'f') {
                        $errors[] = "$ref contiene una fórmula. Pega solo valores.";
                    }
                    if (in_array($xml->localName, ['v', 't'], true)) {
                        $v .= $xml->readString();
                    }
                    $this->check(strlen($v) <= 2000, "La celda $ref es demasiado extensa.");
                }
                if ($kind === 's') {
                    $this->check(ctype_digit($v) && isset($this->strings[(int) $v]));
                    $v = $this->strings[(int) $v];
                }
                if ($kind === 'e') {
                    $errors[] = "$ref contiene un error de Excel.";
                }
                if (trim($v) === '') {
                    continue;
                }
                $this->check(isset($headers[$i]) && ! isset($seen[$i]), "Revisa las columnas de $sheet, fila $n.");
                $seen[$i] = true;
                $values[$i] = trim($v);
            }
            if ($n === 4) {
                $this->check(! $errors && $values === $headers, "Los encabezados de $sheet deben coincidir con la fila 4 de la plantilla.");
                $header = true;
            } elseif ($errors || $seen) {
                $this->check($header, "Falta el encabezado de $sheet.");
                yield [$sheet, $n, $values, $errors];
            }
        }
        $this->check($header,"Falta el encabezado de $sheet.");
    }
}
