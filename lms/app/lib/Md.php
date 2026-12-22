<?php
declare(strict_types=1);

namespace Lms;

/**
 * A deliberately tiny Markdown subset for FAQ answers: paragraphs, **bold**, *italic*, `code`, [text](url) with
 * only https/relative links, and "- " bullet lists. Input is escaped FIRST, so no HTML can ever get through.
 */
final class Md
{
    public static function render(string $md): string
    {
        $blocks = preg_split('/\n{2,}/', trim(str_replace("\r", '', $md))) ?: [];
        $out = [];
        foreach ($blocks as $block) {
            $lines = explode("\n", $block);
            if (count(array_filter($lines, static fn($l) => preg_match('/^\s*[-*] /', $l))) === count($lines)) {
                $items = array_map(static fn($l) => '<li>' . self::inline((string) preg_replace('/^\s*[-*] /', '', $l)) . '</li>', $lines);
                $out[] = '<ul>' . implode('', $items) . '</ul>';
            } else {
                $out[] = '<p>' . implode('<br>', array_map([self::class, 'inline'], $lines)) . '</p>';
            }
        }
        return implode("\n", $out);
    }

    private static function inline(string $text): string
    {
        $s = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $s = (string) preg_replace('/`([^`]+)`/', '<code>$1</code>', $s);
        $s = (string) preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $s);
        $s = (string) preg_replace('/(?<![*\w])\*([^*\s][^*]*)\*(?!\*)/', '<em>$1</em>', $s);
        return (string) preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', static function (array $m): string {
            $url = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
            if (!preg_match('#^(https://|/(?!/))#', $url)) {
                return $m[1]; // drop javascript:, data:, http:, protocol-relative links
            }
            return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" rel="noopener">' . $m[1] . '</a>';
        }, $s);
    }
}
