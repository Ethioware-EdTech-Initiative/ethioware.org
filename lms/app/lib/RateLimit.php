<?php
declare(strict_types=1);

namespace Lms;

/** Fixed-window rate limiter backed by lms_rate_limits (no Redis on shared hosting). */
final class RateLimit
{
    /** @return bool true when the action is allowed (and counted) */
    public static function hit(string $name, string $who, int $max, int $windowSeconds): bool
    {
        $bucket = hash('sha256', $name . '|' . $who);
        $now = time();
        $row = Db::one('SELECT attempts, expires_at FROM lms_rate_limits WHERE bucket = ?', [$bucket]);
        if ($row === null || strtotime((string) $row['expires_at'] . ' UTC') <= $now) {
            Db::upsert('lms_rate_limits', ['bucket' => $bucket, 'attempts' => 1, 'expires_at' => gmdate('Y-m-d H:i:s', $now + $windowSeconds)], ['bucket']);
            return true;
        }
        if ((int) $row['attempts'] >= $max) {
            return false;
        }
        Db::exec('UPDATE lms_rate_limits SET attempts = attempts + 1 WHERE bucket = ?', [$bucket]);
        return true;
    }
}
