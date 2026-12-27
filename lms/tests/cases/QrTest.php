<?php
declare(strict_types=1);

use Lms\Qr;
use Lms\Tests\T;

T::suite('QR encoder');

// golden hashes of matrices that were decoded back to their text with OpenCV when this encoder was written
$hash = static fn(string $t): string => md5(implode('', array_map(static fn(array $r) => implode('', array_map(static fn(bool $b) => $b ? '1' : '0', $r)), Qr::matrix($t))));
T::eq('8eea78128738c344142bee71769a4834', $hash('HELLO'), 'HELLO encodes to the verified pattern');
T::eq('f382c0a1157a7392d98f4dc27b3d054f', $hash('https://ethioware.org/SEB0408264'), 'a certificate URL encodes to the verified pattern');

// sizes follow the version table
T::eq(21, count(Qr::matrix('HELLO')), 'a short text is version 1 (21 modules)');
T::eq(29, count(Qr::matrix('https://ethioware.org/SEB0408264')), 'a certificate URL is version 3 (29 modules)');
T::eq(57, count(Qr::matrix(str_repeat('Q9', 100))), '200 bytes is version 10 (57 modules)');
T::eq(49, count(Qr::matrix(str_repeat('k', 130))), '130 bytes moves up to version 8 (49 modules)');
T::throws(static fn() => Qr::matrix(str_repeat('x', 300)), InvalidArgumentException::class, 'too long is refused, not truncated', null);

// structure: finder patterns in three corners, timing line, dark module
$m = Qr::matrix('https://ethioware.org/MB0408261');
$n = count($m);
$finder = static function (int $x0, int $y0) use ($m): bool {
    for ($y = 0; $y < 7; $y++) {
        for ($x = 0; $x < 7; $x++) {
            $edge = $x === 0 || $x === 6 || $y === 0 || $y === 6;
            $core = $x >= 2 && $x <= 4 && $y >= 2 && $y <= 4;
            if ($m[$y0 + $y][$x0 + $x] !== ($edge || $core)) {
                return false;
            }
        }
    }
    return true;
};
T::ok($finder(0, 0) && $finder($n - 7, 0) && $finder(0, $n - 7), 'finder patterns are in three corners');
$timing = true;
for ($i = 8; $i < $n - 8; $i++) {
    $timing = $timing && $m[6][$i] === ($i % 2 === 0) && $m[$i][6] === ($i % 2 === 0);
}
T::ok($timing, 'timing patterns alternate');
T::ok($m[$n - 8][8], 'the fixed dark module is present');
T::eq(Qr::matrix('abc'), Qr::matrix('abc'), 'encoding is deterministic');
T::ok(Qr::matrix('abc') !== Qr::matrix('abd'), 'different texts give different codes');

// SVG output
$svg = Qr::svg('https://ethioware.org/EB0107251', '#1E5AA8', '#ffffff', 2);
T::ok(str_starts_with($svg, '<svg') && str_contains($svg, 'fill="#1E5AA8"') && str_contains($svg, 'viewBox="0 0 33 33"'), 'SVG has the colour and a two-module quiet zone');
T::ok(!str_contains($svg, '<script') && !str_contains($svg, 'http://www.w3.org/2000/svg" onload'), 'SVG carries no script');
