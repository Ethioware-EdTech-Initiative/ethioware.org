<?php
declare(strict_types=1);

namespace Lms;

/**
 * Cohort chat (replaces the Telegram group). Channels per cohort, plain-text messages, moderation, unread markers.
 * Transport is polling (plan §3.5); this class is transport-free so the tests cover every rule.
 *
 * Visibility: a learner sees #announcements, #general, #help, their own track's channel and their own direct channel with the team.
 * Staff see every channel and every direct channel. There are no learner-to-learner direct messages (safeguarding, plan §9.1).
 */
final class Chat
{
    public const MAX_LEN = 2000;
    public const EDIT_WINDOW_MINUTES = 15;
    public const RATE_MAX = 10;
    public const RATE_WINDOW = 60;
    public const PAGE = 60;

    // ------------------------------------------------------------------ channels

    /** Creates the standard channels of a cohort. Safe to call again. */
    public static function ensureChannels(int $cohortId): void
    {
        $have = array_column(Db::all('SELECT kind, track_id FROM lms_channels WHERE cohort_id = ? AND kind <> ?', [$cohortId, 'direct']), null);
        $has = static function (string $kind, ?int $track) use ($have): bool {
            foreach ($have as $h) {
                if ($h['kind'] === $kind && ($h['track_id'] === null ? null : (int) $h['track_id']) === $track) {
                    return true;
                }
            }
            return false;
        };
        $std = [
            ['announcements', 'announcements', 0],
            ['general', 'general', 1],
            ['help', 'help', 1],
            ['staff', 'staff', 0],
        ];
        foreach ($std as [$kind, $title, $learnersPost]) {
            if (!$has($kind, null)) {
                Db::insert('lms_channels', ['cohort_id' => $cohortId, 'kind' => $kind, 'title' => $title, 'learners_can_post' => $learnersPost, 'created_at' => Db::now()]);
            }
        }
        $tracks = Db::all('SELECT t.id, t.slug FROM lms_tracks t JOIN lms_cohort_tracks ct ON ct.track_id = t.id WHERE ct.cohort_id = ? ORDER BY t.sort_order', [$cohortId]);
        if (count($tracks) > 1) {
            foreach ($tracks as $t) {
                if (!$has('track', (int) $t['id'])) {
                    Db::insert('lms_channels', ['cohort_id' => $cohortId, 'track_id' => (int) $t['id'], 'kind' => 'track', 'title' => (string) $t['slug'], 'learners_can_post' => 1, 'created_at' => Db::now()]);
                }
            }
        }
    }

    /** Roles that run the chat. Operations (payments) deliberately cannot read learners' private messages. */
    public const TEAM_ROLES = ['program_lead', 'education_lead', 'admin'];

    public static function isStaff(int $userId): bool
    {
        return Db::val("SELECT 1 FROM lms_staff_roles WHERE user_id = ? AND role IN ('program_lead','education_lead','admin')", [$userId]) !== null;
    }

    /** The learner's seat in a cohort that may use chat, or null. */
    private static function seatIn(int $userId, int $cohortId): ?array
    {
        return Db::one(
            "SELECT id, track_id FROM lms_enrollments WHERE user_id = ? AND cohort_id = ? AND status IN ('invited','active','completed','not_completed') LIMIT 1",
            [$userId, $cohortId]
        );
    }

    public static function channel(int $channelId): ?array
    {
        return Db::one('SELECT ch.*, c.status AS cohort_status, c.name AS cohort_name FROM lms_channels ch JOIN lms_cohorts c ON c.id = ch.cohort_id WHERE ch.id = ?', [$channelId]);
    }

    /** May this person read this channel? */
    public static function canView(int $userId, array $ch): bool
    {
        if (self::isStaff($userId)) {
            return true;
        }
        $seat = self::seatIn($userId, (int) $ch['cohort_id']);
        if ($seat === null || $ch['archived_at'] !== null) {
            return false;
        }
        return match ($ch['kind']) {
            'announcements', 'general', 'help' => true,
            'track' => (int) $ch['track_id'] === (int) $seat['track_id'],
            'direct' => Db::val('SELECT 1 FROM lms_channel_members WHERE channel_id = ? AND user_id = ?', [$ch['id'], $userId]) !== null,
            default => false,
        };
    }

    /** @throws DomainError with a plain-language reason when the person may not post here right now */
    public static function assertCanPost(int $userId, array $ch): void
    {
        if (!self::canView($userId, $ch)) {
            throw new DomainError('no_access', 'You do not have access to that channel.');
        }
        if ($ch['archived_at'] !== null || $ch['cohort_status'] === 'closed') {
            throw new DomainError('read_only', 'This cohort has ended, so its chat is read-only.');
        }
        $staff = self::isStaff($userId);
        if (!$staff && (int) $ch['learners_can_post'] === 0) {
            throw new DomainError('staff_only', 'Only the Ethioware team posts in #' . $ch['title'] . '. Ask in #help or #general instead.');
        }
        if (!$staff && $ch['kind'] !== 'direct' && self::mutedUntil($userId, (int) $ch['cohort_id']) !== null) {
            throw new DomainError('muted', 'You cannot post in the group channels for a while. You can still message the team directly.');
        }
    }

    /** @return string|null UTC time the mute ends, or null when not muted */
    public static function mutedUntil(int $userId, int $cohortId): ?string
    {
        $v = Db::val(
            'SELECT MAX(m.muted_until) FROM lms_channel_members m JOIN lms_channels c ON c.id = m.channel_id WHERE m.user_id = ? AND c.cohort_id = ? AND m.muted_until > ?',
            [$userId, $cohortId, Db::now()]
        );
        return $v === null ? null : (string) $v;
    }

    /**
     * Channels this person can open, with unread counts. Direct channels are only listed for learners (their own);
     * staff use inbox().
     * @return array<int,array<string,mixed>>
     */
    public static function channelsFor(int $userId): array
    {
        if (self::isStaff($userId)) {
            $rows = Db::all(
                "SELECT ch.*, c.name AS cohort_name, c.status AS cohort_status, c.starts_on FROM lms_channels ch JOIN lms_cohorts c ON c.id = ch.cohort_id
                 WHERE ch.kind <> 'direct' AND ch.archived_at IS NULL AND c.status <> 'draft' ORDER BY c.starts_on DESC, ch.id"
            );
        } else {
            $rows = Db::all(
                "SELECT DISTINCT ch.*, c.name AS cohort_name, c.status AS cohort_status, c.starts_on
                 FROM lms_channels ch JOIN lms_cohorts c ON c.id = ch.cohort_id
                 JOIN lms_enrollments e ON e.cohort_id = ch.cohort_id AND e.user_id = ? AND e.status IN ('invited','active','completed','not_completed')
                 WHERE ch.archived_at IS NULL AND ch.kind IN ('announcements','general','help','track')
                   AND (ch.kind <> 'track' OR ch.track_id = e.track_id)
                 ORDER BY c.starts_on DESC, ch.id",
                [$userId]
            );
            foreach (Db::all(
                "SELECT ch.*, c.name AS cohort_name, c.status AS cohort_status, c.starts_on FROM lms_channels ch JOIN lms_cohorts c ON c.id = ch.cohort_id
                 JOIN lms_channel_members m ON m.channel_id = ch.id AND m.user_id = ? WHERE ch.kind = 'direct' ORDER BY ch.id",
                [$userId]
            ) as $d) {
                $d['title'] = 'Message the team';
                $rows[] = $d;
            }
        }
        $unread = self::unreadByChannel($userId, array_map(static fn($r) => (int) $r['id'], $rows));
        foreach ($rows as &$r) {
            $r['unread'] = $unread[(int) $r['id']] ?? 0;
        }
        return $rows;
    }

    /** @param int[] $channelIds @return array<int,int> */
    public static function unreadByChannel(int $userId, array $channelIds): array
    {
        if (!$channelIds) {
            return [];
        }
        $rows = Db::all(
            'SELECT ch.id, (SELECT COUNT(*) FROM lms_messages m WHERE m.channel_id = ch.id AND m.user_id <> ? AND m.deleted_at IS NULL
                            AND m.id > COALESCE((SELECT cm.last_read_message_id FROM lms_channel_members cm WHERE cm.channel_id = ch.id AND cm.user_id = ?), 0)) AS n
             FROM lms_channels ch WHERE ch.id IN (' . Db::marks(count($channelIds)) . ')',
            array_merge([$userId, $userId], $channelIds)
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['id']] = (int) $r['n'];
        }
        return $out;
    }

    public static function unreadTotal(int $userId): int
    {
        $total = 0;
        foreach (self::channelsFor($userId) as $c) {
            $total += (int) $c['unread'];
        }
        if (self::isStaff($userId)) {
            foreach (self::inbox($userId) as $d) {
                $total += (int) $d['unread'];
            }
        }
        return $total;
    }

    /** The learner's private channel with the team in a cohort (created on first use). */
    public static function directFor(int $learnerUserId, int $cohortId): int
    {
        if (self::seatIn($learnerUserId, $cohortId) === null) {
            throw new DomainError('no_access', 'You do not have a seat in that cohort.');
        }
        $id = Db::val(
            "SELECT ch.id FROM lms_channels ch JOIN lms_channel_members m ON m.channel_id = ch.id AND m.user_id = ? WHERE ch.cohort_id = ? AND ch.kind = 'direct'",
            [$learnerUserId, $cohortId]
        );
        if ($id !== null) {
            return (int) $id;
        }
        return Db::tx(static function () use ($learnerUserId, $cohortId): int {
            $name = self::displayName($learnerUserId);
            $cid = Db::insert('lms_channels', ['cohort_id' => $cohortId, 'kind' => 'direct', 'title' => 'DM: ' . $name, 'learners_can_post' => 1, 'created_at' => Db::now()]);
            Db::insert('lms_channel_members', ['channel_id' => $cid, 'user_id' => $learnerUserId, 'notify' => 'all']);
            return $cid;
        });
    }

    /** Staff view of all direct channels, newest activity first. @return array<int,array<string,mixed>> */
    public static function inbox(int $staffId, int $limit = 100): array
    {
        $rows = Db::all(
            "SELECT ch.id, ch.title, ch.cohort_id, c.name AS cohort_name,
                    (SELECT MAX(m.id) FROM lms_messages m WHERE m.channel_id = ch.id AND m.deleted_at IS NULL) AS last_id
             FROM lms_channels ch JOIN lms_cohorts c ON c.id = ch.cohort_id WHERE ch.kind = 'direct' ORDER BY last_id DESC LIMIT " . (int) $limit
        );
        $rows = array_values(array_filter($rows, static fn($r) => $r['last_id'] !== null));
        $unread = self::unreadByChannel($staffId, array_map(static fn($r) => (int) $r['id'], $rows));
        foreach ($rows as &$r) {
            $r['unread'] = $unread[(int) $r['id']] ?? 0;
            $last = Db::one('SELECT m.body, m.user_id, m.created_at FROM lms_messages m WHERE m.id = ?', [$r['last_id']]);
            $r['last_body'] = $last['body'] ?? '';
            $r['last_at'] = $last['created_at'] ?? null;
            $r['waiting'] = $last !== null && !self::isStaff((int) $last['user_id']);
        }
        return $rows;
    }

    // ------------------------------------------------------------------ people

    /** Learners appear as "Firstname L."; the team appears with full names. */
    public static function displayName(int $userId): string
    {
        $u = Db::one('SELECT full_name, display_name, email FROM lms_users WHERE id = ?', [$userId]);
        if ($u === null) {
            return 'Someone';
        }
        $name = trim((string) ($u['display_name'] ?: $u['full_name']));
        if ($name === '') {
            $name = (string) strstr((string) $u['email'], '@', true) ?: 'Learner';
        }
        if (self::isStaff($userId)) {
            return $name;
        }
        $parts = preg_split('/\s+/u', $name) ?: [$name];
        return count($parts) > 1 ? $parts[0] . ' ' . mb_strtoupper(mb_substr(end($parts), 0, 1)) . '.' : $parts[0];
    }

    // ------------------------------------------------------------------ posting

    /** @return int message id */
    public static function post(int $userId, int $channelId, string $body, ?int $replyTo = null, bool $emailAnnouncement = true, ?string $fileId = null): int
    {
        $ch = self::channel($channelId) ?? throw new DomainError('no_channel', 'That channel does not exist.');
        self::assertCanPost($userId, $ch);
        $body = $fileId !== null && trim($body) === '' ? 'Shared a file' : self::clean($body);
        if ($replyTo !== null) {
            $orig = Db::val('SELECT channel_id FROM lms_messages WHERE id = ?', [$replyTo]);
            if ($orig === null || (int) $orig !== $channelId) {
                $replyTo = null;
            }
        }
        // Staff are not throttled: a one-click nudge writes to many learners at once.
        if (!self::isStaff($userId) && !RateLimit::hit('chat', (string) $userId, self::RATE_MAX, self::RATE_WINDOW)) {
            throw new DomainError('slow_down', 'You are sending messages very quickly. Wait a moment and try again.');
        }
        $id = Db::insert('lms_messages', ['channel_id' => $channelId, 'user_id' => $userId, 'body' => $body, 'reply_to_id' => $replyTo, 'file_id' => $fileId, 'created_at' => Db::now()]);
        self::markRead($userId, $channelId, $id);
        self::notifyAfterPost($userId, $ch, $id, $body, $emailAnnouncement);
        return $id;
    }

    public static function clean(string $body): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $body = preg_replace('/[^\P{C}\n\t]/u', '', $body) ?? '';
        $body = preg_replace("/\n{3,}/", "\n\n", trim($body)) ?? '';
        if ($body === '') {
            throw new DomainError('empty', 'Write something first.');
        }
        if (mb_strlen($body) > self::MAX_LEN) {
            throw new DomainError('too_long', 'That message is too long. Keep it under ' . self::MAX_LEN . ' characters or split it.');
        }
        return $body;
    }

    private static function notifyAfterPost(int $userId, array $ch, int $messageId, string $body, bool $emailAnnouncement = true): void
    {
        $url = Config::feature('chat') ? '/chat/' . (int) $ch['id'] : '/notifications';
        $name = self::displayName($userId);
        $staffPosted = self::isStaff($userId);
        $excerpt = mb_strimwidth($body, 0, 200, '…');
        if ($ch['kind'] === 'announcements' && $staffPosted) {
            foreach (Db::all("SELECT DISTINCT user_id FROM lms_enrollments WHERE cohort_id = ? AND user_id IS NOT NULL AND status IN ('active','invited')", [$ch['cohort_id']]) as $r) {
                Notify::user((int) $r['user_id'], 'announcement', 'New announcement: ' . $ch['cohort_name'], $excerpt, $url, "chat-ann-$messageId-" . $r['user_id'], $emailAnnouncement);
            }
            return;
        }
        if ($ch['kind'] === 'direct') {
            if ($staffPosted) {
                $learner = (int) Db::val('SELECT user_id FROM lms_channel_members WHERE channel_id = ? ORDER BY user_id LIMIT 1', [$ch['id']]);
                if ($learner > 0 && $learner !== $userId) {
                    Notify::user($learner, 'dm', 'The Ethioware team replied to you', $excerpt, $url, "chat-dm-$messageId");
                }
            }
            return;
        }
        foreach (self::mentioned((int) $ch['id'], $body) as $uid) {
            if ($uid !== $userId) {
                Notify::user($uid, 'mention', "$name mentioned you in #" . $ch['title'], $excerpt, $url, "chat-mention-$messageId-$uid", false);
            }
        }
    }

    /** Users who can see the channel, keyed by lower-case first name. Only unique first names can be mentioned. @return array<string,int> */
    private static function handles(int $channelId): array
    {
        $ch = self::channel($channelId);
        if ($ch === null) {
            return [];
        }
        $ids = array_column(Db::all(
            "SELECT DISTINCT user_id FROM lms_enrollments WHERE cohort_id = ? AND user_id IS NOT NULL AND status IN ('invited','active','completed','not_completed')"
            . ($ch['kind'] === 'track' ? ' AND track_id = ' . (int) $ch['track_id'] : ''),
            [$ch['cohort_id']]
        ), 'user_id');
        $ids = array_merge($ids, array_column(Db::all("SELECT DISTINCT user_id FROM lms_staff_roles WHERE role IN ('program_lead','education_lead','admin')"), 'user_id'));
        $count = [];
        $who = [];
        foreach (array_unique(array_map('intval', $ids)) as $uid) {
            $first = mb_strtolower(explode(' ', self::displayName($uid))[0]);
            $count[$first] = ($count[$first] ?? 0) + 1;
            $who[$first] = $uid;
        }
        return array_intersect_key($who, array_filter($count, static fn($n) => $n === 1));
    }

    /** @return int[] */
    public static function mentioned(int $channelId, string $body): array
    {
        if (!str_contains($body, '@')) {
            return [];
        }
        preg_match_all('/(?<![\p{L}\p{N}])@([\p{L}][\p{L}\p{N}._-]{0,30})/u', $body, $m);
        $handles = self::handles($channelId);
        $out = [];
        foreach ($m[1] as $tok) {
            $k = mb_strtolower(rtrim($tok, '._-'));
            if (isset($handles[$k])) {
                $out[$handles[$k]] = $handles[$k];
            }
        }
        return array_values($out);
    }

    // ------------------------------------------------------------------ editing and moderation

    private static function message(int $id): array
    {
        return Db::one('SELECT m.*, ch.cohort_id, ch.kind AS channel_kind, ch.title AS channel_title FROM lms_messages m JOIN lms_channels ch ON ch.id = m.channel_id WHERE m.id = ?', [$id])
            ?? throw new DomainError('no_message', 'That message does not exist.');
    }

    private static function withinEditWindow(array $m): bool
    {
        return strtotime((string) $m['created_at'] . ' UTC') + self::EDIT_WINDOW_MINUTES * 60 >= time();
    }

    public static function edit(int $userId, int $messageId, string $body): void
    {
        $m = self::message($messageId);
        if ((int) $m['user_id'] !== $userId || $m['deleted_at'] !== null) {
            throw new DomainError('not_yours', 'You can only edit your own messages.');
        }
        if (!self::withinEditWindow($m)) {
            throw new DomainError('too_late', 'Messages can be edited for ' . self::EDIT_WINDOW_MINUTES . ' minutes after sending.');
        }
        self::assertCanPost($userId, self::channel((int) $m['channel_id']));
        Db::exec('UPDATE lms_messages SET body = ?, edited_at = ? WHERE id = ?', [self::clean($body), Db::now(), $messageId]);
    }

    /** Authors may delete their own message in the edit window; staff may delete any message but must give a reason. */
    public static function remove(int $userId, int $messageId, string $reason = ''): void
    {
        $m = self::message($messageId);
        if ($m['deleted_at'] !== null) {
            return;
        }
        $staff = self::isStaff($userId);
        $own = (int) $m['user_id'] === $userId;
        if (!$staff && !($own && self::withinEditWindow($m))) {
            throw new DomainError('not_yours', 'You can only delete your own messages for ' . self::EDIT_WINDOW_MINUTES . ' minutes after sending.');
        }
        if ($staff && !$own && trim($reason) === '') {
            throw new DomainError('reason_needed', 'Say why you are removing this message. The reason is kept in the audit log.');
        }
        Db::exec('UPDATE lms_messages SET deleted_at = ?, deleted_by = ?, is_pinned = 0 WHERE id = ?', [Db::now(), $userId, $messageId]);
        if ($staff && !$own) {
            Audit::log($userId, 'chat.delete', 'message', $messageId, ['reason' => mb_substr($reason, 0, 200), 'author' => (int) $m['user_id']]);
            Db::exec('UPDATE lms_message_reports SET resolved_by = ? WHERE message_id = ? AND resolved_by IS NULL', [$userId, $messageId]);
        }
    }

    public static function pin(int $staffId, int $messageId, bool $pinned): void
    {
        self::requireStaff($staffId);
        $m = self::message($messageId);
        if ($m['deleted_at'] !== null) {
            throw new DomainError('deleted', 'That message was removed.');
        }
        Db::exec('UPDATE lms_messages SET is_pinned = ? WHERE id = ?', [$pinned ? 1 : 0, $messageId]);
        Audit::log($staffId, $pinned ? 'chat.pin' : 'chat.unpin', 'message', $messageId);
    }

    public static function markAnswered(int $staffId, int $messageId, bool $answered = true): void
    {
        self::requireStaff($staffId);
        $m = self::message($messageId);
        if ($m['channel_kind'] !== 'help') {
            throw new DomainError('not_help', 'Only questions in #help can be marked answered.');
        }
        Db::exec('UPDATE lms_messages SET answered_at = ? WHERE id = ?', [$answered ? Db::now() : null, $messageId]);
    }

    public static function report(int $userId, int $messageId, string $reason = ''): void
    {
        $m = self::message($messageId);
        $ch = self::channel((int) $m['channel_id']);
        if (!self::canView($userId, $ch) || (int) $m['user_id'] === $userId) {
            throw new DomainError('cannot_report', 'You cannot report that message.');
        }
        Db::insertIgnore('lms_message_reports', ['message_id' => $messageId, 'reporter_id' => $userId, 'reason' => mb_substr(trim($reason), 0, 200), 'created_at' => Db::now()]);
    }

    /** @return array<int,array<string,mixed>> messages with unresolved reports */
    public static function openReports(): array
    {
        $rows = Db::all(
            "SELECT m.id, m.body, m.user_id, m.deleted_at, m.created_at, ch.id AS channel_id, ch.title AS channel_title, c.id AS cohort_id, c.name AS cohort_name,
                    COUNT(r.reporter_id) AS reports, MIN(r.reason) AS sample_reason
             FROM lms_message_reports r JOIN lms_messages m ON m.id = r.message_id JOIN lms_channels ch ON ch.id = m.channel_id JOIN lms_cohorts c ON c.id = ch.cohort_id
             WHERE r.resolved_by IS NULL GROUP BY m.id, m.body, m.user_id, m.deleted_at, m.created_at, ch.id, ch.title, c.id, c.name ORDER BY m.id"
        );
        foreach ($rows as &$r) {
            $r['author'] = self::displayName((int) $r['user_id']);
        }
        return $rows;
    }

    public static function resolveReports(int $staffId, int $messageId): void
    {
        self::requireStaff($staffId);
        Db::exec('UPDATE lms_message_reports SET resolved_by = ? WHERE message_id = ? AND resolved_by IS NULL', [$staffId, $messageId]);
        Audit::log($staffId, 'chat.report_resolved', 'message', $messageId);
    }

    /** Stops a learner posting in the group channels of a cohort. Direct messages to the team stay open. */
    public static function mute(int $staffId, int $learnerUserId, int $cohortId, int $hours): void
    {
        self::requireStaff($staffId);
        if (!in_array($hours, [24, 168], true)) {
            throw new DomainError('bad_mute', 'Choose 24 hours or 7 days.');
        }
        if (self::seatIn($learnerUserId, $cohortId) === null) {
            throw new DomainError('not_member', 'That person is not a learner in this cohort.');
        }
        $until = gmdate('Y-m-d H:i:s', time() + $hours * 3600);
        foreach (Db::all("SELECT id FROM lms_channels WHERE cohort_id = ? AND kind <> 'direct'", [$cohortId]) as $c) {
            Db::insertIgnore('lms_channel_members', ['channel_id' => (int) $c['id'], 'user_id' => $learnerUserId]);
            Db::exec('UPDATE lms_channel_members SET muted_until = ? WHERE channel_id = ? AND user_id = ?', [$until, (int) $c['id'], $learnerUserId]);
        }
        Audit::log($staffId, 'chat.mute', 'user', $learnerUserId, ['cohort' => $cohortId, 'hours' => $hours]);
    }

    public static function unmute(int $staffId, int $learnerUserId, int $cohortId): void
    {
        self::requireStaff($staffId);
        Db::exec('UPDATE lms_channel_members SET muted_until = NULL WHERE user_id = ? AND channel_id IN (SELECT id FROM lms_channels WHERE cohort_id = ?)', [$learnerUserId, $cohortId]);
        Audit::log($staffId, 'chat.unmute', 'user', $learnerUserId, ['cohort' => $cohortId]);
    }

    private static function requireStaff(int $userId): void
    {
        if (!self::isStaff($userId)) {
            throw new DomainError('staff_only', 'Only the Ethioware team can do that.');
        }
    }

    // ------------------------------------------------------------------ reading

    /**
     * Shapes message rows for pages and the poll API.
     * @param array<int,array<string,mixed>> $rows @return array<int,array<string,mixed>>
     */
    private static function shape(array $rows, int $viewerId): array
    {
        $viewerStaff = self::isStaff($viewerId);
        $names = [];
        $out = [];
        foreach ($rows as $r) {
            $uid = (int) $r['user_id'];
            $names[$uid] ??= ['name' => self::displayName($uid), 'staff' => self::isStaff($uid)];
            $deleted = $r['deleted_at'] !== null;
            $reply = null;
            if ($r['reply_to_id'] !== null) {
                $o = Db::one('SELECT user_id, body, deleted_at FROM lms_messages WHERE id = ?', [$r['reply_to_id']]);
                if ($o !== null) {
                    $ou = (int) $o['user_id'];
                    $names[$ou] ??= ['name' => self::displayName($ou), 'staff' => self::isStaff($ou)];
                    $reply = ['id' => (int) $r['reply_to_id'], 'name' => $names[$ou]['name'], 'excerpt' => $o['deleted_at'] !== null ? 'Message removed' : mb_strimwidth((string) $o['body'], 0, 80, '…')];
                }
            }
            $file = null;
            if (!$deleted && ($r['file_id'] ?? null) !== null) {
                $file = Db::one('SELECT id, filename, mime, bytes FROM lms_files WHERE id = ? AND removed_at IS NULL', [$r['file_id']]);
            }
            $out[] = [
                'file' => $file,
                'id' => (int) $r['id'], 'user_id' => $uid, 'name' => $names[$uid]['name'], 'is_staff' => $names[$uid]['staff'],
                'mine' => $uid === $viewerId, 'deleted' => $deleted,
                'html' => $deleted ? '' : self::render((string) $r['body']),
                'created_at' => (string) $r['created_at'], 'edited' => $r['edited_at'] !== null,
                'pinned' => (int) $r['is_pinned'] === 1, 'answered' => $r['answered_at'] !== null, 'reply' => $reply,
                'can_edit' => $uid === $viewerId && !$deleted && self::withinEditWindow($r),
                'can_delete' => !$deleted && ($viewerStaff || ($uid === $viewerId && self::withinEditWindow($r))),
            ];
        }
        return $out;
    }

    /** Latest messages in chronological order. */
    public static function recent(int $channelId, int $viewerId, int $limit = self::PAGE, ?int $before = null): array
    {
        $rows = Db::all(
            'SELECT * FROM lms_messages WHERE channel_id = ?' . ($before ? ' AND id < ' . (int) $before : '') . ' ORDER BY id DESC LIMIT ' . (int) $limit,
            [$channelId]
        );
        return self::shape(array_reverse($rows), $viewerId);
    }

    /**
     * What a poll returns: new messages, plus messages edited or removed since the client's last poll.
     * @return array{messages:array,changed:array,now:string}
     */
    public static function poll(int $channelId, int $viewerId, int $afterId, ?string $sinceUtc): array
    {
        $new = Db::all('SELECT * FROM lms_messages WHERE channel_id = ? AND id > ? ORDER BY id LIMIT 100', [$channelId, $afterId]);
        $changed = [];
        if ($sinceUtc !== null && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $sinceUtc)) {
            $changed = Db::all(
                'SELECT * FROM lms_messages WHERE channel_id = ? AND id <= ? AND ((edited_at IS NOT NULL AND edited_at >= ?) OR (deleted_at IS NOT NULL AND deleted_at >= ?)) ORDER BY id LIMIT 100',
                [$channelId, $afterId, $sinceUtc, $sinceUtc]
            );
        }
        return ['messages' => self::shape($new, $viewerId), 'changed' => self::shape($changed, $viewerId), 'now' => Db::now()];
    }

    public static function pinned(int $channelId, int $viewerId): array
    {
        return self::shape(Db::all('SELECT * FROM lms_messages WHERE channel_id = ? AND is_pinned = 1 AND deleted_at IS NULL ORDER BY id DESC LIMIT 5', [$channelId]), $viewerId);
    }

    /** Pinned announcements for a learner's dashboard. */
    public static function pinnedAnnouncements(int $cohortId, int $viewerId): array
    {
        $id = Db::val("SELECT id FROM lms_channels WHERE cohort_id = ? AND kind = 'announcements'", [$cohortId]);
        return $id === null ? [] : self::pinned((int) $id, $viewerId);
    }

    public static function markRead(int $userId, int $channelId, int $upTo): void
    {
        Db::insertIgnore('lms_channel_members', ['channel_id' => $channelId, 'user_id' => $userId]);
        Db::exec('UPDATE lms_channel_members SET last_read_message_id = ? WHERE channel_id = ? AND user_id = ? AND last_read_message_id < ?', [$upTo, $channelId, $userId, $upTo]);
    }

    // ------------------------------------------------------------------ rendering

    /** Plain text in, safe HTML out: escaped, links made clickable (http/https only), @mentions highlighted, line breaks kept. */
    public static function render(string $body): string
    {
        $html = htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = preg_replace_callback('#\bhttps?://[^\s<]+#i', static function (array $m): string {
            $url = $m[0];
            $trail = '';
            while ($url !== '' && str_contains('.,;:!?)', substr($url, -1))) {
                $trail = substr($url, -1) . $trail;
                $url = substr($url, 0, -1);
            }
            return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer nofollow">' . $url . '</a>' . $trail;
        }, $html) ?? $html;
        $html = preg_replace('/(?<![\p{L}\p{N}\/="])@([\p{L}][\p{L}\p{N}._-]{0,30})/u', '<span class="mention">@$1</span>', $html) ?? $html;
        return str_replace("\n", '<br>', $html);
    }
}
