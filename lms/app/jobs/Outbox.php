<?php
declare(strict_types=1);

namespace Lms;

use DateTimeImmutable;

/**
 * The `send_email` job: sends queued messages with back-off. A row is claimed before it is sent, so two overlapping
 * cron runs never send the same message twice. Messages older than MAX_AGE_DAYS are dropped, so switching email on
 * late does not flood people with stale news.
 */
final class Outbox
{
    public const MAX_ATTEMPTS = 6;
    public const MAX_AGE_DAYS = 7;
    private const BACKOFF_MINUTES = [5, 15, 60, 240, 720];

    /** @return array<string,int|string> */
    public static function send(?DateTimeImmutable $now = null, ?int $limit = null): array
    {
        $now ??= new DateTimeImmutable('now', Calendar::utc());
        if (!Mailer::configured()) {
            return ['sent' => 0, 'state' => 'email not configured'];
        }
        $cap = max(1, Config::int('LMS_MAIL_HOURLY_CAP', 200)); // shared hosts limit outgoing mail per hour
        $used = (int) Db::val('SELECT COUNT(*) FROM lms_email_outbox WHERE sent_at > ?', [Calendar::toDb($now->modify('-1 hour'))]);
        $limit = min($limit ?? 40, max(0, $cap - $used));
        $expired = Db::exec(
            "UPDATE lms_email_outbox SET attempts = ?, last_error = 'expired before it could be sent' WHERE sent_at IS NULL AND attempts < ? AND created_at < ?",
            [self::MAX_ATTEMPTS, self::MAX_ATTEMPTS, Calendar::toDb($now->modify('-' . self::MAX_AGE_DAYS . ' days'))]
        );
        $sent = 0;
        $failed = 0;
        if ($limit > 0) {
            $rows = Db::all(
                'SELECT * FROM lms_email_outbox WHERE sent_at IS NULL AND attempts < ? AND next_attempt_at <= ? ORDER BY id LIMIT ' . (int) $limit,
                [self::MAX_ATTEMPTS, Calendar::toDb($now)]
            );
            foreach ($rows as $row) {
                $n = (int) $row['attempts'] + 1;
                $claimed = Db::exec(
                    'UPDATE lms_email_outbox SET attempts = ?, next_attempt_at = ? WHERE id = ? AND attempts = ? AND sent_at IS NULL',
                    [$n, Calendar::toDb($now->modify('+30 minutes')), $row['id'], (int) $row['attempts']]
                );
                if ($claimed !== 1) {
                    continue;
                }
                try {
                    Mailer::send([
                        'to' => (string) $row['to_email'], 'subject' => (string) $row['subject'], 'text' => (string) $row['body_text'],
                        'html' => (string) $row['body_html'], 'ics' => $row['ics'], 'attachments' => self::attachments((string) $row['attachments']),
                    ]);
                    Db::exec('UPDATE lms_email_outbox SET sent_at = ?, last_error = NULL WHERE id = ?', [Calendar::toDb($now), $row['id']]);
                    $sent++;
                } catch (\InvalidArgumentException $e) {
                    Db::exec('UPDATE lms_email_outbox SET attempts = ?, last_error = ? WHERE id = ?', [self::MAX_ATTEMPTS, mb_substr($e->getMessage(), 0, 200), $row['id']]);
                    $failed++;
                } catch (\Throwable $e) {
                    $wait = self::BACKOFF_MINUTES[min($n - 1, count(self::BACKOFF_MINUTES) - 1)];
                    Db::exec('UPDATE lms_email_outbox SET next_attempt_at = ?, last_error = ? WHERE id = ?', [Calendar::toDb($now->modify("+$wait minutes")), mb_substr($e->getMessage(), 0, 200), $row['id']]);
                    $failed++;
                }
            }
        }
        return ['sent' => $sent, 'failed' => $failed, 'expired' => $expired];
    }

    /** @return array<int,array{filename:string,type:string,data:string}> */
    private static function attachments(string $json): array
    {
        $out = [];
        foreach (json_decode($json, true) ?: [] as $a) {
            $data = Storage::get((string) $a['sub'], (string) $a['name']);
            if ($data === null) {
                throw new \RuntimeException('Attachment is not on disk: ' . $a['name']);
            }
            $out[] = ['filename' => (string) ($a['as'] ?? $a['name']), 'type' => (string) ($a['type'] ?? 'application/octet-stream'), 'data' => $data];
        }
        return $out;
    }

    /** @return array{waiting:int,failed:int} for the admin page and `cron/run.php status` */
    public static function health(): array
    {
        return [
            'waiting' => (int) Db::val('SELECT COUNT(*) FROM lms_email_outbox WHERE sent_at IS NULL AND attempts < ?', [self::MAX_ATTEMPTS]),
            'failed' => (int) Db::val('SELECT COUNT(*) FROM lms_email_outbox WHERE sent_at IS NULL AND attempts >= ?', [self::MAX_ATTEMPTS]),
        ];
    }
}
