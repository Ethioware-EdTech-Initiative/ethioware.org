<?php
declare(strict_types=1);

namespace Lms;

use PDO;
use PDOException;

/**
 * Thin PDO wrapper. Production is MariaDB/MySQL; the test suite also runs on SQLite, so application SQL
 * stays portable: times are passed in as UTC strings (never NOW()), and upserts/insert-ignore go through
 * the helpers below.
 */
final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $host = Config::string('LMS_DB_HOST', 'localhost');
            $name = Config::string('LMS_DB_NAME');
            $dsn = "mysql:host=$host;dbname=$name;charset=utf8mb4";
            $pdo = new PDO($dsn, Config::string('LMS_DB_USER'), Config::string('LMS_DB_PASS'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
            $pdo->exec("SET time_zone = '+00:00'");
            $pdo->exec("SET sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION'");
            self::$pdo = $pdo;
        }
        return self::$pdo;
    }

    /** Use an existing connection (tests, CI). */
    public static function use(PDO $pdo): void
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
        self::$pdo = $pdo;
    }

    public static function disconnect(): void
    {
        self::$pdo = null;
    }

    public static function driver(): string
    {
        return self::pdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /** @param array<int|string,mixed> $params */
    public static function run(string $sql, array $params = []): \PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        $i = 0;
        foreach ($params as $value) { // bind with real types: execute() would send everything as strings
            $type = match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_INT,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue(++$i, is_bool($value) ? (int) $value : $value, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    /** @param array<int|string,mixed> $params @return array<int,array<string,mixed>> */
    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    /** @param array<int|string,mixed> $params @return array<string,mixed>|null */
    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** @param array<int|string,mixed> $params */
    public static function val(string $sql, array $params = []): mixed
    {
        $row = self::run($sql, $params)->fetch(PDO::FETCH_NUM);
        return $row === false ? null : $row[0];
    }

    /** @param array<int|string,mixed> $params Returns affected rows. */
    public static function exec(string $sql, array $params = []): int
    {
        return self::run($sql, $params)->rowCount();
    }

    /** @param array<string,mixed> $row Returns the new auto-increment id (or 0 for tables without one). */
    public static function insert(string $table, array $row): int
    {
        self::run(self::insertSql($table, $row, ''), array_values($row));
        return (int) self::pdo()->lastInsertId();
    }

    /** INSERT that silently skips on a duplicate key. Returns true if a row was written. @param array<string,mixed> $row */
    public static function insertIgnore(string $table, array $row): bool
    {
        $prefix = self::driver() === 'sqlite' ? 'OR IGNORE ' : 'IGNORE ';
        return self::run(self::insertSql($table, $row, $prefix), array_values($row))->rowCount() > 0;
    }

    /**
     * Insert, or update the non-key columns when the key exists.
     * @param array<string,mixed> $row @param string[] $keyColumns the unique key used to detect the conflict
     */
    public static function upsert(string $table, array $row, array $keyColumns): void
    {
        $cols = array_keys($row);
        $update = array_values(array_diff($cols, $keyColumns));
        $sql = self::insertSql($table, $row, '');
        if (self::driver() === 'sqlite') {
            $set = $update ? implode(', ', array_map(static fn($c) => "$c = excluded.$c", $update)) : null;
            $sql .= ' ON CONFLICT(' . implode(', ', $keyColumns) . ') ' . ($set ? "DO UPDATE SET $set" : 'DO NOTHING');
        } else {
            $set = $update ? implode(', ', array_map(static fn($c) => "$c = VALUES($c)", $update)) : "{$keyColumns[0]} = {$keyColumns[0]}";
            $sql .= " ON DUPLICATE KEY UPDATE $set";
        }
        self::run($sql, array_values($row));
    }

    /** @param array<string,mixed> $row */
    private static function insertSql(string $table, array $row, string $modifier): string
    {
        $cols = implode(', ', array_keys($row));
        $marks = implode(', ', array_fill(0, count($row), '?'));
        return "INSERT {$modifier}INTO $table ($cols) VALUES ($marks)";
    }

    /** Run $fn in a transaction; rolls back and rethrows on any exception. */
    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $fn(); // join the outer transaction
        }
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function isUniqueViolation(PDOException $e): bool
    {
        if (str_contains($e->getMessage(), 'UNIQUE constraint failed')) { // SQLite
            return true;
        }
        return (string) $e->getCode() === '23000' && (int) ($e->errorInfo[1] ?? 0) === 1062; // MySQL/MariaDB duplicate entry
    }

    /** @return string e.g. "?, ?, ?" for an IN list */
    public static function marks(int $n): string
    {
        return implode(', ', array_fill(0, max(1, $n), '?'));
    }
}
