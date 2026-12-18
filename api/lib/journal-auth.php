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
    $subject = hash('sha256', $row['email']);
    if (j_one($db, 'SELECT id FROM journal_accounts WHERE issuer=? AND subject=? AND deleted_at IS NOT NULL', [J_LOCAL_ISSUER, $subject])) return null;
    return ['issuer'=>J_LOCAL_ISSUER, 'user_id'=>$subject, 'email'=>$row['email']];
}

function j_author_auth(): array {
    if (!ew_enabled('JOURNAL_LOCAL_AUTH_ENABLED')) return ew_public_auth();
    $identity = j_local_identity(ew_db());
    if (!$identity) ew_fail(401, 'sign_in', 'Sign in with your journal email to continue.');
    return $identity;
}
