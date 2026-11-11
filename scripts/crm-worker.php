<?php
// Run from cPanel cron. Never expose this script as an HTTP endpoint.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once (getenv('ETHIOWARE_SITE_ROOT') ?: dirname(__DIR__)) . '/api/lib/profile.php';
ew_config();
if (!ew_enabled('PUBLIC_CRM_ENABLED')) { fwrite(STDOUT, "CRM delivery disabled.\n"); exit; }
$db=ew_db();
$lock=ew_stmt($db,"SELECT GET_LOCK('ethioware-crm-worker',0) AS acquired")->get_result()->fetch_assoc();
if (!(int)$lock['acquired']) exit;
$url=ew_setting('PUBLIC_CRM_URL'); $secret=ew_setting('PUBLIC_CRM_SECRET');
if (!str_starts_with($url,'https://') || !$secret || parse_url($url,PHP_URL_USER) || parse_url($url,PHP_URL_PASS)) { fwrite(STDERR,"Configure a trusted HTTPS CRM endpoint and secret.\n"); exit(1); }
// Deliberate manual replay after inspecting the CRM and redacted error category.
if (isset($argv[1])) {
 if (!preg_match('/^--replay=([0-9]+)$/',$argv[1],$m)) { fwrite(STDERR,"Usage: php scripts/crm-worker.php [--replay=ID]\n"); exit(1); }
 ew_stmt($db,'UPDATE crm_outbox SET dead_at=NULL, attempts=0, next_attempt_at=NOW() WHERE id=? AND delivered_at IS NULL',[$m[1]]);
}
$count=0;
try {
 while ($count++<50) {
  $db->begin_transaction();
  $row=ew_stmt($db,"SELECT q.* FROM crm_outbox q WHERE q.delivered_at IS NULL AND q.dead_at IS NULL AND (q.next_attempt_at IS NULL OR q.next_attempt_at<=NOW()) AND NOT EXISTS (SELECT 1 FROM crm_outbox older WHERE older.aggregate_type=q.aggregate_type AND older.aggregate_id=q.aggregate_id AND older.id<q.id AND older.delivered_at IS NULL) ORDER BY q.id LIMIT 1 FOR UPDATE")->get_result()->fetch_assoc();
  if (!$row) { $db->rollback(); break; }
  $event=['event_id'=>$row['event_id'],'type'=>$row['aggregate_type'],'external_id'=>'ethioware-' . $row['aggregate_type'] . '-' . $row['aggregate_id'],'version'=>(int)$row['version'],'data'=>json_decode($row['payload'],true)];
  $body=json_encode($event,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
  $ch=curl_init($url);
  curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Content-Type: application/json','Idempotency-Key: ' . $row['event_id'],'X-Instatic-Signature: ' . hash_hmac('sha256',$body,$secret)]]);
  if (ini_get('curl.cainfo')) curl_setopt($ch, CURLOPT_CAINFO, ini_get('curl.cainfo'));
  // Keep this row locked until delivery finishes, serializing deletion/redaction with delivery.
  $response=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $transportCode=curl_errno($ch); unset($ch);
  if ($response!==false && $status>=200 && $status<300) {
   ew_stmt($db,'UPDATE crm_outbox SET delivered_at=NOW(), last_error=NULL WHERE id=?',[$row['id']]);
  } else {
   $attempt=(int)$row['attempts']+1; $delay=min(86400,30*(2**min(12,$attempt)));
   $error=$response===false?'transport_' . $transportCode:'http_' . $status;
   ew_stmt($db,'UPDATE crm_outbox SET attempts=?, next_attempt_at=DATE_ADD(NOW(), INTERVAL ? SECOND), dead_at=IF(? >= 10, NOW(), NULL), last_error=? WHERE id=?',[$attempt,$delay,$attempt,$error,$row['id']]);
   fwrite(STDERR,'CRM event ' . $row['id'] . ' ' . $error . "\n");
  }
  $db->commit();
 }
 // Request IDs live for at least 30 days. Do not retry a month-old submission automatically.
 ew_stmt($db,'DELETE FROM request_limits WHERE expires_at<NOW()');
 ew_stmt($db,'DELETE FROM submission_requests WHERE created_at<DATE_SUB(NOW(), INTERVAL 30 DAY)');
 $health=ew_stmt($db,'SELECT COUNT(*) AS pending, SUM(dead_at IS NOT NULL) AS dead, MIN(created_at) AS oldest FROM crm_outbox WHERE delivered_at IS NULL')->get_result()->fetch_assoc();
 fwrite(STDOUT,json_encode($health) . "\n");
 if ((int)$health['dead']>0 || ($health['oldest'] && strtotime($health['oldest'])<time()-86400)) exit(1);
} finally { ew_stmt($db,"SELECT RELEASE_LOCK('ethioware-crm-worker')"); }
