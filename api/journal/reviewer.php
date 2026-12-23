<?php
require_once __DIR__.'/../lib/journal.php';
$method=$_SERVER['REQUEST_METHOD']??'GET'; ew_request(['GET','POST'],$method==='POST'); $db=ew_db(); ew_rate_limit($db,'journal-reviewer',120);
$input=$method==='GET'?$_GET:ew_body(); $action=ew_text($input,'action',30);
$permission=($action==='verify'||$action==='verifications')?'verify':(in_array($action,['publisher','notice'],true)?'maintain':($action==='reconcile'?'publish':'review'));
$who=j_staff($db,$permission); if ($method==='GET' && $action!=='verifications') j_staff($db,'publish');
if ($method==='GET') {
 if ($action==='verifications') ew_json(['success'=>true,'cases'=>j_all($db,"SELECT v.* FROM journal_verifications v JOIN journal_accounts a ON a.id=v.account_id WHERE v.state='pending' AND a.deleted_at IS NULL ORDER BY v.id")]);
 $papers=j_all($db,"SELECT m.id,m.state,m.external_state,m.public_version FROM journal_manuscripts m WHERE m.state IN ('submitted','revisions','declined','publishing','posted') ORDER BY m.updated_at");
 foreach ($papers as &$p) { $p['versions']=j_all($db,'SELECT * FROM journal_versions WHERE manuscript_id=? ORDER BY number DESC',[$p['id']]); foreach ($p['versions'] as &$v) $v['snapshot']=json_decode($v['snapshot'],true); unset($v); $p['decisions']=j_all($db,'SELECT version,decision,reason,created_at FROM journal_decisions WHERE manuscript_id=? ORDER BY id',[$p['id']]); $p['jobs']=j_all($db,'SELECT id,version,state,draft_id,last_error FROM journal_jobs WHERE manuscript_id=?',[$p['id']]); } unset($p);
 ew_json(['success'=>true,'manuscripts'=>$papers]);
}
$out=j_tx($db,function()use($db,$input,$action,$who) {
 $reason=ew_text($input,'reason',3000); if (!$reason) ew_fail(422,'reason','Record the reason for this action.');
 if ($action==='verify') {
  // The queue returns this numeric key as a JSON number; accept it as sent.
  $id=is_int($input['id']??null)?(string)$input['id']:ew_text($input,'id',30); $v=j_one($db,'SELECT * FROM journal_verifications WHERE id=?',[$id]); if (!$v) ew_fail(404,'case','Case not found.');
  j_one($db,'SELECT id FROM journal_accounts WHERE id=? FOR UPDATE',[$v['account_id']]); $v=j_one($db,'SELECT * FROM journal_verifications WHERE id=? FOR UPDATE',[$id]);
  $state=ew_text($input,'state',24); if (!in_array($state,['verified','clearer_document','declined'],true)||$v['state']!=='pending') ew_fail(409,'state','Choose a decision for a pending case.');
  ew_stmt($db,'UPDATE journal_verifications SET state=?,reason=?,decided_at=NOW() WHERE id=?',[$state,$reason,$id]);
  ew_stmt($db,'UPDATE journal_files SET expires_at=LEAST(expires_at,DATE_ADD(NOW(),INTERVAL 30 DAY)) WHERE id=?',[$v['file_id']]); j_audit($db,$who,'verification_'.$state,$id); $owner=j_one($db,'SELECT email FROM journal_accounts WHERE id=?',[$v['account_id']]); if ($owner['email']) j_notify($db,$owner['email'],'Your journal enrollment decision is ready. Sign in to your journal dashboard to view the decision and next action.'); return ['message'=>'Enrollment decision recorded.'];
 }
 $id=ew_text($input,'id',24); $m=j_one($db,'SELECT * FROM journal_manuscripts WHERE id=? FOR UPDATE',[$id]); if (!$m) ew_fail(404,'missing','Manuscript not found.');
 if ($action==='decision') {
  $n=(int)($input['version']??0); $v=j_one($db,'SELECT * FROM journal_versions WHERE manuscript_id=? AND number=? FOR UPDATE',[$id,$n]); $decision=ew_text($input,'decision',30);
  if (!$v || $v['state']!=='submitted'||$m['state']!=='submitted'||!in_array($decision,['revisions','declined','approved'],true)) ew_fail(409,'state','This exact version is no longer awaiting a decision.');
  if ($decision==='approved') {
   // Approval also requires a publication grant; one transaction creates exactly one job.
   j_staff($db,'publish'); $env=ew_setting('JOURNAL_ZENODO_ENV','sandbox'); if (!in_array($env,['sandbox','production'],true)) ew_fail(503,'config','Publication environment unavailable.');
   ew_stmt($db,'INSERT INTO journal_jobs (manuscript_id,version,checksum,environment) VALUES (?,?,?,?)',[$id,$n,$v['checksum'],$env]);
  }
  ew_stmt($db,'UPDATE journal_versions SET state=? WHERE manuscript_id=? AND number=?',[$decision,$id,$n]);
  ew_stmt($db,'UPDATE journal_manuscripts SET state=? WHERE id=?',[$decision==='approved'?'publishing':$decision,$id]);
  ew_stmt($db,'INSERT INTO journal_decisions (manuscript_id,version,decision,reason,issuer,subject) VALUES (?,?,?,?,?,?)',[$id,$n,$decision,$reason,$who['issuer'],$who['user_id']]);
  if ($v['corresponding_email']) j_notify($db,$v['corresponding_email'],'Editorial decision for '.$id.' version '.$n.': '.$decision.'. View comments in your authenticated journal dashboard.');
 } elseif ($action==='publisher') {
  $state=ew_text($input,'state',20); $name=ew_text($input,'publisher_name',200); $url=ew_text($input,'publisher_url',2000); $citation=ew_text($input,'publisher_citation',3000);
  if (!in_array($state,['accepted','published'],true)||!$name||($state==='published'&&(!$citation||!j_https_url($url)))) ew_fail(422,'publisher','Provide the verified publisher name, HTTPS paper link and separate citation.');
  ew_stmt($db,'UPDATE journal_manuscripts SET external_state=?,publisher_name=?,publisher_url=?,publisher_citation=? WHERE id=?',[$state,$name,$state==='published'?$url:'',$citation,$id]);
 } elseif ($action==='notice') {
  $notice=gmdate('Y-m-d').': '.$reason; ew_stmt($db,'UPDATE journal_manuscripts SET notice=? WHERE id=?',[$notice,$id]);
 } elseif ($action==='reconcile') {
  $job=j_one($db,"SELECT * FROM journal_jobs WHERE manuscript_id=? AND version=? AND state='reconcile' FOR UPDATE",[$id,(int)($input['version']??0)]);
  $remote=ew_text($input,'draft_id',60); if (!$job||!preg_match('/^[1-9][0-9]*$/D',$remote)) ew_fail(422,'reconcile','Provide the existing Zenodo deposit ID after inspecting the remote account.');
  // The worker re-reads and verifies the deposit marker before any further write.
  ew_stmt($db,"UPDATE journal_jobs SET draft_id=?,state='pending',last_error=NULL WHERE id=?",[$remote,$job['id']]);
 } else ew_fail(422,'action','Unknown review action.');
 j_audit($db,$who,$action,$id); return ['message'=>'Editorial action recorded.'];
}); ew_json(['success'=>true]+$out);
