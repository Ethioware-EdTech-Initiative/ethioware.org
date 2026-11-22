<?php
require_once __DIR__.'/../lib/journal.php';
ew_request(['GET']); $db=ew_db(); ew_rate_limit($db,'journal-file',100); $id=ew_text($_GET,'id',32);
$f=j_one($db,'SELECT * FROM journal_files WHERE id=? AND removed_at IS NULL',[$id]); if (!$f) ew_fail(404,'file','File unavailable.');
if (($_GET['staff']??'')==='1') { $who=j_staff($db,$f['kind']==='transcript'?'verify':'review'); }
else {
 $who=ew_public_auth(); $a=j_account($db,$who);
 if ((string)$f['account_id']!==(string)$a['id'] || $f['kind']==='transcript') ew_fail(403,'file','This file is restricted.');
}
j_audit($db,$who,'document_access',$id); $path=j_file_path($id); if (!is_file($path)) ew_fail(404,'file','File unavailable.');
header('Cache-Control: private, no-store, max-age=0'); header('Pragma: no-cache'); header('Expires: 0'); header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: sandbox; default-src 'none'"); header('Content-Type: '.$f['mime']); header('Content-Disposition: attachment; filename="'.$f['filename'].'"'); header('Content-Length: '.filesize($path)); readfile($path);
