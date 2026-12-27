<?php
declare(strict_types=1);

namespace Lms\Tests;

/** Minimal test harness: no PHPUnit (no Composer on the host or in CI image). */
final class T
{
    public static int $passed = 0;
    public static int $failed = 0;
    /** @var string[] */
    public static array $failures = [];
    private static string $suite = '';

    public static function suite(string $name): void
    {
        self::$suite = $name;
        echo "\n== $name\n";
    }

    public static function ok(bool $cond, string $label): void
    {
        if ($cond) {
            self::$passed++;
            echo "  ok   $label\n";
            return;
        }
        self::$failed++;
        self::$failures[] = self::$suite . ': ' . $label;
        echo "  FAIL $label\n";
    }

    public static function eq(mixed $expected, mixed $actual, string $label): void
    {
        $same = $expected === $actual || (is_numeric($expected) && is_numeric($actual) && (string) $expected === (string) $actual);
        if (!$same) {
            $label .= ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')';
        }
        self::ok($same, $label);
    }

    /** Asserts that $fn throws $class (optionally with a message fragment). */
    public static function throws(callable $fn, string $class, string $label, ?string $contains = null): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            $good = $e instanceof $class && ($contains === null || str_contains($e->getMessage() . ($e instanceof \Lms\DomainError ? $e->reason : ''), $contains));
            self::ok($good, $label . ($good ? '' : ' (threw ' . get_class($e) . ': ' . $e->getMessage() . ')'));
            return;
        }
        self::ok(false, $label . ' (nothing thrown)');
    }

    public static function summary(): int
    {
        echo "\n" . self::$passed . ' passed, ' . self::$failed . " failed\n";
        foreach (self::$failures as $f) {
            echo "  - $f\n";
        }
        return self::$failed === 0 ? 0 : 1;
    }
}
