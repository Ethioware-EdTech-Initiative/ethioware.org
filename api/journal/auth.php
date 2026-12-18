<?php
require_once __DIR__.'/../lib/journal.php';
ew_request(['GET', 'POST'], ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST');
if (!ew_enabled('JOURNAL_LOCAL_AUTH_ENABLED')) ew_fail(503, 'auth_unavailable', 'Journal sign-in is temporarily unavailable.');
$db = ew_db();
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    ew_json(['success'=>true, 'signed_in'=>j_session_hash() !== null && j_local_identity($db) !== null]);
}

$input = ew_body();
$action = ew_text($input, 'action', 20);
if ($action === 'signout') {
    if ($hash = j_session_hash()) ew_stmt($db, 'DELETE FROM journal_sessions WHERE token_hash=?', [$hash]);
    j_session_cookie('', time() - 3600);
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
    if ($old = j_session_hash()) ew_stmt($db, 'DELETE FROM journal_sessions WHERE token_hash=?', [$old]);
    $token = bin2hex(random_bytes(32));
    ew_stmt($db, 'INSERT INTO journal_sessions VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))',
        [hash('sha256', $token), $row['email']]);
    return $token;
});
if (!$token) ew_fail(401, 'code', 'This code is unavailable. Request a new code or contact the journal team.');
j_session_cookie($token, time() + 86400);
ew_json(['success'=>true]);
