<?php
declare(strict_types=1);

namespace Lms;

/** One row per person per day: enough to spot who has gone quiet, without tracking what they read. */
final class Activity
{
    public static function touch(int $userId): void
    {
        $now = Db::now();
        $day = Time::eat($now)->format('Y-m-d');
        if (!Db::insertIgnore('lms_activity_days', ['user_id' => $userId, 'day' => $day, 'page_views' => 1])) {
            Db::exec('UPDATE lms_activity_days SET page_views = CASE WHEN page_views < 60000 THEN page_views + 1 ELSE page_views END WHERE user_id = ? AND day = ?', [$userId, $day]);
        }
        Db::exec('UPDATE lms_users SET last_seen_at = ? WHERE id = ?', [$now, $userId]);
    }
}
