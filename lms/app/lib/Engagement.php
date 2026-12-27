<?php
declare(strict_types=1);

namespace Lms;

use DateTimeImmutable;

/** Who has gone quiet, and the one-click nudge (SOP §8.1, §12.4). */
final class Engagement
{
    public const NUDGE_TEXT = "Hi {name}, we have not seen you in Ethioware Learning this week. Is anything in the way? "
        . "Your week page shows what is open: {link}. If you need more time, use \"Give me more time\", or just reply here.";

    /**
     * Seats of a cohort with their last sign of life (a visit or a completed item).
     * @return array<int,array<string,mixed>> each with last_day (Y-m-d or null) and days_quiet
     */
    public static function seats(int $cohortId, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', Calendar::utc());
        $rows = Db::all(
            "SELECT e.id, e.user_id, e.status, e.invite_email, e.onboarding_done_at, e.ka_joined_at, e.self_extension_used_at, e.track_id, t.title AS track_title, c.starts_on,
                    COALESCE(NULLIF(u.full_name, ''), e.invite_email) AS name,
                    (SELECT MAX(a.day) FROM lms_activity_days a WHERE a.user_id = e.user_id) AS visit_day,
                    (SELECT MAX(p.completed_at) FROM lms_progress p WHERE p.enrollment_id = e.id) AS done_at
             FROM lms_enrollments e JOIN lms_tracks t ON t.id = e.track_id JOIN lms_cohorts c ON c.id = e.cohort_id LEFT JOIN lms_users u ON u.id = e.user_id
             WHERE e.cohort_id = ? AND e.status IN ('invited','active','completed','not_completed') ORDER BY t.sort_order, name",
            [$cohortId]
        );
        $today = new DateTimeImmutable($now->setTimezone(Calendar::eat())->format('Y-m-d'));
        foreach ($rows as &$r) {
            $days = array_filter([
                $r['visit_day'] !== null ? substr((string) $r['visit_day'], 0, 10) : null,
                $r['done_at'] !== null ? Time::eat((string) $r['done_at'])->format('Y-m-d') : null,
            ]);
            $r['last_day'] = $days ? max($days) : null;
            $from = new DateTimeImmutable($r['last_day'] ?? (string) $r['starts_on']);
            $r['days_quiet'] = $from > $today ? 0 : (int) $from->diff($today)->days;
        }
        return $rows;
    }

    /** No sign of life since Monday of the current week. @return array<int,array<string,mixed>> */
    public static function quietThisWeek(int $cohortId, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', Calendar::utc());
        $start = (string) Db::val('SELECT starts_on FROM lms_cohorts WHERE id = ?', [$cohortId]);
        $week = max(1, min(Calendar::COHORT_WEEKS, Calendar::weekAt($start, $now)));
        $monday = Calendar::weekOpens($start, $week)->setTimezone(Calendar::eat())->format('Y-m-d');
        return array_values(array_filter(self::seats($cohortId, $now), static fn($s) => $s['status'] !== 'completed' && ($s['last_day'] === null || $s['last_day'] < $monday)));
    }

    /**
     * Sends the nudge: a private chat message to people who have signed in, the invitation again to those who have not.
     * At most one a day per seat.
     * @param int[] $enrolmentIds
     * @return int how many were sent
     */
    public static function nudge(int $cohortId, array $enrolmentIds, string $text, int $actorId): int
    {
        $text = trim($text) !== '' ? trim($text) : self::NUDGE_TEXT;
        if (mb_strlen($text) > 1500) {
            throw new DomainError('too_long', 'Keep the message under 1500 characters.');
        }
        $sent = 0;
        foreach (self::seats($cohortId) as $s) {
            if (!in_array((int) $s['id'], $enrolmentIds, true)) {
                continue;
            }
            $key = 'nudge-' . $s['id'] . '-' . gmdate('Ymd');
            if (!RateLimit::hit('nudge', (string) $s['id'], 1, 20 * 3600)) {
                continue;
            }
            if ($s['user_id'] === null) {
                Cohorts::invite((int) $s['id'], $key);
            } else {
                $first = trim(explode(' ', (string) $s['name'])[0]);
                if (str_contains($first, '@')) {
                    $first = 'there';
                }
                $body = strtr($text, ['{name}' => $first, '{link}' => Config::baseUrl() . '/dashboard']);
                if (Config::feature('chat')) {
                    Chat::post($actorId, Chat::directFor((int) $s['user_id'], $cohortId), $body);
                } else {
                    Notify::user((int) $s['user_id'], 'nudge', 'A message from the Ethioware team', $body, '/dashboard', $key);
                }
            }
            $sent++;
        }
        Audit::log($actorId, 'nudge', 'cohort', $cohortId, ['sent' => $sent]);
        return $sent;
    }

    /** Two quiet weeks: the Program Lead checks in. Four: the Education Lead is told (SOP §12.4). @return int tasks created */
    public static function flag(DateTimeImmutable $now): int
    {
        $n = 0;
        foreach (Db::all("SELECT id, name, starts_on FROM lms_cohorts WHERE status = 'running'") as $c) {
            if ($now < Calendar::weekOpens((string) $c['starts_on'], 3)) {
                continue;
            }
            foreach (self::seats((int) $c['id'], $now) as $s) {
                if (!in_array($s['status'], ['active', 'invited'], true) || $s['days_quiet'] < 14) {
                    continue;
                }
                $url = '/lead/enrollments/' . (int) $s['id'];
                $since = $s['last_day'] ?? 'the start';
                $n += StaffTasks::task((int) $c['id'], 'program_lead', 'inactive_2w', "Check in with {$s['name']}: quiet since $since", $url, Calendar::toDb($now), "quiet2-{$s['id']}-$since");
                if ($s['days_quiet'] >= 28) {
                    $n += StaffTasks::task((int) $c['id'], 'education_lead', 'inactive_4w', "{$s['name']} has been quiet for four weeks ({$c['name']})", $url, Calendar::toDb($now), "quiet4-{$s['id']}-$since");
                }
            }
        }
        return $n;
    }
}
