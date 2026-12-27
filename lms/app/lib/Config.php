<?php
declare(strict_types=1);

namespace Lms;

/** Reads settings from constants defined in config.php, then from the environment, then a default. */
final class Config
{
    /** @var array<string,mixed> */
    private static array $overrides = [];

    public static function get(string $key, mixed $default = ''): mixed
    {
        if (array_key_exists($key, self::$overrides)) {
            return self::$overrides[$key];
        }
        if (defined($key)) {
            return constant($key);
        }
        $env = getenv($key);
        return $env === false ? $default : $env;
    }

    public static function string(string $key, string $default = ''): string
    {
        return trim((string) self::get($key, $default));
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = self::get($key, $default);
        return is_bool($v) ? $v : in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    public static function int(string $key, int $default = 0): int
    {
        return (int) self::get($key, $default);
    }

    /** For tests only. */
    public static function set(string $key, mixed $value): void
    {
        self::$overrides[$key] = $value;
    }

    public static function reset(): void
    {
        self::$overrides = [];
    }

    /** Module switches (LMS_CHAT_ENABLED and friends). On unless config.php says otherwise. */
    public static function feature(string $name): bool
    {
        return self::bool('LMS_' . strtoupper($name) . '_ENABLED', true);
    }

    public static function baseUrl(): string
    {
        return rtrim(self::string('LMS_BASE_URL', 'http://localhost:8080'), '/');
    }

    public static function isLocal(): bool
    {
        return self::string('LMS_ENV', 'production') === 'local';
    }
}
