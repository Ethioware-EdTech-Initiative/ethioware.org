<?php
const J_LOCAL_ISSUER = 'ethioware-journal-email';
const J_SESSION_COOKIE = '__Host-ethioware-journal';

function j_session_cookie(string $token, int $expires): void {
    setcookie(J_SESSION_COOKIE, $token, [
        'expires' => $expires, 'path' => '/', 'secure' => true,
        'httponly' => true, 'samesite' => 'Lax',
    ]);
}

function j_session_hash(): ?string {
    $token = $_COOKIE[J_SESSION_COOKIE] ?? '';
    return is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)
        ? hash('sha256', $token) : null;
}

function j_local_identity(mysqli $db): ?array {
    $hash = j_session_hash();
    if (!$hash) return null;
    $row = j_one($db, 'SELECT email FROM journal_sessions WHERE token_hash=? AND expires_at>NOW()', [$hash]);
    if (!$row) return null;
    if (j_email_removed($db, $row['email'])) return null;
    return ['issuer'=>J_LOCAL_ISSUER, 'user_id'=>hash('sha256', $row['email']), 'email'=>$row['email']];
}

/** True when this address removed its journal account. Never true for the administrator, who signs in with the same email code. */
function j_email_removed(mysqli $db, string $email): bool {
    return !j_is_admin_email($email)
        && j_one($db, 'SELECT id FROM journal_accounts WHERE issuer=? AND subject=? AND deleted_at IS NOT NULL', [J_LOCAL_ISSUER, hash('sha256', $email)]) !== null;
}

function j_author_auth(): array {
    if (!ew_enabled('JOURNAL_LOCAL_AUTH_ENABLED')) return ew_public_auth();
    $identity = j_local_identity(ew_db());
    if (!$identity) ew_fail(401, 'sign_in', 'Sign in with your journal email to continue.');
    return $identity;
}

// ---- Single-administrator reviewer access (email code + authenticator code) ----
const J_ADMIN_ISSUER = 'ethioware-journal-admin';
const J_ADMIN_TTL_HOURS = 4;

function j_admin_email(): string { return strtolower(trim(ew_setting('JOURNAL_ADMIN_EMAIL'))); }
function j_is_admin_email(string $email): bool { return j_admin_email() !== '' && hash_equals(j_admin_email(), strtolower($email)); }

/** Admin mode needs local sign-in, one valid admin email and a base32 TOTP secret (32 chars = 160 bits). */
function j_admin_enabled(): bool {
    return ew_enabled('JOURNAL_LOCAL_AUTH_ENABLED')
        && filter_var(j_admin_email(), FILTER_VALIDATE_EMAIL) !== false
        && preg_match('/^[A-Z2-7]{32}$/D', ew_setting('JOURNAL_ADMIN_TOTP_SECRET')) === 1;
}

function j_base32_decode(string $text): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = ''; $out = '';
    foreach (str_split($text) as $c) $bits .= str_pad(decbin(strpos($alphabet, $c)), 5, '0', STR_PAD_LEFT);
    foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
    return $out;
}

/** RFC 6238 (SHA-1, 6 digits, 30 s) code for a time step. */
function j_totp(string $secret, int $step): string {
    $hash = hash_hmac('sha1', pack('J', $step), j_base32_decode($secret), true);
    $offset = ord($hash[19]) & 15;
    $value = ((ord($hash[$offset]) & 127) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
    return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
}

/** Returns the accepted time step (±1 step of clock drift) or null. */
function j_totp_match(string $secret, string $code, ?int $now = null): ?int {
    $current = intdiv($now ?? time(), 30);
    foreach ([0, -1, 1] as $drift) if (hash_equals(j_totp($secret, $current + $drift), $code)) return $current + $drift;
    return null;
}

/** The signed-in email-code identity when it is the configured administrator; otherwise null. */
function j_admin_identity(mysqli $db): ?array {
    $identity = j_local_identity($db);
    return $identity && j_is_admin_email($identity['email']) ? $identity : null;
}

function j_admin_verified(mysqli $db): bool {
    $hash = j_session_hash();
    return $hash !== null && j_admin_enabled() && j_admin_identity($db) !== null
        && j_one($db, 'SELECT token_hash FROM journal_admin_sessions WHERE token_hash=? AND expires_at>NOW()', [$hash]) !== null;
}

/** Staff identity for every reviewer action: signed in, admin email, authenticator code completed. */
function j_admin_staff(mysqli $db): array {
    if (!j_session_hash() || !($identity = j_local_identity($db))) ew_fail(401, 'sign_in', 'Sign in with the journal administrator email.');
    if (!j_admin_identity($db)) ew_fail(403, 'staff_only', 'This account is not the journal administrator.');
    if (!j_admin_verified($db)) ew_fail(403, 'mfa_required', 'Enter your authenticator code to open the editorial workspace.');
    return ['issuer' => J_ADMIN_ISSUER, 'user_id' => $identity['user_id']];
}
