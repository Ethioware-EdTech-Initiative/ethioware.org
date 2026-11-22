<?php
require_once __DIR__.'/../lib/journal.php';
ew_request(['POST'],true); $who=ew_public_auth(); $db=ew_db(); ew_rate_limit($db,'journal-confirm',60);
$input=ew_body(); $id=ew_text($input,'id',32); $token=ew_text($input,'token',64);
$c=j_one($db,'SELECT * FROM journal_confirmations WHERE id=? AND email=? AND expires_at>NOW()',[$id,$who['email']]);
if (!$c||!hash_equals($c['token_hash'],hash('sha256',$token))) ew_fail(404,'invitation','Invitation unavailable or expired. Ask the submitting author to invite you again.');
$m=j_one($db,'SELECT draft FROM journal_manuscripts WHERE id=?',[$c['manuscript_id']]); $d=json_decode($m['draft'],true);
if (!hash_equals($c['checksum'],j_checksum($d))) ew_fail(409,'changed','The manuscript changed. Ask for a fresh invitation.');
if (($input['action']??'')==='preview') ew_json(['success'=>true,'draft'=>j_public_snapshot($d),'manuscript_id'=>$c['manuscript_id']]);
if (($input['confirm']??false)!==true) ew_fail(422,'confirm','Explicitly confirm your contribution and public posting.');
ew_stmt($db,'UPDATE journal_confirmations SET confirmed_at=COALESCE(confirmed_at,NOW()) WHERE id=?',[$id]); j_audit($db,$who,'authorship_confirmed',$c['manuscript_id']); ew_json(['success'=>true,'message'=>'Your authorship confirmation has been recorded.']);
