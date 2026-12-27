<?php
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
$site=getenv('ETHIOWARE_SITE_ROOT')?:dirname(__DIR__); require_once $site.'/api/lib/journal.php'; ew_config(); $db=ew_db();
if ((int)(j_one($db,"SELECT GET_LOCK('ethioware-journal-maintenance',0) AS acquired")['acquired']??0)!==1) exit;
try {
 if (ew_enabled('JOURNAL_LOCAL_AUTH_ENABLED')) {
  ew_stmt($db,'DELETE FROM journal_signin_codes WHERE expires_at<=NOW()');
  ew_stmt($db,'DELETE FROM journal_sessions WHERE expires_at<=NOW()');
  if (j_admin_enabled()) ew_stmt($db,'DELETE FROM journal_admin_sessions WHERE expires_at<=NOW()');
 }
 foreach (j_all($db,'SELECT id FROM journal_files WHERE expires_at<=NOW() AND removed_at IS NULL LIMIT 100') as $f) {
  $path=j_file_path($f['id']); if (is_file($path)&&!unlink($path)) continue;
  foreach (glob($path.'.*')?:[] as $copy) unlink($copy);
  ew_stmt($db,'UPDATE journal_files SET removed_at=NOW() WHERE id=?',[$f['id']]);
 }
 // Crash between disk move and DB insert leaves an opaque orphan. Age out after the approved abandoned period.
 $days=max(1,min(90,(int)ew_setting('JOURNAL_ABANDONED_DAYS','7')));
 foreach (glob(j_storage().'/*')?:[] as $path) if (preg_match('/^[a-f0-9]{32}$/D',basename($path)) && filemtime($path)<time()-86400*$days && !j_one($db,'SELECT id FROM journal_files WHERE id=?',[basename($path)])) unlink($path);
 ew_stmt($db,'DELETE FROM journal_confirmations WHERE expires_at<=NOW()');
 if (ew_enabled('JOURNAL_NOTIFICATIONS_ENABLED')) foreach (j_all($db,'SELECT * FROM journal_notifications WHERE delivered_at IS NULL AND attempts<5 AND next_attempt_at<=NOW() ORDER BY id LIMIT 20') as $n) {
  ew_stmt($db,'UPDATE journal_notifications SET attempts=attempts+1,next_attempt_at=DATE_ADD(NOW(),INTERVAL 1 HOUR) WHERE id=?',[$n['id']]);
  if (j_send_mail($n['recipient'],'Ethioware Journal update',$n['message'])) ew_stmt($db,'UPDATE journal_notifications SET delivered_at=NOW() WHERE id=?',[$n['id']]);
 }
} finally { ew_stmt($db,"SELECT RELEASE_LOCK('ethioware-journal-maintenance')"); }
