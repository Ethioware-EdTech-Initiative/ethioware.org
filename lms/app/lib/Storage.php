<?php
declare(strict_types=1);

namespace Lms;

/** Files kept outside the document root: rendered certificates, letters, artwork. Names are generated here, never taken from a request. */
final class Storage
{
    public static function base(): string
    {
        $b = Config::string('LMS_STORAGE', '');
        return rtrim($b !== '' ? $b : LMS_ROOT . '/storage', '/');
    }

    /** @param string $sub a fixed folder name such as "certificates" */
    public static function dir(string $sub): string
    {
        if (!preg_match('/^[a-z0-9_-]+$/', $sub)) {
            throw new \InvalidArgumentException('Bad storage folder.');
        }
        $d = self::base() . '/' . $sub;
        if (!is_dir($d)) {
            @mkdir($d, 0700, true);
        }
        return $d;
    }

    public static function put(string $sub, string $name, string $bytes): string
    {
        $p = self::path($sub, $name);
        if (file_put_contents($p, $bytes, LOCK_EX) === false) {
            throw new DomainError('storage_failed', 'The file could not be saved on the server.');
        }
        return $p;
    }

    public static function get(string $sub, string $name): ?string
    {
        $p = self::path($sub, $name);
        return is_file($p) ? (string) file_get_contents($p) : null;
    }

    public static function path(string $sub, string $name): string
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) || str_contains($name, '..')) {
            throw new \InvalidArgumentException('Bad file name.');
        }
        return self::dir($sub) . '/' . $name;
    }
}
