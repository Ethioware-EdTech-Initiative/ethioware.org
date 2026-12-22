<?php
declare(strict_types=1);

namespace Lms;

/** Chat pages (work without JavaScript) and the small JSON API the polling script uses. */
final class ChatController
{
    private static function uid(): int
    {
        return (int) Auth::user()['id'];
    }

    private static function back(Request $r, string $fallback): Response
    {
        return Response::redirect(App::safeReturn($r, $fallback));
    }

    /** Adds the fields the templates need. */
    private static function decorate(array $ch): array
    {
        $ch['readonly'] = $ch['archived_at'] !== null || $ch['cohort_status'] === 'closed';
        $ch['readonly_reason'] = $ch['readonly'] ? 'This cohort has ended, so its chat is read-only.' : '';
        if (!$ch['readonly'] && (int) $ch['learners_can_post'] === 0 && !Chat::isStaff(self::uid())) {
            $ch['readonly'] = true;
            $ch['readonly_reason'] = 'Only the Ethioware team posts here. Ask questions in #help or #general.';
        }
        if (!$ch['readonly'] && $ch['kind'] !== 'direct' && !Chat::isStaff(self::uid()) && Chat::mutedUntil(self::uid(), (int) $ch['cohort_id']) !== null) {
            $ch['readonly'] = true;
            $ch['readonly_reason'] = 'You cannot post in the group channels for a short while. You can still message the team privately.';
        }
        return $ch;
    }

    private static function visible(int $id): ?array
    {
        $ch = Chat::channel($id);
        return ($ch !== null && Chat::canView(self::uid(), $ch)) ? $ch : null;
    }

    public static function index(Request $r): Response
    {
        $uid = self::uid();
        if (Chat::isStaff($uid)) {
            return Response::html(View::page('chat/index', [
                'channels' => Chat::channelsFor($uid),
                'inbox' => count(array_filter(Chat::inbox($uid), static fn($d) => $d['unread'] > 0 || $d['waiting'])),
                'reports' => count(Chat::openReports()),
            ], 'Chat', 'chat'));
        }
        $first = Chat::channelsFor($uid)[0] ?? null;
        $general = null;
        foreach (Chat::channelsFor($uid) as $c) {
            if ($c['kind'] === 'general') {
                $general = $c;
                break;
            }
        }
        $pick = $general ?? $first;
        return $pick === null
            ? Response::html(View::page('learner/noseat', ['email' => (string) (Auth::user()['email'] ?? '')], 'No seat found', 'chat'))
            : Response::redirect('/chat/' . (int) $pick['id']);
    }

    public static function show(Request $r, array $p): Response
    {
        $uid = self::uid();
        $ch = self::visible((int) $p[0]);
        if ($ch === null) {
            return Response::notFound();
        }
        $ch = self::decorate($ch);
        $before = $r->int('before') ?: null;
        $messages = Chat::recent((int) $ch['id'], $uid, Chat::PAGE, $before);
        $lastId = (int) Db::val('SELECT MAX(id) FROM lms_messages WHERE channel_id = ?', [$ch['id']]);
        $older = ($messages && (int) Db::val('SELECT COUNT(*) FROM lms_messages WHERE channel_id = ? AND id < ?', [$ch['id'], $messages[0]['id']]) > 0) ? $messages[0]['id'] : null;
        $replyTo = null;
        $editing = null;
        if ($r->int('reply') > 0) {
            foreach ($messages as $m) {
                if ($m['id'] === $r->int('reply') && !$m['deleted']) {
                    $replyTo = $m;
                }
            }
        }
        if ($r->int('edit') > 0) {
            $row = Db::one('SELECT id, body, user_id, created_at, deleted_at FROM lms_messages WHERE id = ? AND channel_id = ?', [$r->int('edit'), $ch['id']]);
            if ($row !== null && (int) $row['user_id'] === $uid && $row['deleted_at'] === null) {
                $editing = $row;
            }
        }
        if ($before === null) {
            Chat::markRead($uid, (int) $ch['id'], $lastId);
        }
        $channels = Chat::channelsFor($uid);
        return Response::html(View::page('chat/channel', [
            'channel' => $ch, 'channels' => $channels, 'messages' => $messages, 'pinned' => Chat::pinned((int) $ch['id'], $uid),
            'lastId' => $lastId, 'now' => Db::now(), 'staff' => Chat::isStaff($uid), 'replyTo' => $replyTo, 'editing' => $editing,
            'olderBefore' => $older,
            'inbox' => Chat::isStaff($uid) ? count(array_filter(Chat::inbox($uid), static fn($d) => $d['unread'] > 0)) : 0,
        ], '#' . $ch['title'], 'chat'));
    }

    public static function send(Request $r, array $p): Response
    {
        $fileId = null;
        $data = $r->upload('attachment', Uploads::CHAT_MAX);
        if ($data !== null) {
            $ch = Chat::channel((int) $p[0]) ?? throw new DomainError('no_channel', 'That channel does not exist.');
            Chat::assertCanPost(self::uid(), $ch);
            if (!RateLimit::hit('chatfile', (string) self::uid(), 10, 3600)) {
                throw new DomainError('slow_down', 'You have shared many files in the last hour. Try again later.');
            }
            $fileId = Uploads::store(self::uid(), 'chat', (string) ($r->files['attachment']['name'] ?? 'file'), $data, Uploads::CHAT_TYPES);
        }
        $id = Chat::post(self::uid(), (int) $p[0], (string) ($r->input()['body'] ?? ''), $r->int('reply_to') ?: null, true, $fileId);
        return Response::redirect('/chat/' . (int) $p[0] . '#m' . $id);
    }

    /** Attachment download: only for people who can see the channel, and not once the message is removed. */
    public static function file(Request $r, array $p): Response
    {
        $m = Db::one('SELECT channel_id FROM lms_messages WHERE file_id = ? AND deleted_at IS NULL', [$p[0]]);
        if ($m === null || self::visible((int) $m['channel_id']) === null) {
            return Response::notFound();
        }
        return Uploads::response($p[0]);
    }

    public static function direct(Request $r): Response
    {
        $seat = Auth::seat(self::uid());
        if ($seat === null) {
            return Response::notFound();
        }
        return Response::redirect('/chat/' . Chat::directFor(self::uid(), (int) $seat['cohort_id']));
    }

    public static function inbox(Request $r): Response
    {
        return Response::html(View::page('chat/inbox', ['rows' => Chat::inbox(self::uid())], 'Direct messages', 'chat'));
    }

    // ---- message actions (forms)

    public static function edit(Request $r, array $p): Response
    {
        Chat::edit(self::uid(), (int) $p[0], (string) ($r->input()['body'] ?? ''));
        return self::back($r, '/chat');
    }

    public static function delete(Request $r, array $p): Response
    {
        Chat::remove(self::uid(), (int) $p[0], $r->str('reason'));
        Flash::add('ok', 'Message removed.');
        return self::back($r, '/chat');
    }

    public static function report(Request $r, array $p): Response
    {
        Chat::report(self::uid(), (int) $p[0], $r->str('reason'));
        Flash::add('ok', 'Thank you. The Ethioware team will look at that message.');
        return self::back($r, '/chat');
    }

    public static function pin(Request $r, array $p): Response
    {
        Chat::pin(self::uid(), (int) $p[0], true);
        return self::back($r, '/chat');
    }

    public static function unpin(Request $r, array $p): Response
    {
        Chat::pin(self::uid(), (int) $p[0], false);
        return self::back($r, '/chat');
    }

    public static function answered(Request $r, array $p): Response
    {
        $already = Db::val('SELECT answered_at FROM lms_messages WHERE id = ?', [(int) $p[0]]) !== null;
        Chat::markAnswered(self::uid(), (int) $p[0], !$already);
        return self::back($r, '/chat');
    }

    // ---- staff moderation

    public static function reports(Request $r): Response
    {
        return Response::html(View::page('chat/reports', ['rows' => Chat::openReports()], 'Reported messages', 'chat'));
    }

    public static function resolve(Request $r, array $p): Response
    {
        Chat::resolveReports(self::uid(), (int) $p[0]);
        Flash::add('ok', 'Report dismissed.');
        return Response::redirect('/lead/chat/reports');
    }

    public static function mute(Request $r): Response
    {
        Chat::mute(self::uid(), $r->int('user_id'), $r->int('cohort_id'), $r->int('hours'));
        Flash::add('ok', 'Muted in the group channels. They can still message the team.');
        return Response::redirect('/lead/chat/reports');
    }

    // ---- JSON API used by chat.js

    private static function fragments(array $shaped, array $ch): array
    {
        $out = [];
        foreach ($shaped as $m) {
            $out[] = ['id' => $m['id'], 'html' => View::render('partials/chat_message', ['m' => $m, 'channel' => $ch, 'staff' => Chat::isStaff(self::uid()), 'ret' => '/chat/' . (int) $ch['id']])];
        }
        return $out;
    }

    public static function apiPoll(Request $r): Response
    {
        $uid = self::uid();
        $ch = self::visible($r->int('channel'));
        if ($ch === null) {
            return Response::json(['ok' => false, 'message' => 'That channel is not available.'], 404);
        }
        $ch = self::decorate($ch);
        $res = Chat::poll((int) $ch['id'], $uid, $r->int('after'), $r->str('since') ?: null);
        if ($res['messages']) {
            Chat::markRead($uid, (int) $ch['id'], (int) end($res['messages'])['id']);
        }
        return Response::json([
            'ok' => true, 'now' => $res['now'], 'messages' => self::fragments($res['messages'], $ch), 'changed' => self::fragments($res['changed'], $ch),
            'unread' => Chat::unreadTotal($uid),
        ]);
    }

    public static function apiSend(Request $r): Response
    {
        $uid = self::uid();
        $channel = $r->int('channel');
        $id = Chat::post($uid, $channel, (string) ($r->input()['body'] ?? ''), $r->int('reply_to') ?: null);
        return Response::json(['ok' => true, 'id' => $id]);
    }

    public static function apiRead(Request $r): Response
    {
        $ch = self::visible($r->int('channel'));
        if ($ch === null) {
            return Response::json(['ok' => false], 404);
        }
        Chat::markRead(self::uid(), (int) $ch['id'], $r->int('upto'));
        return Response::json(['ok' => true, 'unread' => Chat::unreadTotal(self::uid())]);
    }

    public static function apiUnread(Request $r): Response
    {
        return Response::json(['ok' => true, 'unread' => Chat::unreadTotal(self::uid())]);
    }
}
