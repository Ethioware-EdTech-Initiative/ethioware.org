<?php
require_once __DIR__ . '/lib/profile.php';
ew_request();
if (!ew_enabled('PUBLIC_AUTH_ENABLED')) ew_fail(503,'disabled','This endpoint is temporarily unavailable.');
$raw = file_get_contents('php://input',false,null,0,65537);
if (strlen($raw)>65536) ew_fail(413,'too_large','Request too large.');
$id=$_SERVER['HTTP_SVIX_ID']??''; $timestamp=$_SERVER['HTTP_SVIX_TIMESTAMP']??'';
$secret=ew_setting('PUBLIC_CLERK_WEBHOOK_SECRET');
$key=str_starts_with($secret,'whsec_') ? base64_decode(substr($secret,6),true) : false;
if (!$key) ew_fail(503,'webhook_unavailable','Webhook is not configured.');
if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/',$id) || !ctype_digit($timestamp) || abs(time()-(int)$timestamp)>300) ew_fail(401,'signature','Invalid webhook.');
$expected=base64_encode(hash_hmac('sha256',$id . '.' . $timestamp . '.' . $raw,$key,true));
$valid=false;
foreach (explode(' ',$_SERVER['HTTP_SVIX_SIGNATURE']??'') as $signature) if (str_starts_with($signature,'v1,') && hash_equals($expected,substr($signature,3))) $valid=true;
if (!$valid) ew_fail(401,'signature','Invalid webhook.');
$event=json_decode($raw,true);
$type=$event['type']??''; $user=$event['data']??null;
if (!in_array($type,['user.created','user.updated','user.deleted'],true)) ew_json(['success'=>true]);
if (!is_array($user) || !is_string($user['id']??null) || strlen($user['id'])>100) ew_fail(400,'invalid_event','Invalid event.');
$db=ew_db(); $db->begin_transaction(); $GLOBALS['ew_transaction']=$db;
$stmt=ew_stmt($db,'INSERT IGNORE INTO webhook_events (event_id, event_type) VALUES (?, ?)',[$id,$type]);
if (!$stmt->affected_rows) { $db->rollback(); unset($GLOBALS['ew_transaction']); ew_json(['success'=>true]); }
$identity=['issuer'=>ew_clerk_issuer(),'user_id'=>$user['id']];
$updated=(int)($user['updated_at']??($event['timestamp']??((int)$timestamp*1000)));
// A deletion tombstone prevents a delayed user.created event or profile save from recreating it.
ew_stmt($db,"INSERT INTO user_profiles (clerk_issuer, clerk_user_id, email) VALUES (?, ?, '') ON DUPLICATE KEY UPDATE id = id",[$identity['issuer'],$identity['user_id']]);
$row=ew_profile_row($db,$identity,true);
if (!$row['deleted_at'] && ($type==='user.deleted' || $updated>(int)$row['identity_updated_at'])) {
 if ($type==='user.deleted') {
  require_once __DIR__.'/lib/journal.php';
  if (j_one($db,"SELECT 1 AS installed FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='journal_accounts'")) j_delete_private($db,$identity);
  ew_stmt($db,"UPDATE user_profiles SET email='', full_name='', audience='', education_stage='', organization='', telegram='', campaign_json=NULL, landing_path='/', deleted_at=NOW(), identity_updated_at=?, version=version+1 WHERE id=?",[$updated,$row['id']]);
  ew_stmt($db,'DELETE FROM user_service_interests WHERE profile_id=?',[$row['id']]);
  ew_stmt($db,'DELETE FROM contact_consents WHERE profile_id=?',[$row['id']]);
  ew_stmt($db,"UPDATE crm_outbox SET payload='{}', delivered_at=NOW(), last_error='superseded_by_deletion' WHERE aggregate_type='profile' AND aggregate_id=? AND delivered_at IS NULL",[$row['id']]);
 } else {
  $email=ew_verified_email($user)??'';
  ew_stmt($db,'UPDATE user_profiles SET email=?, identity_updated_at=?, version=version+1 WHERE id=?',[$email,$updated,$row['id']]);
 }
 $row=ew_profile_row($db,$identity,true); ew_profile_queue($db,$row,$type==='user.deleted');
}
$db->commit(); unset($GLOBALS['ew_transaction']); ew_json(['success'=>true]);
