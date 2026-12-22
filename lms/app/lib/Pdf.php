<?php
declare(strict_types=1);

namespace Lms;

/** A one-page PDF writer (no library needed): a JPEG filling the page plus optional vector squares (the QR code), and a text letter writer. */
final class Pdf
{
    /**
     * Landscape A4 page showing the certificate image, with the QR code drawn as vector squares on top so it stays sharp at any print size.
     * @param array{x:float,y:float,size:float,matrix:array<int,array<int,bool>>,quiet:int,color:string}|null $qr box in image pixels
     */
    public static function certificate(string $jpeg, int $imgW, int $imgH, ?array $qr, string $title, string $author = 'Ethioware EdTech Initiative'): string
    {
        $pw = 841.89;
        $ph = 595.28;
        $content = sprintf("q %.2F 0 0 %.2F 0 0 cm /Im0 Do Q\n", $pw, $ph);
        if ($qr !== null) {
            $n = count($qr['matrix']);
            $scale = $pw / $imgW;
            $cell = $qr['size'] / ($n + 2 * $qr['quiet']);
            [$r, $g, $b] = self::rgb($qr['color']);
            $content .= sprintf("%.3F %.3F %.3F rg\n", $r, $g, $b);
            foreach ($qr['matrix'] as $y => $row) {
                $x = 0;
                while ($x < $n) {
                    if ($row[$x]) {
                        $start = $x;
                        while ($x < $n && $row[$x]) {
                            $x++;
                        }
                        $px = ($qr['x'] + ($start + $qr['quiet']) * $cell) * $scale;
                        $py = $ph - ($qr['y'] + ($y + $qr['quiet'] + 1) * $cell) * $scale;
                        $content .= sprintf("%.3F %.3F %.3F %.3F re f\n", $px, $py, ($x - $start) * $cell * $scale + 0.15, $cell * $scale + 0.15);
                    } else {
                        $x++;
                    }
                }
            }
        }
        $objs = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /XObject << /Im0 4 0 R >> >> /Contents 5 0 R >>', $pw, $ph),
            4 => ['<< /Type /XObject /Subtype /Image /Width ' . $imgW . ' /Height ' . $imgH . ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen($jpeg) . ' >>', $jpeg],
            5 => ['<< /Length ' . strlen($content) . ' >>', $content],
            6 => '<< /Title ' . self::str($title) . ' /Author ' . self::str($author) . ' /Producer (Ethioware LMS) >>',
        ];
        return self::assemble($objs);
    }

    /**
     * Plain letter on A4 portrait: letterhead lines at the top, then wrapped paragraphs. Latin text only (Helvetica, WinAnsi).
     * @param string[] $letterhead @param string[] $paragraphs @param string[] $footer
     */
    public static function letter(array $letterhead, array $paragraphs, array $footer, string $title): string
    {
        $pw = 595.28;
        $ph = 841.89;
        $left = 72.0;
        $width = $pw - 2 * $left;
        $pages = [];
        $cur = '';
        $y = $ph - 72;
        $newPage = static function () use (&$pages, &$cur, &$y, $ph): void {
            $pages[] = $cur;
            $cur = '';
            $y = $ph - 72;
        };
        $line = static function (string $text, float $size, bool $bold, float $leading) use (&$cur, &$y, $left): void {
            $cur .= sprintf("BT /%s %.1F Tf %.2F %.2F Td %s Tj ET\n", $bold ? 'F2' : 'F1', $size, $left, $y, self::winAnsi($text));
            $y -= $leading;
        };
        foreach ($letterhead as $i => $l) {
            $line($l, $i === 0 ? 15 : 10, $i === 0, $i === 0 ? 20 : 13);
        }
        $y -= 18;
        foreach ($paragraphs as $p) {
            if (trim($p) === '') {
                $y -= 8;
                continue;
            }
            foreach (self::wrap($p, $width, 11) as $w) {
                if ($y < 90) {
                    $newPage();
                }
                $line($w, 11, false, 15);
            }
            $y -= 7;
        }
        foreach ($footer as $f) {
            if ($y < 90) {
                $newPage();
            }
            $line($f, 9, false, 12);
        }
        $pages[] = $cur;
        $objs = [1 => '<< /Type /Catalog /Pages 2 0 R >>'];
        $kids = [];
        $n = 3;
        $objs[$n] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[$n + 1] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $n = 5;
        foreach ($pages as $content) {
            $pageNo = $n++;
            $contentNo = $n++;
            $kids[] = $pageNo . ' 0 R';
            $objs[$pageNo] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', $pw, $ph, $contentNo);
            $objs[$contentNo] = ['<< /Length ' . strlen($content) . ' >>', $content];
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        $objs[$n] = '<< /Title ' . self::str($title) . ' /Author (Ethioware EdTech Initiative) /Producer (Ethioware LMS) >>';
        ksort($objs);
        return self::assemble($objs, $n);
    }

    /** @param array<int,string|array{0:string,1:string}> $objs */
    private static function assemble(array $objs, ?int $infoObj = null): string
    {
        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        $max = max(array_keys($objs));
        for ($i = 1; $i <= $max; $i++) {
            $offsets[$i] = strlen($out);
            $o = $objs[$i] ?? '<< >>';
            if (is_array($o)) {
                $out .= "$i 0 obj\n{$o[0]}\nstream\n{$o[1]}\nendstream\nendobj\n";
            } else {
                $out .= "$i 0 obj\n$o\nendobj\n";
            }
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) {
            $out .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $info = $infoObj ?? 6;
        return $out . "trailer\n<< /Size " . ($max + 1) . ' /Root 1 0 R /Info ' . $info . " 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }

    /** @return string[] */
    private static function wrap(string $text, float $width, float $size): array
    {
        $lines = [];
        $line = '';
        $words = [];
        foreach (preg_split('/\s+/', trim($text)) ?: [] as $word) {
            // A web address longer than the line is cut into pieces rather than running off the page.
            while (self::textWidth($word, $size) > $width) {
                $n = mb_strlen($word) - 1;
                while ($n > 1 && self::textWidth(mb_substr($word, 0, $n), $size) > $width) {
                    $n--;
                }
                $words[] = mb_substr($word, 0, $n);
                $word = mb_substr($word, $n);
            }
            $words[] = $word;
        }
        foreach ($words as $word) {
            $try = $line === '' ? $word : $line . ' ' . $word;
            if ($line !== '' && self::textWidth($try, $size) > $width) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $try;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }
        return $lines;
    }

    /** Rough Helvetica width: good enough for wrapping (average 0.5 em, narrower for common letters). */
    private static function textWidth(string $s, float $size): float
    {
        $w = 0.0;
        foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            $w += match (true) {
                strpos(' iljtfI.,;:\'!|', $ch) !== false => 0.28,
                strpos('mwMW', $ch) !== false => 0.83,
                ctype_upper($ch) => 0.67,
                default => 0.53,
            };
        }
        return $w * $size;
    }

    /** @return array{0:float,1:float,2:float} */
    private static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        return [hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255];
    }

    private static function str(string $s): string
    {
        return self::winAnsi($s);
    }

    /** A PDF literal string in WinAnsi; characters outside it become '?'. */
    private static function winAnsi(string $s): string
    {
        $s = strtr($s, ["\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"', "\u{2013}" => '-', "\u{2014}" => '-', "\u{2026}" => '...']);
        $conv = function_exists('mb_convert_encoding') ? mb_convert_encoding($s, 'Windows-1252', 'UTF-8') : preg_replace('/[^\x20-\x7E]/', '?', $s);
        return '(' . strtr((string) $conv, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '']) . ')';
    }
}
