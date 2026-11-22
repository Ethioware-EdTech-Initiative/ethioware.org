<?php
require_once __DIR__.'/../lib/journal.php'; ew_request(['POST'],true); $input=ew_body(); $who=ew_public_auth(); $db=ew_db(); ew_rate_limit($db,'journal-coauthor-file',60);
$id=ew_text($input,'id',32); $token=ew_text($input,'token',64);
$c=j_one($db,'SELECT * FROM journal_confirmations WHERE id=? AND email=? AND expires_at>NOW()',[$id,$who['email']]);
if (!$c||!hash_equals($c['token_hash'],hash('sha256',$token))) ew_fail(404,'invitation','Invitation unavailable.');
$m=j_one($db,'SELECT draft,account_id FROM journal_manuscripts WHERE id=?',[$c['manuscript_id']]); $d=json_decode($m['draft'],true);
if (!hash_equals($c['checksum'],j_checksum($d))) ew_fail(409,'changed','Ask for an invitation to the current draft.');
$wanted=ew_text($input,'file',32); $file=$wanted?:$d['manuscript'];
if (!in_array($file,array_merge([$d['manuscript']],$d['supplements']),true)) ew_fail(404,'file','File unavailable.');
$f=j_one($db,"SELECT * FROM journal_files WHERE id=? AND account_id=? AND kind<>'transcript' AND removed_at IS NULL",[$file,$m['account_id']]); if (!$f) ew_fail(404,'file','File unavailable.');
$path=j_file_path($file); if (!is_file($path)) ew_fail(404,'file','File unavailable.'); j_audit($db,$who,'coauthor_document_access',$file);
header('Cache-Control: private, no-store, max-age=0'); header('Pragma: no-cache'); header('Expires: 0'); header("Content-Security-Policy: sandbox; default-src 'none'"); header('Content-Type: '.$f['mime']); header('Content-Disposition: attachment; filename="'.$f['filename'].'"'); readfile($path);
