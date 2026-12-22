<?php
declare(strict_types=1);

/** HTML-escape for templates. */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Hidden CSRF input for every POST form. */
function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(\Lms\Auth::csrf()) . '">';
}

/** Absolute Khan Academy link for a stored path such as "/science/ap-biology". Only paths are accepted. */
function ka_url(string $path): string
{
    return str_starts_with($path, '/') ? 'https://www.khanacademy.org' . $path : '';
}

/** "1.5 h" / "45 min" from minutes. */
/** A percentage without trailing zeros: 87.50 -> "87.5", 100 -> "100". */
function pct_label(mixed $v): string
{
    return rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
}

function hours_label(int $minutes): string
{
    if ($minutes <= 0) {
        return '';
    }
    return $minutes < 60 ? $minutes . ' min' : rtrim(rtrim(number_format($minutes / 60, 1), '0'), '.') . ' h';
}
