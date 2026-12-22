<?php
declare(strict_types=1);

namespace Lms\Tests;

use Lms\Migrator;

/**
 * Converts db/schema.sql (MariaDB dialect) into SQLite DDL for the fast test suite.
 * It is deliberately strict: anything it does not recognise throws, so schema changes cannot silently skip testing.
 * The same tests also run against a real MariaDB in CI (TEST_DB=mysql), which is the authority.
 */
final class SqliteSchema
{
    /** @return string[] SQLite statements */
    public static function convert(string $mysqlSql): array
    {
        $out = [];
        foreach (Migrator::split($mysqlSql) as $stmt) {
            if (preg_match('/^SET\s/i', $stmt)) {
                continue;
            }
            if (!preg_match('/^CREATE TABLE IF NOT EXISTS (\w+)\s*\((.*)\)\s*ENGINE=\w+[^)]*$/si', $stmt, $m)) {
                throw new \RuntimeException('Unrecognised statement: ' . substr($stmt, 0, 80));
            }
            [$table, $body] = [$m[1], $m[2]];
            $defs = [];
            $indexes = [];
            foreach (self::splitTopLevel($body) as $def) {
                $def = trim($def);
                if (preg_match('/^(UNIQUE\s+)?KEY\s*(\w*)\s*\(([^)]*)\)$/i', $def, $k)) {
                    $k[2] = $k[2] !== '' ? $k[2] : 'idx' . count($indexes);
                    if (trim($k[1]) !== '') {
                        $defs[] = 'UNIQUE (' . $k[3] . ')';
                    } else {
                        $indexes[] = "CREATE INDEX IF NOT EXISTS {$table}_{$k[2]} ON $table ({$k[3]})";
                    }
                    continue;
                }
                $def = preg_replace('/\b(\w+)\(\d+\)(?=[,)])/', '$1', $def); // MySQL prefix-length keys: col(191)
                $defs[] = self::column((string) $def);
            }
            $out[] = "CREATE TABLE IF NOT EXISTS $table (\n  " . implode(",\n  ", $defs) . "\n)";
            array_push($out, ...$indexes);
        }
        return $out;
    }

    private static function column(string $def): string
    {
        // auto-increment primary keys must be exactly INTEGER PRIMARY KEY AUTOINCREMENT in SQLite
        $def = preg_replace('/^(\w+)\s+\w*INT(?:\(\d+\))?\s+UNSIGNED\s+AUTO_INCREMENT\s+PRIMARY KEY/i', '$1 INTEGER PRIMARY KEY AUTOINCREMENT', $def);
        $def = preg_replace('/\s+UNSIGNED\b/i', '', (string) $def);
        // MariaDB (strict mode) rejects values outside an ENUM, text longer than its column, and non-numbers or
        // non-dates in numeric and date columns; SQLite would accept them all, so the same limits are added as CHECKs.
        $checks = '';
        if (preg_match('/^(\w+)\s+ENUM\s*\(([^)]*)\)/i', (string) $def, $en)) {
            $checks = " CHECK ({$en[1]} IN ({$en[2]}))";
        } elseif (preg_match('/^(\w+)\s+(?:VAR)?CHAR\((\d+)\)/i', (string) $def, $ch)) {
            $checks = " CHECK (length({$ch[1]}) <= {$ch[2]})";
        } elseif (preg_match('/^(\w+)\s+(?:TINY|SMALL|MEDIUM|BIG)?INT\b/i', (string) $def, $num) && !str_contains((string) $def, 'PRIMARY KEY AUTOINCREMENT')) {
            $checks = " CHECK (typeof({$num[1]}) IN ('integer', 'null'))";
        } elseif (preg_match('/^(\w+)\s+(?:DECIMAL|FLOAT|DOUBLE)\b/i', (string) $def, $num)) {
            $checks = " CHECK (typeof({$num[1]}) IN ('integer', 'real', 'null'))";
        } elseif (preg_match('/^(\w+)\s+(?:DATETIME|TIMESTAMP|DATE)\b/i', (string) $def, $dt)) {
            $checks = " CHECK ({$dt[1]} IS NULL OR {$dt[1]} GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]*')";
        }
        $def = preg_replace('/\bENUM\s*\([^)]*\)/i', 'TEXT', (string) $def);
        $def = preg_replace('/\s+CHARACTER SET \w+(\s+COLLATE \w+)?/i', '', (string) $def);
        $def = preg_replace('/\s+ON UPDATE CURRENT_TIMESTAMP/i', '', (string) $def);
        $def = preg_replace('/\bAUTO_INCREMENT\b/i', '', (string) $def);
        $def = preg_replace('/\s+--[^\n]*$/m', '', (string) $def);
        return trim((string) $def) . $checks;
    }

    /** @return string[] definitions split on commas outside parentheses and quotes */
    private static function splitTopLevel(string $body): array
    {
        $parts = [];
        $depth = 0;
        $quote = null;
        $buf = '';
        for ($i = 0, $n = strlen($body); $i < $n; $i++) {
            $c = $body[$i];
            if ($quote !== null) {
                $buf .= $c;
                if ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === "'" || $c === '"') {
                $quote = $c;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $parts[] = $buf;
                $buf = '';
                continue;
            }
            $buf .= $c;
        }
        if (trim($buf) !== '') {
            $parts[] = $buf;
        }
        return $parts;
    }

    /** Create an in-memory SQLite database with the whole schema and make it the app's connection. */
    public static function install(): \PDO
    {
        if (getenv('TEST_DB') === 'mysql') {
            return self::installMysql();
        }
        $pdo = new \PDO('sqlite::memory:');
        \Lms\Db::use($pdo);
        foreach (self::convert((string) file_get_contents(LMS_ROOT . '/db/schema.sql')) as $sql) {
            $pdo->exec($sql);
        }
        return $pdo;
    }

    /** CI: the same tests against a real MariaDB/MySQL, with every lms_ table dropped and rebuilt from schema.sql. */
    private static function installMysql(): \PDO
    {
        $host = getenv('TEST_MYSQL_HOST') ?: '127.0.0.1';
        $name = getenv('TEST_MYSQL_DB') ?: 'lms_test';
        $pdo = new \PDO("mysql:host=$host;dbname=$name;charset=utf8mb4", getenv('TEST_MYSQL_USER') ?: 'root', getenv('TEST_MYSQL_PASS') ?: '', [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00', sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query("SHOW TABLES LIKE 'lms\\_%'")->fetchAll(\PDO::FETCH_COLUMN) as $table) {
            $pdo->exec('DROP TABLE `' . $table . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        \Lms\Db::use($pdo);
        foreach (Migrator::split((string) file_get_contents(LMS_ROOT . '/db/schema.sql')) as $sql) {
            $pdo->exec($sql);
        }
        return $pdo;
    }
}
