<?php
declare(strict_types=1);

namespace Lms;

use DateTimeImmutable;

/** "Ask for help": private questions to the team, answered within two working days (SOP §13), and promotable to the FAQ. */
final class HelpDesk
{
    public const TOPICS = [
        'deadlines' => 'Deadlines and extensions', 'khan_academy' => 'Khan Academy', 'assessment' => 'Scores and quizzes',
        'capstone_graduation' => 'Capstone and graduation', 'access' => 'Sign-in and access', 'payment' => 'Payment', 'other' => 'Something else',
    ];

    /** Two working days after the question, skipping Saturdays and Sundays in Addis Ababa. */
    public static function replyBy(string $createdUtc): string
    {
        $t = Time::eat($createdUtc);
        $left = 2;
        while ($left > 0) {
            $t = $t->modify('+1 day');
            if ((int) $t->format('N') <= 5) {
                $left--;
            }
        }
        return Calendar::toDb($t->setTimezone(Calendar::utc()));
    }

    public static function ask(int $userId, string $topic, string $body, string $placement = ''): int
    {
        if (!isset(self::TOPICS[$topic])) {
            throw new DomainError('bad_topic', 'Choose what your question is about.');
        }
        $body = trim(str_replace("\r\n", "\n", $body));
        if (mb_strlen($body) < 10 || mb_strlen($body) > 3000) {
            throw new DomainError('bad_body', 'Describe your question in 10 to 3000 characters.');
        }
        if (!RateLimit::hit('help', (string) $userId, 5, 3600)) {
            throw new DomainError('slow_down', 'You have sent several questions in the last hour. Please wait for a reply.');
        }
        $seat = Auth::seat($userId);
        $id = Db::insert('lms_help_requests', [
            'enrollment_id' => $seat['id'] ?? null, 'user_id' => $userId, 'topic' => $topic,
            'context_placement' => mb_substr($placement, 0, 60), 'body' => $body, 'created_at' => Db::now(),
        ]);
        $role = $topic === 'payment' ? 'operations' : 'program_lead';
        StaffTasks::task(isset($seat['cohort_id']) ? (int) $seat['cohort_id'] : null, $role, 'help_request', 'Answer a question: ' . self::TOPICS[$topic], "/lead/help/$id", self::replyBy(Db::now()), "help-$id");
        foreach (Db::all('SELECT user_id FROM lms_staff_roles WHERE role = ?', [$role]) as $s) {
            Notify::user((int) $s['user_id'], 'help_request', 'New question: ' . self::TOPICS[$topic], mb_strimwidth($body, 0, 200, '…'), "/lead/help/$id", "help-new-$id-" . $s['user_id']);
        }
        return $id;
    }

    /** @return array<string,mixed> */
    public static function get(int $id): array
    {
        return Db::one(
            "SELECT h.*, u.email, COALESCE(NULLIF(u.full_name, ''), u.email) AS name FROM lms_help_requests h JOIN lms_users u ON u.id = h.user_id WHERE h.id = ?",
            [$id]
        ) ?? throw new DomainError('no_request', 'That question does not exist.');
    }

    /** @return array<int,array<string,mixed>> */
    public static function replies(int $id): array
    {
        return Db::all("SELECT r.*, COALESCE(NULLIF(u.full_name, ''), u.email) AS name, u.kind FROM lms_help_replies r JOIN lms_users u ON u.id = r.user_id WHERE r.request_id = ? ORDER BY r.id", [$id]);
    }

    public static function reply(int $id, int $userId, string $body, bool $staff): void
    {
        $h = self::get($id);
        if (!$staff && (int) $h['user_id'] !== $userId) {
            throw new DomainError('not_yours', 'That question is not yours.');
        }
        $body = trim(str_replace("\r\n", "\n", $body));
        if ($body === '' || mb_strlen($body) > 3000) {
            throw new DomainError('bad_body', 'Write a reply of up to 3000 characters.');
        }
        if (!$staff && !RateLimit::hit('helpreply', (string) $userId, 20, 3600)) {
            throw new DomainError('slow_down', 'Please wait a little before writing again.');
        }
        $replyId = Db::insert('lms_help_replies', ['request_id' => $id, 'user_id' => $userId, 'body' => $body, 'created_at' => Db::now()]);
        if ($staff) {
            Db::exec("UPDATE lms_help_requests SET status = 'answered', first_response_at = COALESCE(first_response_at, ?), assigned_to = ? WHERE id = ?", [Db::now(), $userId, $id]);
            Db::exec('UPDATE lms_staff_tasks SET done_at = ?, done_by = ? WHERE dedupe_key = ? AND done_at IS NULL', [Db::now(), $userId, "help-$id"]);
            Notify::user((int) $h['user_id'], 'help_reply', 'Your question has a reply', mb_strimwidth($body, 0, 400, '…'), "/help/requests/$id", "help-reply-$replyId");
        } else {
            Db::exec("UPDATE lms_help_requests SET status = 'open' WHERE id = ?", [$id]);
            if ($h['assigned_to'] !== null) {
                Notify::user((int) $h['assigned_to'], 'help_request', 'A follow-up on a question', mb_strimwidth($body, 0, 200, '…'), "/lead/help/$id", "help-follow-$replyId");
            }
        }
    }

    public static function close(int $id, int $userId, bool $staff): void
    {
        $h = self::get($id);
        if (!$staff && (int) $h['user_id'] !== $userId) {
            throw new DomainError('not_yours', 'That question is not yours.');
        }
        Db::exec("UPDATE lms_help_requests SET status = 'closed' WHERE id = ?", [$id]);
        Db::exec('UPDATE lms_staff_tasks SET done_at = ?, done_by = ? WHERE dedupe_key = ? AND done_at IS NULL', [Db::now(), $userId, "help-$id"]);
    }

    /** @return array<int,array<string,mixed>> open first (oldest first), then recent others */
    public static function queue(?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', Calendar::utc());
        $rows = Db::all(
            "SELECT h.id, h.topic, h.status, h.body, h.created_at, COALESCE(NULLIF(u.full_name, ''), u.email) AS name
             FROM lms_help_requests h JOIN lms_users u ON u.id = h.user_id
             ORDER BY CASE h.status WHEN 'open' THEN 0 WHEN 'answered' THEN 1 ELSE 2 END, CASE WHEN h.status = 'open' THEN h.id ELSE -h.id END LIMIT 100"
        );
        foreach ($rows as &$r) {
            $r['reply_by'] = self::replyBy((string) $r['created_at']);
            $r['late'] = $r['status'] === 'open' && $r['reply_by'] < Calendar::toDb($now);
        }
        return $rows;
    }

    // ------------------------------------------------------------------ FAQ editing and promotion

    /** @param array<string,mixed> $in @return string slug */
    public static function saveFaq(?string $slug, array $in, int $actorId): string
    {
        $q = trim((string) ($in['question'] ?? ''));
        $a = trim(str_replace("\r\n", "\n", (string) ($in['answer_md'] ?? '')));
        $bucket = (string) ($in['bucket'] ?? '');
        if (mb_strlen($q) < 5 || mb_strlen($q) > 255 || $a === '' || mb_strlen($a) > 5000) {
            throw new DomainError('bad_faq', 'Give a question of 5 to 255 characters and an answer of up to 5000.');
        }
        if (!in_array($bucket, ['deadlines', 'khan_academy', 'assessment', 'capstone_graduation', 'access', 'learning'], true)) {
            throw new DomainError('bad_bucket', 'Choose a section.');
        }
        $places = implode(',', array_filter(array_map('trim', explode(',', (string) ($in['placements'] ?? '')))));
        if ($places !== '' && !preg_match('/^[a-z0-9_.:,]+$/', $places)) {
            throw new DomainError('bad_places', 'Placements are slot names such as week.header, separated by commas.');
        }
        $row = ['bucket' => $bucket, 'question' => $q, 'answer_md' => $a, 'placements' => mb_substr($places, 0, 400), 'is_published' => empty($in['is_published']) ? 0 : 1, 'edited_by' => $actorId];
        if ($slug === null) {
            $base = substr(trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($q)), '-'), 0, 60) ?: 'question';
            $slug = $base;
            for ($i = 2; Db::val('SELECT 1 FROM lms_faq_entries WHERE slug = ?', [$slug]) !== null; $i++) {
                $slug = "$base-$i";
            }
            Db::insert('lms_faq_entries', ['slug' => $slug] + $row + ['updated_at' => Db::now()]);
        } else {
            if (Db::val('SELECT 1 FROM lms_faq_entries WHERE slug = ?', [$slug]) === null) {
                throw new DomainError('no_faq', 'That entry does not exist.');
            }
            Db::exec('UPDATE lms_faq_entries SET bucket = ?, question = ?, answer_md = ?, placements = ?, is_published = ?, edited_by = ?, updated_at = ? WHERE slug = ?', [...array_values($row), Db::now(), $slug]);
        }
        Audit::log($actorId, 'faq.save', 'faq', $slug);
        return $slug;
    }
}
