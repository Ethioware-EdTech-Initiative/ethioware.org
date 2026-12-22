<?php
declare(strict_types=1);

namespace Lms;

/**
 * Server-side sessions after a verified Clerk sign-in. The cookie holds a random token; the database keeps only its
 * SHA-256, so a database leak cannot be replayed as sessions. Staff access comes only from lms_staff_roles rows
 * granted to an exact identity, never from an email address.
 */
final class Auth
{
    private const LIFETIME = 14 * 86400;
    private static ?Request $request = null;
    /** @var array<string,mixed>|null|false false = not looked up yet */
    private static array|null|false $user = false;

    public static function bind(Request $r): void
    {
        self::$request = $r;
        self::$user = false;
    }

    public static function cookieName(): string
    {
        return Config::isLocal() ? 'lms_session' : '__Host-lms_session';
    }

    /** Key for signing flash cookies. Set LMS_APP_SECRET in config.php; falls back to a value derived from DB credentials. */
    public static function secret(): string
    {
        $s = Config::string('LMS_APP_SECRET');
        return $s !== '' ? $s : hash('sha256', 'lms|' . Config::string('LMS_DB_NAME') . '|' . Config::string('LMS_DB_PASS'));
    }

    /** @return array{token:string,csrf:string} */
    public static function createSession(int $userId, string $ip = '', string $userAgent = ''): array
    {
        $token = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(32));
        Db::insert('lms_sessions', [
            'id' => hash('sha256', $token), 'user_id' => $userId, 'csrf' => $csrf,
            'ip_hash' => $ip === '' ? '' : hash('sha256', $ip . self::secret()),
            'user_agent' => substr($userAgent, 0, 255),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + self::LIFETIME), 'created_at' => Db::now(),
        ]);
        return ['token' => $token, 'csrf' => $csrf];
    }

    public static function cookieLine(string $token): string
    {
        $secure = Config::isLocal() ? '' : ' Secure;';
        return self::cookieName() . '=' . $token . '; Path=/; Max-Age=' . self::LIFETIME . '; HttpOnly;' . $secure . ' SameSite=Lax';
    }

    public static function clearCookieLine(): string
    {
        $secure = Config::isLocal() ? '' : ' Secure;';
        return self::cookieName() . '=; Path=/; Max-Age=0; HttpOnly;' . $secure . ' SameSite=Lax';
    }

    public static function destroy(Request $r): void
    {
        $token = $r->cookie(self::cookieName());
        if ($token !== '') {
            Db::exec('DELETE FROM lms_sessions WHERE id = ?', [hash('sha256', $token)]);
        }
        self::$user = null;
    }

    /** @return array<string,mixed>|null the signed-in user (with `roles` and `session_csrf`) */
    public static function user(): ?array
    {
        if (self::$user !== false) {
            return self::$user;
        }
        self::$user = null;
        $token = self::$request?->cookie(self::cookieName()) ?? '';
        if ($token === '' || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $row = Db::one(
            'SELECT u.*, s.csrf AS session_csrf, s.expires_at AS session_expires
             FROM lms_sessions s JOIN lms_users u ON u.id = s.user_id
             WHERE s.id = ? AND s.expires_at > ? AND u.deleted_at IS NULL',
            [hash('sha256', $token), Db::now()]
        );
        if ($row === null) {
            return null;
        }
        $row['roles'] = array_column(Db::all('SELECT role FROM lms_staff_roles WHERE user_id = ?', [$row['id']]), 'role');
        self::$user = $row;
        return $row;
    }

    public static function csrf(): string
    {
        return (string) (self::user()['session_csrf'] ?? '');
    }

    public static function checkCsrf(Request $r): bool
    {
        $expected = self::csrf();
        $given = $r->header('x-csrf-token') !== '' ? $r->header('x-csrf-token') : (string) ($r->input()['_csrf'] ?? '');
        return $expected !== '' && hash_equals($expected, $given);
    }

    /** @param string[] $roles any of these (staff roles are explicit; admin does not imply the others) */
    public static function hasAnyRole(array $roles): bool
    {
        $mine = self::user()['roles'] ?? [];
        return (bool) array_intersect($roles, $mine);
    }

    public static function isStaff(): bool
    {
        return (self::user()['roles'] ?? []) !== [];
    }

    /**
     * Signs a person in from a verified Clerk token. Returns the user row.
     * @param array<string,mixed> $claims verified token claims
     * @throws DomainError when the person cannot be admitted
     */
    public static function signIn(array $claims, string $kind, ?string $verifiedEmail): array
    {
        $issuer = rtrim((string) $claims['iss'], '/');
        $subject = (string) $claims['sub'];
        $email = $verifiedEmail !== null ? strtolower(trim($verifiedEmail)) : '';
        if ($email === '') {
            throw new DomainError('no_verified_email', 'We could not confirm a verified email address on your account. Verify your email in your Ethioware account, then try again.');
        }
        $row = Db::one('SELECT * FROM lms_users WHERE issuer = ? AND subject = ?', [$issuer, $subject]);
        if ($row === null) {
            $id = Db::insert('lms_users', [
                'issuer' => $issuer, 'subject' => $subject, 'kind' => $kind, 'email' => $email,
                'full_name' => '', 'created_at' => Db::now(), 'last_seen_at' => Db::now(),
            ]);
        } else {
            $id = (int) $row['id'];
            if ($row['kind'] !== $kind || $row['deleted_at'] !== null) {
                throw new DomainError('wrong_instance', 'This account cannot sign in here.');
            }
            Db::exec('UPDATE lms_users SET email = ?, last_seen_at = ? WHERE id = ?', [$email, Db::now(), $id]);
        }
        if ($kind === 'staff') {
            $roles = (int) Db::val('SELECT COUNT(*) FROM lms_staff_roles WHERE user_id = ?', [$id]);
            if ($roles === 0) {
                Audit::log($id, 'staff.denied', 'user', $id, ['reason' => 'no role']);
                throw new DomainError('no_role', 'This account has not been given a staff role yet. Ask an administrator.');
            }
        } else {
            Cohorts::claimInvitations($id, $email);
        }
        return (array) Db::one('SELECT * FROM lms_users WHERE id = ?', [$id]);
    }

    /** The learner's current seat: the active enrolment in the most recent running cohort, else the latest seat. @return array<string,mixed>|null */
    public static function seat(int $userId): ?array
    {
        return Db::one(
            "SELECT e.*, c.name AS cohort_name, c.starts_on, c.status AS cohort_status, c.graduation_at, c.version_id,
                    c.self_extension_enabled, c.self_extension_days, c.self_extension_first_week, c.self_extension_last_week, c.rec_letter_guidance_json,
                    t.slug AS track_slug, t.title AS track_title
             FROM lms_enrollments e
             JOIN lms_cohorts c ON c.id = e.cohort_id
             JOIN lms_tracks t ON t.id = e.track_id
             WHERE e.user_id = ? AND e.status IN ('active','completed','not_completed','invited')
             ORDER BY CASE WHEN c.status IN ('running','graduation') THEN 0 ELSE 1 END, c.starts_on DESC, e.id DESC
             LIMIT 1",
            [$userId]
        );
    }
}
