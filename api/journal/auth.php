<?php
require_once __DIR__.'/../lib/journal.php';
ew_request(['GET', 'POST'], ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST');
if (!ew_enabled('JOURNAL_LOCAL_AUTH_ENABLED')) ew_fail(503, 'auth_unavailable', 'Journal sign-in is temporarily unavailable.');
$db = ew_db();
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $admin = j_admin_enabled() ? j_admin_identity($db) !== null : false;
    ew_json(['success'=>true, 'signed_in'=>j_session_hash() !== null && j_local_identity($db) !== null,
        'admin'=>$admin, 'admin_verified'=>$admin && j_admin_verified($db)]);
}

$input = ew_body();
$action = ew_text($input, 'action', 20);
if ($action === 'signout') {
    if ($hash = j_session_hash()) {
        ew_stmt($db, 'DELETE FROM journal_sessions WHERE token_hash=?', [$hash]);
        ew_stmt($db, 'DELETE FROM journal_admin_sessions WHERE token_hash=?', [$hash]);
    }
    j_session_cookie('', time() - 3600);
    ew_json(['success'=>true]);
}

if ($action === 'admin') {
    // Second step for the single administrator: authenticator code on top of the email-code session.
    if (!j_admin_enabled()) ew_fail(503, 'admin_unavailable', 'Administrator access is not configured.');
    $hash = j_session_hash();
    if (!$hash || !($identity = j_local_identity($db))) ew_fail(401, 'sign_in', 'Sign in with the journal administrator email first.');
    if (!j_admin_identity($db)) ew_fail(403, 'staff_only', 'This account is not the journal administrator.');
    ew_rate_limit($db, 'journal-admin-totp', 5);
    ew_rate_limit($db, 'journal-admin-totp-account', 8, j_admin_email());
    $code = preg_replace('/\s+/', '', ew_text($input, 'code', 12));
    if (!preg_match('/^[0-9]{6}$/D', $code)) ew_fail(422, 'code', 'Enter the 6-digit code from your authenticator app.');
    $step = j_totp_match(ew_setting('JOURNAL_ADMIN_TOTP_SECRET'), $code);
    $accepted = $step !== null && j_tx($db, function () use ($db, $step, $hash, $identity): bool {
        $used = ew_stmt($db, 'UPDATE journal_admin_totp SET last_step=? WHERE id=1 AND last_step<?', [$step, $step]);
        if ($used->affected_rows !== 1) return false;
        ew_stmt($db, 'DELETE FROM journal_admin_sessions WHERE expires_at<=NOW()');
        ew_stmt($db, 'INSERT INTO journal_admin_sessions (token_hash,expires_at) VALUES (?, DATE_ADD(NOW(), INTERVAL ? HOUR)) ON DUPLICATE KEY UPDATE expires_at=VALUES(expires_at)', [$hash, J_ADMIN_TTL_HOURS]);
        j_audit($db, ['issuer'=>J_ADMIN_ISSUER, 'user_id'=>$identity['user_id']], 'admin_signin', 'reviewer');
        return true;
    });
    if (!$accepted) ew_fail(401, 'code', 'That code was not accepted. Wait for the next code and try again.');
    ew_json(['success'=>true]);
}

if ($action === 'request') {
    ew_rate_limit($db, 'journal-code-request', 10);
    $email = strtolower(ew_text($input, 'email', 190));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strpbrk($email, "\r\n,;<>\"") !== false) ew_fail(422, 'email', 'Enter a valid email address.');
    ew_rate_limit($db, 'journal-code-email', 3, $email);
    $code = bin2hex(random_bytes(12));
    $hash = hash('sha256', $code);
    ew_stmt($db, 'INSERT INTO journal_signin_codes VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 15 MINUTE))', [$hash, $email]);
    if (!mail($email, 'Your Ethioware Journal sign-in code',
        "Enter this code on the journal sign-in page:\n\n$code\n\nIt expires in 15 minutes. If you did not request this code, you can ignore this email.",
        ['From'=>'Ethioware Journal <info@ethioware.org>'])) {
        ew_stmt($db, 'DELETE FROM journal_signin_codes WHERE code_hash=?', [$hash]);
        ew_fail(503, 'mail_unavailable', 'We could not send a sign-in code. Please try again later.');
    }
    ew_json(['success'=>true]);
}

if ($action !== 'verify') ew_fail(422, 'action', 'Choose a sign-in action.');
ew_rate_limit($db, 'journal-code-verify', 20);
$code = strtolower(ew_text($input, 'code', 24));
if (!preg_match('/^[a-f0-9]{24}$/D', $code)) ew_fail(422, 'code', 'Enter the code from your email.');
$hash = hash('sha256', $code);
$token = j_tx($db, function () use ($db, $hash): ?string {
    $row = j_one($db, 'SELECT email FROM journal_signin_codes WHERE code_hash=? AND expires_at>NOW() FOR UPDATE', [$hash]);
    if (!$row) return null;
    ew_stmt($db, 'DELETE FROM journal_signin_codes WHERE code_hash=?', [$hash]);
    $identity = j_one($db, 'SELECT deleted_at FROM journal_accounts WHERE issuer=? AND subject=?',
        [J_LOCAL_ISSUER, hash('sha256', $row['email'])]);
    if ($identity && $identity['deleted_at']) return null;
    if ($old = j_session_hash()) {
        ew_stmt($db, 'DELETE FROM journal_sessions WHERE token_hash=?', [$old]);
        ew_stmt($db, 'DELETE FROM journal_admin_sessions WHERE token_hash=?', [$old]);
    }
    $token = bin2hex(random_bytes(32));
    ew_stmt($db, 'INSERT INTO journal_sessions VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))',
        [hash('sha256', $token), $row['email']]);
    return $token;
});
if (!$token) ew_fail(401, 'code', 'This code is unavailable. Request a new code or contact the journal team.');
j_session_cookie($token, time() + 86400);
ew_json(['success'=>true]);
