<?php
declare(strict_types=1);

namespace Lms;

/**
 * In-app notification, a queued email (sent by the cron `send_email` job) and, where the person has turned it on, a
 * browser push.
 */
final class Notify
{
    /**
     * @param string $dedupeKey stable key so a cron re-run or a double click never queues the same email twice
     * @param array{ics?:string,attachments?:array<int,array<string,string>>} $extra
     */
    public static function user(int $userId, string $kind, string $title, string $body, string $url, string $dedupeKey, bool $email = true, array $extra = []): void
    {
        $who = Db::one('SELECT email, email_digest FROM lms_users WHERE id = ?', [$userId]);
        Db::insert('lms_notifications', [
            'user_id' => $userId, 'kind' => $kind, 'title' => mb_substr($title, 0, 200),
            'body' => mb_substr($body, 0, 600), 'url' => mb_substr($url, 0, 300), 'created_at' => Db::now(),
        ]);
        // Someone who asked for instant email gets the quieter events (mentions) by email too.
        if (!$email && $kind === 'mention' && ($who['email_digest'] ?? '') === 'instant') {
            $email = true;
        }
        if ($email && (string) ($who['email'] ?? '') !== '') {
            self::email((string) $who['email'], $title, $body, $url, $dedupeKey, $extra);
            Db::exec('UPDATE lms_notifications SET emailed_at = ? WHERE user_id = ? AND kind = ? AND emailed_at IS NULL', [Db::now(), $userId, $kind]);
        }
    }

    /** @param array{ics?:string,attachments?:array<int,array<string,string>>} $extra */
    public static function email(string $to, string $subject, string $body, string $url, string $dedupeKey, array $extra = []): void
    {
        $link = $url !== '' ? (str_starts_with($url, 'http') ? $url : Config::baseUrl() . $url) : '';
        $text = $body . ($link !== '' ? "\n\n$link" : '') . "\n\n— Ethioware Learning";
        $html = '<p>' . nl2br(e($body)) . '</p>' . ($link !== '' ? '<p><a href="' . e($link) . '">' . e($link) . '</a></p>' : '')
            . '<p style="color:#666">Ethioware Learning</p>';
        Db::insertIgnore('lms_email_outbox', [
            'to_email' => $to, 'subject' => mb_substr($subject, 0, 200), 'body_html' => $html, 'body_text' => $text,
            'ics' => $extra['ics'] ?? null,
            'attachments' => empty($extra['attachments']) ? null : json_encode($extra['attachments']),
            'dedupe_key' => substr($dedupeKey, 0, 120), 'next_attempt_at' => Db::now(), 'created_at' => Db::now(),
        ]);
    }
}
