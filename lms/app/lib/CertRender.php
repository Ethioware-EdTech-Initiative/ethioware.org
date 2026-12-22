<?php
declare(strict_types=1);

namespace Lms;

/**
 * Draws a certificate with PHP GD on the 2000x1414 canvas of the issued certificates (layout in db/seed/certificate_templates.json).
 * Artwork lives in storage/certificate-assets/ (outside the docroot). Anything missing is drawn as a plain placeholder, the picture
 * is stamped SAMPLE and the result lists what was a placeholder, so a placeholder certificate can never be issued by mistake.
 */
final class CertRender
{
    /** Font file names the layout asks for, with the bundled fallback used until the real font is supplied. */
    private const FALLBACK_FONT = [
        'Poppins-Bold' => 'Poppins-Bold.ttf', 'Poppins-Regular' => 'Poppins-Regular.ttf',
        'PlayfairDisplay-Bold' => 'DejaVuSerif-Bold.ttf', 'PlayfairDisplay-Regular' => 'DejaVuSerif.ttf', 'PlayfairDisplay-Italic' => 'DejaVuSerif-Italic.ttf',
        'Script' => 'DejaVuSerif-Italic.ttf',
    ];

    public static function assetsDir(): string
    {
        return Config::string('LMS_CERT_ASSETS', '') !== '' ? Config::string('LMS_CERT_ASSETS') : Storage::dir('certificate-assets');
    }

    /**
     * @param array{code:string,name:string,body_en:string,body_fr:string,from_label:string,logo_strip:string,layout:array,shared:array} $c
     * @param array{qr?:bool} $opts qr=false leaves a white box where the QR code goes (the PDF draws it as vector squares)
     * @return array{image:\GdImage,placeholders:string[],overflow:string[],qr_box:array{x:float,y:float,size:float,quiet:int,color:string}}
     */
    public static function render(array $c, array $opts = []): array
    {
        $L = $c['layout'];
        $W = (int) $L['canvas']['w'];
        $H = (int) $L['canvas']['h'];
        $im = imagecreatetruecolor($W, $H);
        imagealphablending($im, true);
        imagesavealpha($im, true);
        $ph = [];
        $over = [];
        $dir = self::assetsDir();

        // background and bands
        $paper = self::asset($dir, (string) ($L['canvas']['background'] ?? ''));
        if ($paper) {
            imagecopyresampled($im, $paper, 0, 0, 0, 0, $W, $H, imagesx($paper), imagesy($paper));
        } else {
            imagefilledrectangle($im, 0, 0, $W, $H, self::color($im, '#FBF8F0'));
            $ph[] = 'paper-texture.png';
        }
        $bands = self::asset($dir, (string) ($L['canvas']['overlay'] ?? ''));
        if ($bands) {
            imagecopyresampled($im, $bands, 0, 0, 0, 0, $W, $H, imagesx($bands), imagesy($bands));
        } else {
            imagefilledrectangle($im, 0, 0, $W, 76, self::color($im, '#2B3A7A'));
            imagefilledrectangle($im, 0, $H - 66, $W, $H, self::color($im, '#2B3A7A'));
            $ph[] = 'corner-bands.png';
        }

        $S = $c['shared'];
        $code = $c['code'];
        $sub = static fn(string $t): string => strtr($t, ['{{code}}' => $code, '{{from_label}}' => $c['from_label']]);

        self::line($im, $L['tid'], $sub($S['tid_label']), $dir);
        // logo
        self::picture($im, $L['logo'], $dir, 'ethioware-logo.png', $ph, static function ($im, array $b): void {
            $navy = self::color($im, '#2B3A7A');
            imagefilledellipse($im, (int) ($b['x'] + $b['w'] / 2), (int) ($b['y'] + $b['h'] / 2), (int) $b['w'], (int) $b['h'], $navy);
            $f = self::font('Poppins-Bold', self::assetsDir());
            imagettftext($im, 60 * 0.75, 0, (int) ($b['x'] + $b['w'] / 2 - 26), (int) ($b['y'] + $b['h'] / 2 + 22), self::color($im, '#FFFFFF'), $f, 'E');
        });
        self::line($im, $L['badge'], $S['badge'], $dir);
        self::line($im, $L['title'], $S['title'], $dir);
        self::line($im, $L['awarded_to'], $S['awarded_to'], $dir);
        foreach (['divider_top', 'divider_bottom'] as $k) {
            self::picture($im, $L[$k], $dir, 'ornament-divider.png', $ph, static function ($im, array $b): void {
                $y = (int) ($b['y'] + $b['h'] / 2);
                imagesetthickness($im, 3);
                imageline($im, (int) $b['x'], $y, (int) ($b['x'] + $b['w']), $y, self::color($im, '#B79A4A'));
                imagesetthickness($im, 1);
            });
        }
        // name (shrinks to fit)
        $nb = $L['name'];
        $nf = self::font((string) $nb['font'], $dir);
        $nameSize = (int) $nb['size_max'];
        while ($nameSize > (int) $nb['size_min'] && self::width($nf, $nameSize, $c['name']) > $nb['w']) {
            $nameSize -= 2;
        }
        if (self::width($nf, $nameSize, $c['name']) > $nb['w']) {
            $over[] = 'name';
        }
        self::lineAt($im, $nb, $c['name'], $nf, $nameSize, $nb['color'], 'center');

        self::paragraph($im, $L['body_en'], $c['body_en'], $dir, $over, 'body_en');
        imagefilledrectangle($im, (int) $L['rule']['x'], (int) $L['rule']['y'], (int) ($L['rule']['x'] + $L['rule']['w']), (int) ($L['rule']['y'] + $L['rule']['h']), self::color($im, (string) $L['rule']['color']));
        self::paragraph($im, $L['body_fr'], $c['body_fr'], $dir, $over, 'body_fr');

        // seal with the signature (private artwork)
        self::picture($im, $L['seal'], $dir, 'seal-with-signature.png', $ph, static function ($im, array $b): void {
            $cx = (int) ($b['x'] + $b['w'] / 2);
            $cy = (int) ($b['y'] + $b['h'] / 2);
            imagesetthickness($im, 5);
            imageellipse($im, $cx, $cy, 300, 300, self::color($im, '#B79A4A'));
            imagesetthickness($im, 1);
            $f = self::font('Poppins-Bold', self::assetsDir());
            imagettftext($im, 28 * 0.75, 0, $cx - 78, $cy + 10, self::color($im, '#B79A4A'), $f, 'SEAL + SIGNATURE');
        });

        // QR code, generated here from the code; never an uploaded image
        $q = $L['qr'];
        $url = 'https://ethioware.org/' . $code;
        $matrix = Qr::matrix($url);
        $qx = (float) $q['x'];
        $qy = (float) $q['y'];
        $qs = (float) $q['w'];
        $quiet = (int) $q['quiet_zone'];
        imagefilledrectangle($im, (int) $qx, (int) $qy, (int) ($qx + $qs), (int) ($qy + $qs), self::color($im, (string) $q['bg']));
        if (($opts['qr'] ?? true) === true) {
            $cell = $qs / (count($matrix) + 2 * $quiet);
            $fg = self::color($im, (string) $q['fg']);
            foreach ($matrix as $y => $row) {
                foreach ($row as $x => $dark) {
                    if ($dark) {
                        imagefilledrectangle($im, (int) round($qx + ($x + $quiet) * $cell), (int) round($qy + ($y + $quiet) * $cell), (int) round($qx + ($x + $quiet + 1) * $cell) - 1, (int) round($qy + ($y + $quiet + 1) * $cell) - 1, $fg);
                    }
                }
            }
        }
        $ub = $L['url'];
        $uf = self::font((string) $ub['font'], $dir);
        $w = self::width($uf, (int) $ub['size'], $sub($S['url_line']));
        self::lineAt($im, $ub, $sub($S['url_line']), $uf, (int) $ub['size'], (string) $ub['color'], 'center');
        if (!empty($ub['underline'])) {
            $ux = (int) ($ub['x'] + ($ub['w'] - $w) / 2);
            $uy = (int) ($ub['y'] + $ub['h'] - 4);
            imagefilledrectangle($im, $ux, $uy, $ux + (int) $w, $uy + 2, self::color($im, (string) $ub['color']));
        }

        // "from MDs at" and the affiliation strip
        $fb = $L['from_line'];
        $fi = self::font((string) $fb['font_from'], $dir);
        $fr = self::font((string) $fb['font_rest'], $dir);
        $sz = (int) $fb['size'];
        $partA = 'from ';
        $partB = $c['from_label'] . ' at';
        $wa = self::width($fi, $sz, $partA);
        $wb = self::width($fr, $sz, $partB);
        $x0 = (int) ($fb['x'] + $fb['w'] - $wa - $wb);
        $base = (int) ($fb['y'] + $fb['h'] - 14);
        $col = self::color($im, (string) $fb['color']);
        imagettftext($im, $sz * 0.75, 0, $x0, $base, $col, $fi, $partA);
        imagettftext($im, $sz * 0.75, 0, (int) ($x0 + $wa), $base, $col, $fr, $partB);
        $strip = $c['logo_strip'];
        self::picture($im, $L['logo_strip'], $dir, $strip, $ph, static function ($im, array $b) use ($strip): void {
            imagerectangle($im, (int) $b['x'], (int) $b['y'], (int) ($b['x'] + $b['w']), (int) ($b['y'] + $b['h']), self::color($im, '#9AA3C7'));
            $f = self::font('Poppins-Regular', self::assetsDir());
            imagettftext($im, 30 * 0.75, 0, (int) $b['x'] + 30, (int) ($b['y'] + $b['h'] / 2), self::color($im, '#6B74A0'), $f, 'Affiliation logos (' . $strip . ')');
        });

        // footers
        $fl = $L['footer_left'];
        $lines = $S['footer_left'];
        $ff = self::font((string) $fl['font'], $dir);
        foreach ($lines as $i => $t) {
            $small = (int) round($fl['size'] * 0.62);
            self::lineAt($im, ['x' => $fl['x'], 'y' => $fl['y'] + $i * 30 - 6, 'w' => $fl['w'], 'h' => 36], $t, $ff, $small, (string) $fl['color'], 'center');
        }
        self::line($im, $L['footer_right'], $S['footer_right'], $dir);

        if ($ph) {
            self::watermark($im, $W, $H);
        }
        return [
            'image' => $im, 'placeholders' => $ph, 'overflow' => $over,
            'qr_box' => ['x' => $qx, 'y' => $qy, 'size' => $qs, 'quiet' => $quiet, 'color' => (string) $q['fg']],
        ];
    }

    public static function webp(\GdImage $im, int $quality = 90): string
    {
        ob_start();
        imagewebp($im, null, $quality);
        return (string) ob_get_clean();
    }

    public static function jpeg(\GdImage $im, int $quality = 92): string
    {
        ob_start();
        imagejpeg($im, null, $quality);
        return (string) ob_get_clean();
    }

    public static function png(\GdImage $im): string
    {
        ob_start();
        imagepng($im);
        return (string) ob_get_clean();
    }

    /** The QR code alone as a PNG (for slides and for staff who need it separately). */
    public static function qrPng(string $text, int $scale = 12, string $fg = '#1E5AA8', int $quiet = 2): string
    {
        $m = Qr::matrix($text);
        $n = count($m);
        $px = ($n + 2 * $quiet) * $scale;
        $im = imagecreatetruecolor($px, $px);
        imagefill($im, 0, 0, self::color($im, '#FFFFFF'));
        $c = self::color($im, $fg);
        foreach ($m as $y => $row) {
            foreach ($row as $x => $d) {
                if ($d) {
                    imagefilledrectangle($im, ($x + $quiet) * $scale, ($y + $quiet) * $scale, ($x + $quiet + 1) * $scale - 1, ($y + $quiet + 1) * $scale - 1, $c);
                }
            }
        }
        return self::png($im);
    }

    // ---- helpers

    private static function color(\GdImage $im, string $hex): int
    {
        $hex = ltrim($hex, '#');
        return (int) imagecolorallocate($im, (int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2)));
    }

    private static function asset(string $dir, string $name): ?\GdImage
    {
        if ($name === '' || str_contains($name, '/') || str_contains($name, '..')) {
            return null;
        }
        $p = $dir . '/' . $name;
        if (!is_file($p)) {
            return null;
        }
        $im = @imagecreatefromstring((string) file_get_contents($p));
        return $im ?: null;
    }

    private static function font(string $name, string $dir): string
    {
        $key = preg_replace('/[^A-Za-z0-9-]/', '', explode(' ', $name)[0]) ?: 'Poppins-Regular';
        foreach (["$dir/fonts/$key.ttf", "$dir/fonts/$key.otf"] as $p) {
            if (is_file($p)) {
                return $p;
            }
        }
        return dirname(__DIR__) . '/assets/fonts/' . (self::FALLBACK_FONT[$key] ?? 'DejaVuSerif.ttf');
    }

    /** True when a real (supplied) font file replaced the fallback, for the artwork checklist. */
    public static function hasFont(string $name): bool
    {
        $dir = self::assetsDir();
        $key = preg_replace('/[^A-Za-z0-9-]/', '', explode(' ', $name)[0]) ?: '';
        return $key !== '' && (is_file("$dir/fonts/$key.ttf") || is_file("$dir/fonts/$key.otf"));
    }

    private static function width(string $font, int $px, string $text): float
    {
        $b = imagettfbbox($px * 0.75, 0, $font, $text);
        return $b === false ? 0.0 : (float) ($b[2] - $b[0]);
    }

    /** Single line of text in a layout box (font and size from the box). */
    private static function line(\GdImage $im, array $box, string $text, string $dir): void
    {
        $font = self::font((string) $box['font'], $dir);
        $px = (int) $box['size'];
        // a substitute font can be wider than the real one: shrink (never grow) until the text fits its box
        while ($px > $box['size'] * 0.55 && self::width($font, $px, $text) > $box['w']) {
            $px -= 2;
        }
        self::lineAt($im, $box, $text, $font, $px, (string) $box['color'], (string) ($box['align'] ?? 'left'));
    }

    private static function lineAt(\GdImage $im, array $box, string $text, string $font, int $px, string $color, string $align): void
    {
        $w = self::width($font, $px, $text);
        $x = match ($align) {
            'center' => $box['x'] + ($box['w'] - $w) / 2,
            'right' => $box['x'] + $box['w'] - $w,
            default => $box['x'],
        };
        $cap = imagettfbbox($px * 0.75, 0, $font, 'H');
        $capH = $cap === false ? $px * 0.7 : abs($cap[7] - $cap[1]);
        $base = $box['y'] + ($box['h'] + $capH) / 2;
        imagettftext($im, $px * 0.75, 0, (int) round($x), (int) round($base), self::color($im, $color), $font, $text);
    }

    /** Justified paragraph that steps its size down until it fits the box. */
    private static function paragraph(\GdImage $im, array $box, string $text, string $dir, array &$over, string $label): void
    {
        $font = self::font((string) $box['font'], $dir);
        $col = self::color($im, (string) $box['color']);
        $lh = (float) $box['line_height'];
        $size = (int) $box['size_max'];
        $lines = [];
        for (; $size >= (int) $box['size_min']; $size--) {
            $lines = self::wrapWords($font, $size, $text, (float) $box['w']);
            if (count($lines) * $size * $lh * 1.18 <= $box['h']) {
                break;
            }
        }
        if ($size < (int) $box['size_min']) {
            $size = (int) $box['size_min'];
            $lines = self::wrapWords($font, $size, $text, (float) $box['w']);
            if (count($lines) * $size * $lh * 1.18 > $box['h']) {
                $over[] = $label;
            }
        }
        $step = $size * $lh * 1.18;
        $y = (float) $box['y'] + $size;
        $last = count($lines) - 1;
        foreach ($lines as $i => $words) {
            $x = (float) $box['x'];
            $total = 0.0;
            foreach ($words as $w) {
                $total += self::width($font, $size, $w);
            }
            $gaps = count($words) - 1;
            $space = $gaps > 0 && $i !== $last ? ($box['w'] - $total) / $gaps : self::width($font, $size, 'n n') - self::width($font, $size, 'nn');
            foreach ($words as $w) {
                imagettftext($im, $size * 0.75, 0, (int) round($x), (int) round($y), $col, $font, $w);
                $x += self::width($font, $size, $w) + $space;
            }
            $y += $step;
        }
    }

    /** @return array<int,string[]> lines of words */
    private static function wrapWords(string $font, int $size, string $text, float $width): array
    {
        $space = self::width($font, $size, 'n n') - self::width($font, $size, 'nn');
        $lines = [];
        $line = [];
        $w = 0.0;
        foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
            $ww = self::width($font, $size, $word);
            if ($line && $w + $space + $ww > $width) {
                $lines[] = $line;
                $line = [];
                $w = 0.0;
            }
            $w += ($line ? $space : 0) + $ww;
            $line[] = $word;
        }
        if ($line) {
            $lines[] = $line;
        }
        return $lines;
    }

    /** Draws an asset into a box (kept in proportion) or, when it is missing, runs the placeholder. */
    private static function picture(\GdImage $im, array $box, string $dir, string $file, array &$ph, callable $placeholder): void
    {
        $a = self::asset($dir, $file);
        if ($a === null) {
            $ph[] = $file;
            $placeholder($im, $box);
            return;
        }
        $sw = imagesx($a);
        $sh = imagesy($a);
        $scale = min($box['w'] / $sw, $box['h'] / $sh);
        $dw = (int) round($sw * $scale);
        $dh = (int) round($sh * $scale);
        imagecopyresampled($im, $a, (int) ($box['x'] + ($box['w'] - $dw) / 2), (int) ($box['y'] + ($box['h'] - $dh) / 2), 0, 0, $dw, $dh, $sw, $sh);
    }

    private static function watermark(\GdImage $im, int $w, int $h): void
    {
        $c = (int) imagecolorallocatealpha($im, 200, 40, 40, 100);
        imagettftext($im, 190 * 0.75, 25, (int) ($w * 0.2), (int) ($h * 0.78), $c, dirname(__DIR__) . '/assets/fonts/Poppins-Bold.ttf', 'SAMPLE');
    }
}
