<?php
require_once __DIR__ . '/profile.php';
/** Store a verified identity's profile; authentication stays at the HTTP boundary. */
function ew_write_profile(mysqli $db, array $identity, string $method, array $input): void {
    $request = ew_submission_begin($db, 'profile:' . hash('sha256', $identity['issuer'] . $identity['user_id'] . ':' . $method), $input, static function (mysqli $db) use ($identity, $method): void {
        $existing = ew_profile_row($db, $identity, true);
        if ($method !== 'DELETE' && $existing && $existing['deleted_at']) ew_fail(403, 'profile_deleted', 'This profile was removed. Please contact info@ethioware.org.');
    });
    // Upsert only a skeleton; locking this unique identity also serializes concurrent first saves/webhooks.
    ew_stmt($db, 'INSERT INTO user_profiles (clerk_issuer, clerk_user_id, email, full_name, identity_updated_at) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id', [$identity['issuer'], $identity['user_id'], $identity['email'], mb_substr($identity['name'],0,150), $identity['updated_at']]);
    $row = ew_profile_row($db, $identity, true);
    if ($row['deleted_at']) { $db->rollback(); unset($GLOBALS['ew_transaction']); ew_fail(403, 'profile_deleted', 'This profile was removed. Please contact info@ethioware.org for help.'); }
    if ($method === 'DELETE') {
        ew_stmt($db, "UPDATE user_profiles SET email = '', full_name = '', audience = '', education_stage = '', organization = '', telegram = '', campaign_json = NULL, landing_path = '/', deleted_at = NOW(), version = version + 1 WHERE id = ?", [$row['id']]);
        ew_stmt($db, 'DELETE FROM user_service_interests WHERE profile_id = ?', [$row['id']]);
        ew_stmt($db, 'DELETE FROM contact_consents WHERE profile_id = ?', [$row['id']]);
        // Redact undelivered snapshots before the worker can send deleted personal information.
        ew_stmt($db, "UPDATE crm_outbox SET payload = '{}', delivered_at = NOW(), last_error = 'superseded_by_deletion' WHERE aggregate_type = 'profile' AND aggregate_id = ? AND delivered_at IS NULL", [$row['id']]);
        $row = ew_profile_row($db, $identity, true); ew_profile_queue($db, $row, true);
        ew_submission_complete($db, $request, ['success'=>true, 'message'=>'Your service profile has been removed. Your sign-in account and existing applications are managed separately.']);
    }
    $name = ew_text($input, 'full_name');
    $audience = ew_text($input, 'audience', 32);
    $education = ew_text($input, 'education_stage', 40);
    $organization = ew_text($input, 'organization');
    $telegram = ew_text($input, 'telegram', 100);
    $preference = ew_text($input, 'contact_preference', 16);
    $errors=[];
    if (!$name) $errors['full_name']='Please enter your name.';
    if (!in_array($audience, ['learner','parent','mentor','sponsor','partner'], true)) $errors['audience']='Choose how you would like to join.';
    if ($audience === 'learner' && !in_array($education, ['grade_10','grade_11','grade_12','graduate','university','other'],true)) $errors['education_stage']='Choose your education stage.';
    if (!in_array($preference,['email','telegram'],true)) $errors['contact_preference']='Choose email or Telegram.';
    if ($preference === 'telegram' && !preg_match('/^@?[A-Za-z0-9_]{5,32}$/', $telegram)) $errors['telegram']='Enter your Telegram username.';
    $interests = $input['interests'] ?? [];
    $allowed = ['pretraining','research','mentorship','sponsorship','partnership','unsure'];
    if (!is_array($interests) || !$interests || count($interests)>6) $errors['interests']='Choose at least one service.';
    else foreach ($interests as $interest) if (!is_string($interest) || !in_array($interest,$allowed,true)) $errors['interests']='Choose a valid service.';
    if (!is_bool($input['consent_contact'] ?? null)) $errors['consent_contact']='Please review the follow-up preference.';
    ew_validate($errors);
    $path = ew_text($input,'landing_path',255);
    $path = preg_match('~^/[A-Za-z0-9/_-]*$~', $path) ? $path : '/';
    $campaign=[];
    foreach (['utm_source','utm_medium','utm_campaign'] as $key) {
        $value=$input['campaign'][$key] ?? '';
        if (is_string($value) && preg_match('/^[A-Za-z0-9_. -]{1,100}$/', $value)) $campaign[$key]=$value;
    }
    ew_stmt($db, 'UPDATE user_profiles SET email = ?, full_name = ?, audience = ?, education_stage = ?, organization = ?, telegram = ?, contact_preference = ?, completion_state = ?, landing_path = IF(landing_path = ?, ?, landing_path), campaign_json = COALESCE(campaign_json, ?), version = version + 1, identity_updated_at = GREATEST(identity_updated_at, ?) WHERE id = ?', [$identity['email'],$name,$audience,$audience==='learner'?$education:'',in_array($audience,['mentor','partner'],true)?$organization:'',$preference==='telegram'?$telegram:'',$preference,'complete','/',$path,json_encode($campaign),$identity['updated_at'],$row['id']]);
    ew_stmt($db,'DELETE FROM user_service_interests WHERE profile_id = ?',[$row['id']]);
    foreach (array_unique($interests) as $interest) ew_stmt($db,'INSERT INTO user_service_interests (profile_id, service_code) VALUES (?, ?)',[$row['id'],$interest]);
    $previous=ew_stmt($db,"SELECT granted, channel FROM contact_consents WHERE profile_id = ? AND purpose = 'service_followup' ORDER BY id DESC LIMIT 1",[$row['id']])->get_result()->fetch_assoc();
    $granted=$input['consent_contact'] ? 1 : 0;
    if (!$previous || (int)$previous['granted'] !== $granted || $previous['channel'] !== $preference) ew_stmt($db,"INSERT INTO contact_consents (profile_id, purpose, channel, granted, policy_version) VALUES (?, 'service_followup', ?, ?, '2026-10-24')",[$row['id'],$preference,$granted]);
    $row=ew_profile_row($db,$identity,true); ew_profile_queue($db,$row);
    ew_submission_complete($db,$request,['success'=>true,'message'=>'Your preferences are saved.','profile'=>ew_profile_output($db,$row)], ['success'=>true,'message'=>'Your preferences are saved.']);

}
