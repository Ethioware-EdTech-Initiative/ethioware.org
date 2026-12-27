<?php
declare(strict_types=1);

namespace Lms;

/** Notifications and personal settings, for learners and staff alike. */
final class AccountController
{
    private static function uid(): int
    {
        return (int) Auth::user()['id'];
    }

    public static function notifications(Request $r): Response
    {
        $rows = Db::all('SELECT * FROM lms_notifications WHERE user_id = ? ORDER BY id DESC LIMIT 60', [self::uid()]);
        Db::exec('UPDATE lms_notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL', [Db::now(), self::uid()]);
        return Response::html(View::page('learner/notifications', ['rows' => $rows], 'Notifications', 'notifications'));
    }

    public static function apiNotifications(Request $r): Response
    {
        return Response::json([
            'ok' => true,
            'unread' => (int) Db::val('SELECT COUNT(*) FROM lms_notifications WHERE user_id = ? AND read_at IS NULL', [self::uid()]),
            'latest' => Db::one('SELECT title, url FROM lms_notifications WHERE user_id = ? AND read_at IS NULL ORDER BY id DESC LIMIT 1', [self::uid()]),
        ]);
    }

    public static function pushSubscribe(Request $r): Response
    {
        Push::subscribe(self::uid(), $r->str('endpoint'), $r->str('p256dh'), $r->str('auth'));
        return Response::json(['ok' => true]);
    }

    public static function pushUnsubscribe(Request $r): Response
    {
        Push::unsubscribe(self::uid(), $r->str('endpoint'));
        return Response::json(['ok' => true]);
    }

    public static function settings(Request $r): Response
    {
        $u = Db::one('SELECT email, full_name, display_name, phone, low_data_mode, email_digest FROM lms_users WHERE id = ?', [self::uid()]);
        $seat = Auth::user()['kind'] === 'learner' ? Auth::seat(self::uid()) : null;
        return Response::html(View::page('learner/settings', [
            'u' => $u, 'seat' => $seat,
            'devices' => (int) Db::val('SELECT COUNT(*) FROM lms_push_subscriptions WHERE user_id = ?', [self::uid()]),
            'pushKey' => Push::publicKey(),
        ], 'Settings', 'settings'));
    }

    public static function save(Request $r): Response
    {
        $display = trim((string) preg_replace('/\s+/u', ' ', $r->str('display_name')));
        $phone = $r->str('phone');
        $digest = $r->str('email_digest', 'daily');
        if (mb_strlen($display) > 80 || preg_match('/[<>@\p{C}]/u', $display)) {
            throw new DomainError('bad_name', 'Use a name of up to 80 characters, without @ or angle brackets.');
        }
        if ($phone !== '' && !preg_match('/^[0-9+ ()-]{6,40}$/', $phone)) {
            throw new DomainError('bad_phone', 'That phone number does not look right.');
        }
        if (!in_array($digest, ['instant', 'daily', 'off'], true)) {
            $digest = 'daily';
        }
        Db::exec('UPDATE lms_users SET display_name = ?, phone = ?, low_data_mode = ?, email_digest = ? WHERE id = ?', [$display, $phone, $r->str('low_data_mode') === '1' ? 1 : 0, $digest, self::uid()]);
        $seat = Auth::seat(self::uid());
        $ka = $r->str('ka_display_name');
        if ($seat !== null && $ka !== '' && mb_strlen($ka) <= 150) {
            Db::exec('UPDATE lms_enrollments SET ka_display_name = ? WHERE id = ?', [$ka, $seat['id']]);
        }
        Flash::add('ok', 'Settings saved.');
        return Response::redirect('/settings');
    }
}
