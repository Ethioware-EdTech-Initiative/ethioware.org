<?php
declare(strict_types=1);

namespace Lms;

/** Server-rendered templates in app/views, wrapped in the shared layout. */
final class View
{
    /** @param array<string,mixed> $vars */
    public static function render(string $template, array $vars = []): string
    {
        $file = LMS_ROOT . '/app/views/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException("Missing view: $template");
        }
        extract($vars, EXTR_SKIP);
        ob_start();
        try {
            require $file;
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    }

    /** @param array<string,mixed> $vars */
    public static function page(string $template, array $vars, string $title, string $active = ''): string
    {
        $content = self::render($template, $vars);
        $user = Auth::user();
        return self::render('layout', [
            'content' => $content, 'title' => $title, 'active' => $active, 'user' => $user,
            'csrf' => Auth::csrf(), 'flash' => Flash::take(),
        ]);
    }
}
