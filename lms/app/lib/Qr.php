<?php
declare(strict_types=1);

namespace Lms;

/**
 * A small QR Code encoder (ISO/IEC 18004), written for this project so the host needs no Composer package.
 * Byte mode, error correction level M, versions 1 to 10 (up to 213 bytes), which is plenty for a certificate URL.
 * Verified in tests/cases/QrTest.php against a reference decoder's expectations (structure) and, offline, against OpenCV.
 */
final class Qr
{
    /** version => [ecc codewords per block, [[blocks, data codewords per block], ...]] for level M */
    private const BLOCKS = [
        1 => [10, [[1, 16]]], 2 => [16, [[1, 28]]], 3 => [26, [[1, 44]]], 4 => [18, [[2, 32]]], 5 => [24, [[2, 43]]],
        6 => [16, [[4, 27]]], 7 => [18, [[4, 31]]], 8 => [22, [[2, 38], [2, 39]]], 9 => [22, [[3, 36], [2, 37]]], 10 => [26, [[4, 43], [1, 44]]],
    ];
    private const ALIGN = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
    ];

    /** @return array<int,array<int,bool>> rows of modules, true = dark, without the quiet zone */
    public static function matrix(string $text): array
    {
        $bytes = array_values(unpack('C*', $text) ?: []);
        $version = 0;
        foreach (self::BLOCKS as $v => [$ec, $groups]) {
            $data = 0;
            foreach ($groups as [$n, $k]) {
                $data += $n * $k;
            }
            $lenBits = $v <= 9 ? 8 : 16;
            if (4 + $lenBits + 8 * count($bytes) <= 8 * $data) {
                $version = $v;
                break;
            }
        }
        if ($version === 0) {
            throw new \InvalidArgumentException('Text is too long for the QR encoder (limit 213 bytes).');
        }
        $codewords = self::interleave($version, self::dataCodewords($version, $bytes));
        $size = 17 + 4 * $version;
        $dark = array_fill(0, $size, array_fill(0, $size, false));
        $fn = array_fill(0, $size, array_fill(0, $size, false));
        self::drawFunctionPatterns($version, $size, $dark, $fn);
        self::placeData($size, $codewords, $dark, $fn);

        $bestMask = 0;
        $bestScore = PHP_INT_MAX;
        for ($m = 0; $m < 8; $m++) {
            $t = self::applyMask($size, $dark, $fn, $m);
            self::drawFormat($size, $t, $m);
            $score = self::penalty($size, $t);
            if ($score < $bestScore) {
                $bestScore = $score;
                $bestMask = $m;
            }
        }
        $out = self::applyMask($size, $dark, $fn, $bestMask);
        self::drawFormat($size, $out, $bestMask);
        return $out;
    }

    /** SVG with a quiet zone of $quiet modules; no GD needed. */
    public static function svg(string $text, string $fg = '#000000', string $bg = '#ffffff', int $quiet = 2): string
    {
        $m = self::matrix($text);
        $n = count($m);
        $d = '';
        foreach ($m as $y => $row) {
            $x = 0;
            while ($x < $n) {
                if ($row[$x]) {
                    $start = $x;
                    while ($x < $n && $row[$x]) {
                        $x++;
                    }
                    $d .= 'M' . ($start + $quiet) . ' ' . ($y + $quiet) . 'h' . ($x - $start) . 'v1h-' . ($x - $start) . 'z';
                } else {
                    $x++;
                }
            }
        }
        $total = $n + 2 * $quiet;
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $total . ' ' . $total . '" shape-rendering="crispEdges" role="img" aria-label="QR code">'
            . '<rect width="' . $total . '" height="' . $total . '" fill="' . $bg . '"/><path d="' . $d . '" fill="' . $fg . '"/></svg>';
    }

    /** @param int[] $bytes @return int[] */
    private static function dataCodewords(int $version, array $bytes): array
    {
        $capacity = 0;
        foreach (self::BLOCKS[$version][1] as [$n, $k]) {
            $capacity += $n * $k;
        }
        $bits = '0100' . str_pad(decbin(count($bytes)), $version <= 9 ? 8 : 16, '0', STR_PAD_LEFT);
        foreach ($bytes as $b) {
            $bits .= str_pad(decbin($b), 8, '0', STR_PAD_LEFT);
        }
        $bits .= str_repeat('0', min(4, $capacity * 8 - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
        $cw = [];
        for ($i = 0; $i < strlen($bits); $i += 8) {
            $cw[] = bindec(substr($bits, $i, 8));
        }
        for ($pad = 0xEC; count($cw) < $capacity; $pad ^= 0xEC ^ 0x11) {
            $cw[] = $pad;
        }
        return $cw;
    }

    /** @param int[] $data @return int[] */
    private static function interleave(int $version, array $data): array
    {
        [$eccLen, $groups] = self::BLOCKS[$version];
        $blocks = [];
        $pos = 0;
        foreach ($groups as [$n, $k]) {
            for ($i = 0; $i < $n; $i++) {
                $blocks[] = array_slice($data, $pos, $k);
                $pos += $k;
            }
        }
        $gen = self::generator($eccLen);
        $ecc = array_map(static fn(array $b) => self::remainder($b, $gen), $blocks);
        $out = [];
        $maxData = max(array_map('count', $blocks));
        for ($i = 0; $i < $maxData; $i++) {
            foreach ($blocks as $b) {
                if ($i < count($b)) {
                    $out[] = $b[$i];
                }
            }
        }
        for ($i = 0; $i < $eccLen; $i++) {
            foreach ($ecc as $e) {
                $out[] = $e[$i];
            }
        }
        return $out;
    }

    private static function mul(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($y >> $i) & 1) * $x;
        }
        return $z;
    }

    /** @return int[] coefficients without the leading 1 */
    private static function generator(int $degree): array
    {
        $r = array_fill(0, $degree, 0);
        $r[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $r[$j] = self::mul($r[$j], $root);
                if ($j + 1 < $degree) {
                    $r[$j] ^= $r[$j + 1];
                }
            }
            $root = self::mul($root, 0x02);
        }
        return $r;
    }

    /** @param int[] $data @param int[] $gen @return int[] */
    private static function remainder(array $data, array $gen): array
    {
        $r = array_fill(0, count($gen), 0);
        foreach ($data as $b) {
            $factor = $b ^ array_shift($r);
            $r[] = 0;
            foreach ($gen as $i => $coef) {
                $r[$i] ^= self::mul($coef, $factor);
            }
        }
        return $r;
    }

    private static function drawFunctionPatterns(int $version, int $size, array &$dark, array &$fn): void
    {
        $set = static function (int $x, int $y, bool $d) use (&$dark, &$fn, $size): void {
            if ($x >= 0 && $y >= 0 && $x < $size && $y < $size) {
                $dark[$y][$x] = $d;
                $fn[$y][$x] = true;
            }
        };
        for ($i = 0; $i < $size; $i++) {
            $set(6, $i, $i % 2 === 0);
            $set($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $dist = max(abs($dx), abs($dy));
                    $set($cx + $dx, $cy + $dy, $dist !== 2 && $dist !== 4);
                }
            }
        }
        $pos = self::ALIGN[$version];
        $n = count($pos);
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $n - 1) || ($i === $n - 1 && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $set($pos[$i] + $dx, $pos[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        // reserve the format areas (drawn per mask) and draw the version information
        self::drawFormat($size, $dark, 0, $fn);
        if ($version >= 7) {
            $rem = $version;
            for ($i = 0; $i < 12; $i++) {
                $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            }
            $bits = ($version << 12) | $rem;
            for ($i = 0; $i < 18; $i++) {
                $bit = (($bits >> $i) & 1) === 1;
                $a = $size - 11 + $i % 3;
                $b = intdiv($i, 3);
                $set($a, $b, $bit);
                $set($b, $a, $bit);
            }
        }
    }

    /** Draws both copies of the format information (level M). With $fn given it also marks the cells as function modules. */
    private static function drawFormat(int $size, array &$dark, int $mask, ?array &$fn = null): void
    {
        $data = $mask; // level M = 00, so the five data bits are the mask number
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $bit = static fn(int $i): bool => (($bits >> $i) & 1) === 1;
        $set = static function (int $x, int $y, bool $d) use (&$dark, &$fn): void {
            $dark[$y][$x] = $d;
            if ($fn !== null) {
                $fn[$y][$x] = true;
            }
        };
        for ($i = 0; $i <= 5; $i++) {
            $set(8, $i, $bit($i));
        }
        $set(8, 7, $bit(6));
        $set(8, 8, $bit(7));
        $set(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $set(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $set($size - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $set(8, $size - 15 + $i, $bit($i));
        }
        $set(8, $size - 8, true);
    }

    /** @param int[] $codewords */
    private static function placeData(int $size, array $codewords, array &$dark, array $fn): void
    {
        $bits = '';
        foreach ($codewords as $c) {
            $bits .= str_pad(decbin($c), 8, '0', STR_PAD_LEFT);
        }
        $i = 0;
        $total = strlen($bits);
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $size; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $size - 1 - $vert : $vert;
                    if (!$fn[$y][$x] && $i < $total) {
                        $dark[$y][$x] = $bits[$i] === '1';
                        $i++;
                    }
                }
            }
        }
    }

    private static function applyMask(int $size, array $dark, array $fn, int $m): array
    {
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($fn[$y][$x]) {
                    continue;
                }
                $invert = match ($m) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    default => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                };
                if ($invert) {
                    $dark[$y][$x] = !$dark[$y][$x];
                }
            }
        }
        return $dark;
    }

    private static function penalty(int $size, array $d): int
    {
        $score = 0;
        // rule 1 (runs of five or more) and rule 3 (finder-like 1:1:3:1:1 with four light modules), rows then columns
        for ($pass = 0; $pass < 2; $pass++) {
            for ($a = 0; $a < $size; $a++) {
                $line = '';
                $run = 1;
                for ($b = 0; $b < $size; $b++) {
                    $cur = $pass === 0 ? $d[$a][$b] : $d[$b][$a];
                    $line .= $cur ? '1' : '0';
                    if ($b > 0) {
                        $prev = $pass === 0 ? $d[$a][$b - 1] : $d[$b - 1][$a];
                        if ($cur === $prev) {
                            $run++;
                            if ($run === 5) {
                                $score += 3;
                            } elseif ($run > 5) {
                                $score++;
                            }
                        } else {
                            $run = 1;
                        }
                    }
                }
                $score += 40 * (substr_count($line, '000010111010') + substr_count($line, '010111010000')) ;
            }
        }
        // rule 2: 2x2 blocks of one colour
        for ($y = 0; $y < $size - 1; $y++) {
            for ($x = 0; $x < $size - 1; $x++) {
                if ($d[$y][$x] === $d[$y][$x + 1] && $d[$y][$x] === $d[$y + 1][$x] && $d[$y][$x] === $d[$y + 1][$x + 1]) {
                    $score += 3;
                }
            }
        }
        // rule 4: balance of dark and light
        $dark = 0;
        foreach ($d as $row) {
            $dark += count(array_filter($row));
        }
        $total = $size * $size;
        $k = (int) ceil(abs($dark * 20 - $total * 10) / $total) - 1;
        return $score + 10 * max(0, $k);
    }
}
