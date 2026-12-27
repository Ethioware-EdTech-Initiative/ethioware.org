<?php
declare(strict_types=1);

namespace Lms;

/**
 * Applies db/schema.sql (migration 0001) and db/migrations/NNNN_*.sql in order, once each.
 * Operators run it: php cron/run.php migrate
 */
final class Migrator
{
    /** @return string[] names applied in this run */
    public static function apply(?string $dbDir = null): array
    {
        $dbDir ??= LMS_ROOT . '/db';
        Db::exec('CREATE TABLE IF NOT EXISTS lms_migrations (name VARCHAR(120) PRIMARY KEY, applied_at DATETIME NOT NULL)');
        $done = array_column(Db::all('SELECT name FROM lms_migrations'), 'name');

        $files = ['0001_schema' => $dbDir . '/schema.sql'];
        foreach (glob($dbDir . '/migrations/*.sql') ?: [] as $f) {
            $files[basename($f, '.sql')] = $f;
        }
        ksort($files, SORT_STRING);

        $applied = [];
        foreach ($files as $name => $file) {
            if (in_array($name, $done, true)) {
                continue;
            }
            foreach (self::split((string) file_get_contents($file)) as $statement) {
                Db::exec($statement);
            }
            Db::insert('lms_migrations', ['name' => $name, 'applied_at' => Db::now()]);
            $applied[] = $name;
        }
        return $applied;
    }

    /**
     * Splits an SQL script into statements: respects single/double-quoted strings, strips `-- ` and block comments.
     * @return string[]
     */
    public static function split(string $sql): array
    {
        $out = [];
        $buf = '';
        $len = strlen($sql);
        $quote = null;
        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];
            $n = $sql[$i + 1] ?? '';
            if ($quote !== null) {
                $buf .= $c;
                if ($c === '\\' && $quote !== '`') {
                    $buf .= $n;
                    $i++;
                } elseif ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === '-' && $n === '-' && (($sql[$i + 2] ?? ' ') === ' ' || ($sql[$i + 2] ?? '') === "\n")) {
                $eol = strpos($sql, "\n", $i);
                $i = $eol === false ? $len : $eol - 1;
                continue;
            }
            if ($c === '/' && $n === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $len : $end + 1;
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;
                $buf .= $c;
                continue;
            }
            if ($c === ';') {
                $stmt = trim($buf);
                if ($stmt !== '') {
                    $out[] = $stmt;
                }
                $buf = '';
                continue;
            }
            $buf .= $c;
        }
        $stmt = trim($buf);
        if ($stmt !== '') {
            $out[] = $stmt;
        }
        return $out;
    }
}
