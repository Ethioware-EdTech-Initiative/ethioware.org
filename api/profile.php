<?php
require_once __DIR__ . '/lib/profile-write.php';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
ew_request(['GET','POST','DELETE'], $method !== 'GET');
if (!ew_enabled('PUBLIC_PROFILE_ENABLED')) ew_fail(503, 'profile_unavailable', 'Profiles are temporarily unavailable. You can keep browsing.');
$identity = ew_public_auth();
$db = ew_db(); ew_rate_limit($db, 'profile', 100);
if ($method === 'GET') {
    $row = ew_profile_row($db, $identity);
    ew_json(['success'=>true, 'profile'=>$row && !$row['deleted_at'] ? ew_profile_output($db, $row) : null]);
}
$input = ew_body();
ew_write_profile($db, $identity, $method, $input);
