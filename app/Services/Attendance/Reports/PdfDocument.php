<?php

namespace App\Services\Attendance\Reports;

/** Páginas A4 con texto seleccionable. Todas las coordenadas se expresan en puntos. */
final class PdfDocument
{
    private array $pages = [];

    private string $content = '';

    public int $width = 0;

    public int $height = 0;

    // Anchos de Helvetica y Helvetica Bold en milésimas de em, espacio hasta ASCII 126.
    private const WIDTHS = [[278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584], [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584]];

    public function start(bool $landscape): void
    {
        $this->commit();
        [$this->width,$this->height] = $landscape ? [842, 595] : [595, 842];
    }

    private function commit(): void
    {
        if ($this->width) {
            $this->pages[] = [$this->width, $this->height, $this->content];
            $this->content = '';
        }
    }

    public function rect(float $x, float $top, float $w, float $h, string $color): void
    {
        $this->content .= sprintf("%s rg %.2F %.2F %.2F %.2F re f\n", $color, $x, $this->height - $top - $h, $w, $h);
    }

    public static function encode(string $value): string
    {
        $value = preg_replace('/[\x00-\x20]+/u', ' ', $value);

        return iconv('UTF-8', 'Windows-1252//TRANSLIT', trim($value));
    }

    public static function measure(string $bytes, float $size, bool $bold = false): float
    {
        $sum = 0;
        $widths = self::WIDTHS[(int) $bold];
        for ($i = 0; $i < strlen($bytes); $i++) {
            $sum += $widths[ord($bytes[$i]) - 32] ?? 1000;
        }

        return $size * $sum / 1000;
    }

    public static function lines(string $value, float $width, float $size, bool $bold = false): array
    {
        $result = [];
        $line = '';
        foreach (explode(' ', self::encode($value)) as $word) {
            $candidate = $line === '' ? $word : $line.' '.$word;
            if (self::measure($candidate, $size, $bold) <= $width) {
                $line = $candidate;

                continue;
            }
            if ($line !== '') {
                $result[] = $line;
            }
            $line = '';
            foreach (str_split($word) as $letter) {
                if ($line !== '' && self::measure($line.$letter, $size, $bold) > $width) {
                    $result[] = $line;
                    $line = '';
                }
                $line .= $letter;
            }
        }
        $result[] = $line;

        return $result;
    }

    public function text(float $x, float $top, string $bytes, float $size, string $color, bool $bold = false): void
    {
        // Las cadenas hexadecimales impiden interpretar el contenido como operadores PDF.
        $this->content .= sprintf("BT /F%d %.2F Tf %s rg %.2F %.2F Td <%s> Tj ET\n", $bold ? 2 : 1, $size, $color, $x, $this->height - $top, bin2hex($bytes));
    }

    public function bytes(string $generated): string
    {
        $this->commit();
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'];
        $kids = [];
        $total = count($this->pages);
        foreach ($this->pages as $i => [$w,$h,$body]) {
            $this->height = $h;
            $this->content = $body;
            $this->rect(30, $h - 35, $w - 60, 0.7, '0.82 0.86 0.91');
            $this->text(30, $h - 19, self::encode('Uso interno   ·   Generado en Lima el '.$generated), 8, '0.27 0.34 0.45');
            $this->text($w - 130, $h - 19, self::encode('Página '.($i + 1).' de '.$total), 8, '0.12 0.19 0.33', true);
            $stream = $this->content;
            $filter = '';
            if (function_exists('gzcompress')) {
                $stream = gzcompress($stream, 5);
                $filter = '/Filter /FlateDecode';
            }
            $id = 5 + 2 * $i;
            $kids[] = $id.' 0 R';
            $objects[$id] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.$w.' '.$h.'] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '.($id + 1).' 0 R >>';
            $objects[$id + 1] = '<< '.$filter.' /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Count '.$total.' /Kids ['.implode(' ', $kids).'] >>';
        $pdf = "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n";
        $size = count($objects) + 1;
        $xref = "xref\n0 ".$size."\n0000000000 65535 f \n";
        foreach ($objects as $id => $object) {
            $xref .= sprintf("%010d 00000 n \n",strlen($pdf));
            $pdf .= $id." 0 obj\n".$object."\nendobj\n";
        }

        return $pdf.$xref."trailer\n<< /Size ".$size." /Root 1 0 R >>\nstartxref\n".strlen($pdf)."\n%%EOF\n";
    }
}
