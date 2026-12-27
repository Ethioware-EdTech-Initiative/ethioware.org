<?php
declare(strict_types=1);

namespace Lms;

use DateTimeImmutable;

/**
 * Scheduled messages (plan §13 and §16): Friday "due soon", the daily digest of unread items, the staff daily summary,
 * and nightly clean-up including the 90-day chat retention. Each is safe to run twice.
 */
final class Reminders
{
    public const CHAT_RETENTION_DAYS = 90;

    /** Unfinished required items due within 72 hours. Run on Fridays. @return array{reminded:int} */
    public static function dueSoon(DateTimeImmutable $now): array
    {
        $rows = Db::all(
            "SELECT e.id, e.user_id, i.week_no, COUNT(*) AS n, MIN(p.due_at) AS due
             FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id
             JOIN lms_enrollments e ON e.id = p.enrollment_id JOIN lms_cohorts c ON c.id = e.cohort_id
             WHERE e.status = 'active' AND e.user_id IS NOT NULL AND c.status = 'running' AND p.status <> 'completed'
               AND i.tier = 'core' AND i.kind <> 'capstone' AND p.due_at > ? AND p.due_at <= ?
             GROUP BY e.id, e.user_id, i.week_no",
            [Calendar::toDb($now), Calendar::toDb($now->modify('+72 hours'))]
        );
        $n = 0;
        $day = $now->format('Ymd');
        foreach ($rows as $r) {
            $count = (int) $r['n'];
            Notify::user((int) $r['user_id'], 'due_soon', "Week {$r['week_no']} is due soon",
                "$count required item" . ($count === 1 ? ' is' : 's are') . ' still open, due ' . Time::due((string) $r['due']) . ' (Addis Ababa time).',
                '/week/' . (int) $r['week_no'], "due-{$r['id']}-{$r['week_no']}-$day");
            $n++;
        }
        return ['reminded' => $n];
    }

    /** One email a day for people on the daily digest: unread mentions and other in-app items never emailed. @return array{digests:int} */
    public static function digest(DateTimeImmutable $now): array
    {
        $since = Calendar::toDb($now->modify('-24 hours'));
        $users = Db::all(
            "SELECT DISTINCT u.id, u.email FROM lms_notifications n JOIN lms_users u ON u.id = n.user_id
             WHERE u.email_digest = 'daily' AND u.email <> '' AND u.deleted_at IS NULL AND n.read_at IS NULL AND n.emailed_at IS NULL AND n.created_at > ?",
            [$since]
        );
        $sent = 0;
        foreach ($users as $u) {
            $items = Db::all('SELECT id, title FROM lms_notifications WHERE user_id = ? AND read_at IS NULL AND emailed_at IS NULL AND created_at > ? ORDER BY id DESC LIMIT 10', [$u['id'], $since]);
            if (!$items) {
                continue;
            }
            Notify::email((string) $u['email'], 'Waiting for you in Ethioware Learning',
                "Since yesterday:\n- " . implode("\n- ", array_column($items, 'title')), '/notifications', 'digest-' . $u['id'] . '-' . $now->format('Ymd'));
            foreach ($items as $it) {
                Db::exec('UPDATE lms_notifications SET emailed_at = ? WHERE id = ?', [Calendar::toDb($now), $it['id']]);
            }
            $sent++;
        }
        return ['digests' => $sent];
    }

    /** Daily summary to staff: overdue replies, extension SLA, failed jobs, failed email, drafts awaiting approval. @return array{sent:int} */
    public static function staffSummary(DateTimeImmutable $now): array
    {
        $old = Calendar::toDb($now->modify('-48 hours'));
        $facts = [
            'program_lead' => [
                'extension requests older than 48 hours' => (int) Db::val("SELECT COUNT(*) FROM lms_extension_requests WHERE status = 'pending' AND created_at < ?", [$old]),
                'help questions waiting more than 48 hours' => (int) Db::val("SELECT COUNT(*) FROM lms_help_requests WHERE status = 'open' AND created_at < ?", [$old]),
            ],
            'education_lead' => [
                'draft certificates awaiting approval' => (int) Db::val("SELECT COUNT(*) FROM lms_certificates WHERE status = 'draft'"),
                'recommendation letters waiting' => (int) Db::val("SELECT COUNT(*) FROM lms_recommendation_requests WHERE status IN ('requested','drafting')"),
            ],
            'operations' => [
                'payments waiting more than 48 hours' => (int) Db::val("SELECT COUNT(*) FROM lms_payments WHERE status IN ('submitted','unmatched') AND created_at < ?", [$old]),
            ],
            'admin' => [
                'background jobs that failed in the last day' => (int) Db::val("SELECT COUNT(*) FROM lms_job_runs WHERE result LIKE 'ERROR%' AND started_at > ?", [Calendar::toDb($now->modify('-24 hours'))]),
                'emails that could not be delivered' => Outbox::health()['failed'],
            ],
        ];
        $sent = 0;
        foreach ($facts as $role => $counts) {
            $counts = array_filter($counts);
            if (!$counts) {
                continue;
            }
            $lines = [];
            foreach ($counts as $label => $n) {
                $lines[] = "$n $label";
            }
            foreach (Db::all('SELECT u.id, u.email FROM lms_staff_roles r JOIN lms_users u ON u.id = r.user_id WHERE r.role = ? AND u.email <> ? AND u.deleted_at IS NULL', [$role, '']) as $u) {
                Notify::email((string) $u['email'], 'Ethioware Learning: needs attention today', "- " . implode("\n- ", $lines), '/lead', "staff-sum-$role-{$u['id']}-" . $now->format('Ymd'));
                $sent++;
            }
        }
        return ['sent' => $sent];
    }

    /** The review request to each graduate who attended, once, within the two days after graduation (SOP §9.6.5). @return array{sent:int} */
    public static function reviewRequests(DateTimeImmutable $now): array
    {
        $url = Settings::get('trustpilot_url');
        $sent = 0;
        if ($url === '') {
            return ['sent' => 0];
        }
        $rows = Db::all(
            "SELECT e.id, e.user_id FROM lms_enrollments e JOIN lms_cohorts c ON c.id = e.cohort_id
             WHERE e.graduation_attended = 1 AND e.user_id IS NOT NULL AND c.graduation_at IS NOT NULL AND c.graduation_at <= ? AND c.graduation_at > ?",
            [Calendar::toDb($now->modify('-3 hours')), Calendar::toDb($now->modify('-48 hours'))]
        );
        foreach ($rows as $r) {
            if (Db::val("SELECT 1 FROM lms_notifications WHERE user_id = ? AND kind = 'review_request'", [$r['user_id']]) !== null) {
                continue;
            }
            Notify::user((int) $r['user_id'], 'review_request', 'Congratulations on graduating', "Would you tell others about your experience? It takes two minutes: $url", '/certificate', 'review-' . $r['id']);
            $sent++;
        }
        return ['sent' => $sent];
    }

    /** Nightly housekeeping. @return array<string,int> */
    public static function cleanup(DateTimeImmutable $now): array
    {
        $out = [
            'sessions' => Db::exec('DELETE FROM lms_sessions WHERE expires_at < ?', [Calendar::toDb($now)]),
            'rate_limits' => Db::exec('DELETE FROM lms_rate_limits WHERE expires_at < ?', [Calendar::toDb($now)]),
            'job_runs' => Db::exec('DELETE FROM lms_job_runs WHERE started_at < ?', [Calendar::toDb($now->modify('-30 days'))]),
            'old_email' => Db::exec('DELETE FROM lms_email_outbox WHERE created_at < ?', [Calendar::toDb($now->modify('-90 days'))]),
            'chat_messages' => 0,
        ];
        // Chat is read-only once a cohort closes and is deleted 90 days later, except messages still under review.
        $cutoff = Calendar::toDb($now->modify('-' . self::CHAT_RETENTION_DAYS . ' days'));
        $rows = Db::all(
            'SELECT m.id, m.file_id FROM lms_messages m JOIN lms_channels ch ON ch.id = m.channel_id JOIN lms_cohorts c ON c.id = ch.cohort_id
             WHERE c.closed_at IS NOT NULL AND c.closed_at < ?
               AND NOT EXISTS (SELECT 1 FROM lms_message_reports r WHERE r.message_id = m.id AND r.resolved_by IS NULL)
             LIMIT 2000',
            [$cutoff]
        );
        foreach ($rows as $r) {
            if ($r['file_id'] !== null) {
                Uploads::remove((string) $r['file_id']);
            }
            Db::exec('DELETE FROM lms_message_reports WHERE message_id = ?', [$r['id']]);
            Db::exec('DELETE FROM lms_messages WHERE id = ?', [$r['id']]);
            $out['chat_messages']++;
        }
        return $out;
    }
}
