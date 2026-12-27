<?php
declare(strict_types=1);

namespace Lms;

final class PublicController
{
    public static function home(Request $r): Response
    {
        $tracks = Db::all('SELECT slug, title, focus FROM lms_tracks WHERE is_published = 1 ORDER BY sort_order');
        return Response::html(View::page('public/home', ['tracks' => $tracks], 'Ethioware Learning'));
    }

    public static function course(Request $r, array $p): Response
    {
        $track = Db::one('SELECT * FROM lms_tracks WHERE slug = ? AND is_published = 1', [$p[0]]);
        if ($track === null) {
            return Response::notFound();
        }
        $version = Db::one('SELECT id FROM lms_curriculum_versions WHERE approved_at IS NOT NULL ORDER BY id DESC LIMIT 1');
        $weeks = [];
        if ($version !== null) {
            foreach (Db::all('SELECT week_no, theme, is_catch_up, is_capstone FROM lms_week_themes WHERE version_id = ? AND track_id = ? ORDER BY week_no', [$version['id'], $track['id']]) as $w) {
                $items = Db::all('SELECT title, subject, tier, est_minutes FROM lms_curriculum_items WHERE version_id = ? AND track_id = ? AND week_no = ? ORDER BY tier, sort_order', [$version['id'], $track['id'], $w['week_no']]);
                $weeks[] = $w + ['items' => $items, 'core_hours' => Calendar::coreHours($items)];
            }
        }
        return Response::html(View::page('public/course', [
            'track' => $track, 'weeks' => $weeks,
            'faq' => Faq::block('course.how_it_works', [], 'How this course works'),
        ], $track['title']));
    }

    public static function help(Request $r): Response
    {
        $q = $r->str('q');
        $rows = Db::all('SELECT slug, bucket, question, answer_md FROM lms_faq_entries WHERE is_published = 1 ORDER BY bucket, id');
        if ($q !== '') {
            $needle = mb_strtolower($q);
            $rows = array_values(array_filter($rows, static fn($e) => str_contains(mb_strtolower($e['question'] . ' ' . $e['answer_md']), $needle)));
        }
        $seat = Auth::user() ? Auth::seat((int) Auth::user()['id']) : null;
        $groups = [];
        foreach ($rows as $e) {
            $groups[$e['bucket']][] = ['slug' => $e['slug'], 'question' => $e['question'], 'answer_html' => Md::render(Faq::fill((string) $e['answer_md'], ['seat' => $seat]))];
        }
        return Response::html(View::page('public/help', ['groups' => $groups, 'q' => $q], 'Help centre', 'help'));
    }

    public static function helpEntry(Request $r, array $p): Response
    {
        $seat = Auth::user() ? Auth::seat((int) Auth::user()['id']) : null;
        $e = Faq::find($p[0], ['seat' => $seat]);
        return $e === null ? Response::notFound() : Response::html(View::page('public/help_entry', ['e' => $e], $e['question'], 'help'));
    }

    /** Public certificate check. Only ISSUED certificates are visible; nothing else about anyone is revealed. */
    public static function verify(Request $r, array $p): Response
    {
        $code = strtoupper(trim($p[0]));
        if (str_ends_with($code, '.PNG')) {
            return RateLimit::hit('verify', $r->ip, 60, 600) ? CertificateController::qrPng(substr($code, 0, -4)) : Response::notFound();
        }
        $resp = null;
        if (preg_match('/^(MB|EB|SEB|LB)\d{7,}$/', $code) && RateLimit::hit('verify', $r->ip, 60, 600)) {
            $c = Db::one(
                "SELECT c.code, c.name_on_certificate, c.training_start, c.training_end, c.issued_on, c.status, c.revoked_at, c.pdf_sha256, t.title AS track_title
                 FROM lms_certificates c JOIN lms_tracks t ON t.id = c.track_id WHERE c.code = ? AND c.status IN ('issued','revoked')",
                [$code]
            );
            if ($c !== null) {
                Db::exec('UPDATE lms_certificates SET verify_count = verify_count + 1, last_verified_at = ? WHERE code = ?', [Db::now(), $code]);
                $resp = Response::html(View::page('public/verify', ['c' => $c, 'code' => $code], 'Certificate ' . $code, 'verify'));
            }
        }
        $resp ??= Response::html(View::page('public/verify', ['c' => null, 'code' => $code], 'Certificate check', 'verify'), 404);
        $resp->headers['X-Robots-Tag'] = 'noindex';
        return $resp;
    }

    public static function signin(Request $r, array $p = [], string $kind = 'learner'): Response
    {
        if (Auth::user()) {
            return Response::redirect(Auth::isStaff() && $kind === 'staff' ? '/lead' : '/dashboard');
        }
        $inst = Clerk::instance($kind);
        $resp = Response::html(View::page('public/signin', ['kind' => $kind, 'clerk' => $inst, 'out' => $r->str('out') === '1'], $kind === 'staff' ? 'Staff sign in' : 'Sign in', 'signin'));
        if ($inst !== null) { // Clerk's components need their own origins and inline styles: relaxed CSP on this page only
            // Sources follow clerk.com/docs/guides/secure/best-practices/csp-headers (bot and abuse protection included).
            $h = 'https://' . $inst['host'];
            $bot = 'https://challenges.cloudflare.com';
            $resp->headers['Content-Security-Policy'] = "default-src 'self'; script-src 'self' $h $bot https://*.protect.clerk.com; connect-src 'self' $h https://*.protect.clerk.com:* https://clerk-telemetry.com; img-src 'self' data: https://img.clerk.com; style-src 'self' 'unsafe-inline'; frame-src $h $bot https://*.protect.clerk.com; worker-src 'self' blob:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";
        }
        return $resp;
    }

    public static function signinStaff(Request $r): Response
    {
        return self::signin($r, [], 'staff');
    }

    /** POST /auth/session: exchange a Clerk session token for our own session cookie. */
    public static function session(Request $r): Response
    {
        $origin = $r->header('origin');
        if ($origin !== '' && strtolower(rtrim($origin, '/')) !== strtolower(Config::baseUrl())) {
            return Response::json(['ok' => false, 'message' => 'Unexpected origin.'], 403);
        }
        if (!RateLimit::hit('auth', $r->ip, 20, 600)) {
            return Response::json(['ok' => false, 'message' => 'Too many attempts. Wait a few minutes and try again.'], 429);
        }
        $kind = $r->str('kind') === 'staff' ? 'staff' : 'learner';
        $inst = Clerk::instance($kind);
        $token = $r->str('token');
        if ($inst === null || $token === '') {
            return Response::json(['ok' => false, 'message' => 'Sign-in is not available right now.'], 503);
        }
        $jwks = Clerk::jwks($inst['jwks_url']);
        $claims = Clerk::verify($token, $jwks, $inst['issuer'], $inst['parties'], null, $err);
        if ($claims === null && $err === 'no signing key for kid') { // keys may have rotated: refetch once
            $claims = Clerk::verify($token, Clerk::jwks($inst['jwks_url'], true), $inst['issuer'], $inst['parties'], null, $err);
        }
        if ($claims === null) {
            error_log('lms/auth: token rejected: ' . $err);
            return Response::json(['ok' => false, 'message' => 'We could not verify your sign-in. Please try again.'], 401);
        }
        $email = isset($claims['email']) && Config::bool('LMS_TRUST_TOKEN_EMAIL') ? (string) $claims['email'] : Clerk::verifiedEmail((string) $claims['sub'], $inst['secret']);
        try {
            $user = Auth::signIn($claims, $kind, $email);
        } catch (DomainError $e) {
            return Response::json(['ok' => false, 'message' => $e->getMessage()], 403);
        }
        $s = Auth::createSession((int) $user['id'], $r->ip, $r->header('user-agent'));
        $dest = $kind === 'staff' ? '/lead' : '/dashboard';
        return Response::json(['ok' => true, 'redirect' => $dest])->withCookie(Auth::cookieLine($s['token']));
    }

    public static function health(Request $r): Response
    {
        try {
            Db::val('SELECT 1');
            return Response::json(['ok' => true]);
        } catch (\Throwable $e) {
            return Response::json(['ok' => false], 503);
        }
    }

    public static function logout(Request $r): Response
    {
        // Sign out of the Clerk instance this account came from, or the next visit would sign straight back in.
        $page = (Auth::user()['kind'] ?? '') === 'staff' ? '/staff/signin' : '/signin';
        Auth::destroy($r);
        return Response::redirect("$page?out=1")->withCookie(Auth::clearCookieLine());
    }
}
