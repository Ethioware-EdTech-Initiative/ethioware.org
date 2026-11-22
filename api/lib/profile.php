<?php
require_once __DIR__ . '/submissions.php';
require_once __DIR__ . '/clerk.php';
function ew_enabled(string $key): bool { return filter_var(ew_setting($key, 'false'), FILTER_VALIDATE_BOOLEAN); }
function ew_public_auth(): array {
    if (!ew_enabled('PUBLIC_AUTH_ENABLED') || !ew_clerk_enabled()) ew_fail(503, 'auth_unavailable', 'Sign-in is temporarily unavailable. You can keep browsing.');
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer ([A-Za-z0-9_.-]+)$/', $header, $m) || strlen($m[1]) > 16000) ew_fail(401, 'sign_in', 'Please sign in to continue.');
    $claims = ew_clerk_verify_session_token($m[1], $error);
    if (!$claims) ew_fail(401, 'session_expired', 'Your session expired. Please sign in again.');
    // Identity and verified email come from Clerk's server API, not the submitted profile.
    $secret = ew_setting('PUBLIC_CLERK_SECRET_KEY');
    if ($secret === '') ew_fail(503, 'auth_unavailable', 'Sign-in is temporarily unavailable.');
    $res = ew_clerk_http_get('https://api.clerk.com/v1/users/' . rawurlencode($claims['sub']), ['Authorization: Bearer ' . $secret]);
    if (!$res || $res['status'] >= 500 || $res['status'] === 429) ew_fail(503, 'auth_unavailable', 'Sign-in is temporarily unavailable. Please try again.');
    if ($res['status'] !== 200) ew_fail(401, 'sign_in', 'Please sign in again.');
    $user = json_decode($res['body'], true);
    if (!is_array($user) || ($user['banned'] ?? false) || ($user['locked'] ?? false)) ew_fail(403, 'account_unavailable', 'This account is unavailable.');
    $email = ew_verified_email($user);
    if (!$email) ew_fail(403, 'verify_email', 'Please verify your email in your account settings first.');
    return ['issuer'=>ew_clerk_issuer(), 'user_id'=>$claims['sub'], 'email'=>$email,
        'name'=>trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')),
        'updated_at'=>(int)($user['updated_at'] ?? 0)];
}
function ew_verified_email(array $user): ?string {
    foreach (($user['email_addresses'] ?? []) as $address) {
        if (($address['id'] ?? '') === ($user['primary_email_address_id'] ?? null)
            && ($address['verification']['status'] ?? '') === 'verified'
            && filter_var($address['email_address'] ?? '', FILTER_VALIDATE_EMAIL)
            && strlen($address['email_address']) <= 190) return strtolower($address['email_address']);
    }
    return null;
}
function ew_profile_row(mysqli $db, array $identity, bool $lock = false): ?array {
    return ew_stmt($db, 'SELECT * FROM user_profiles WHERE clerk_issuer = ? AND clerk_user_id = ?' . ($lock ? ' FOR UPDATE' : ''), [$identity['issuer'], $identity['user_id']])->get_result()->fetch_assoc();
}
function ew_profile_output(mysqli $db, array $row): array {
    $interests = ew_stmt($db, 'SELECT service_code FROM user_service_interests WHERE profile_id = ? ORDER BY service_code', [$row['id']])->get_result()->fetch_all(MYSQLI_ASSOC);
    $consent = ew_stmt($db, "SELECT granted FROM contact_consents WHERE profile_id = ? AND purpose = 'service_followup' ORDER BY id DESC LIMIT 1", [$row['id']])->get_result()->fetch_assoc();
    return array_intersect_key($row, array_flip(['full_name','audience','education_stage','organization','telegram','contact_preference','completion_state','email'])) + ['interests'=>array_column($interests,'service_code'), 'consent_contact'=>(bool)($consent['granted'] ?? false)];
}
function ew_profile_queue(mysqli $db, array $row, bool $deleted = false): void {
    if (!$deleted && $row['completion_state'] !== 'complete') return;
    $payload = $deleted ? ['deleted'=>true] : ew_profile_output($db, $row);
    ew_enqueue($db, 'profile', (string)$row['id'], (int)$row['version'], $payload + ['external_id'=>'ethioware-profile-' . $row['id'], 'version'=>(int)$row['version']]);
}
