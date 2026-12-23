<?php
require_once __DIR__.'/../lib/journal.php';
$method=$_SERVER['REQUEST_METHOD']??'GET'; ew_request(['GET','POST','DELETE'],$method!=='GET');
$who=j_author_auth(); $db=ew_db(); ew_rate_limit($db,'journal-workspace',120); $a=j_account($db,$who);
if ($method==='GET') {
 $papers=j_all($db,'SELECT * FROM journal_manuscripts WHERE account_id=? ORDER BY updated_at DESC',[$a['id']]);
 foreach ($papers as &$p) { $p['draft']=json_decode($p['draft'],true); $p['versions']=j_all($db,'SELECT number,state,created_at,doi FROM journal_versions WHERE manuscript_id=? ORDER BY number',[$p['id']]); $p['decisions']=j_all($db,'SELECT version,decision,reason,created_at FROM journal_decisions WHERE manuscript_id=? ORDER BY id',[$p['id']]); } unset($p);
 ew_json(['success'=>true,'account'=>$a,'email'=>$who['email'],'verification'=>j_one($db,'SELECT id,state,reason,created_at FROM journal_verifications WHERE account_id=? ORDER BY id DESC LIMIT 1',[$a['id']]),'manuscripts'=>$papers,'files'=>j_all($db,"SELECT id,filename,kind FROM journal_files WHERE account_id=? AND removed_at IS NULL AND kind<>'transcript' ORDER BY created_at DESC",[$a['id']]),'intake_enabled'=>ew_enabled('JOURNAL_INTAKE_ENABLED'),'languages'=>ew_setting('JOURNAL_LANGUAGES'),'abandoned_days'=>ew_setting('JOURNAL_ABANDONED_DAYS'),'guardian_contact'=>ew_setting('JOURNAL_GUARDIAN_CONTACT')]);
}
if ($method==='DELETE') { j_tx($db,fn()=>j_delete_private($db,$who)); ew_json(['success'=>true,'message'=>'Private cleanup requested. Published scholarly records have a separate correction and withdrawal process.']); }
j_intake(); $input=ew_body(); $action=ew_text($input,'action',30);
$out=j_tx($db,function() use($db,$a,$who,$input,$action) {
 // Serialize account actions, including submission versus verification changes.
 $locked=j_one($db,'SELECT deleted_at FROM journal_accounts WHERE id=? FOR UPDATE',[$a['id']]); if ($locked['deleted_at']) ew_fail(403,'deleted','This journal account has been removed.');
 if ($action==='onboard') {
  $name=ew_text($input,'full_name',150); $school=ew_text($input,'school',200); $file=ew_text($input,'file_id',32);
  if (!$name||!$school||($input['consent']??false)!==true) ew_fail(422,'consent','Enter your name and school and review the privacy notice.');
  if (!j_one($db,"SELECT id FROM journal_files WHERE id=? AND account_id=? AND kind='transcript' AND removed_at IS NULL",[$file,$a['id']])) ew_fail(422,'transcript','Upload your recent transcript.');
  ew_stmt($db,'UPDATE journal_accounts SET full_name=?,school=?,policy_revision=?,consent_at=NOW() WHERE id=?',[$name,$school,J_POLICY,$a['id']]);
  ew_stmt($db,"UPDATE journal_verifications SET state='superseded',decided_at=NOW() WHERE account_id=? AND state='pending'",[$a['id']]);
  ew_stmt($db,'INSERT INTO journal_verifications (account_id,file_id,full_name,school) VALUES (?,?,?,?)',[$a['id'],$file,$name,$school]);
  // Expiry is the maximum pending case lifetime; decision shortens it to 30 days.
  ew_stmt($db,'UPDATE journal_files SET expires_at=DATE_ADD(NOW(), INTERVAL 90 DAY) WHERE id=?',[$file]);
  j_notify_editor($db,'A student enrollment case is ready for review.');
  return ['message'=>'Enrollment verification requested. You may draft while it is pending.'];
 }
 if ($action==='save') {
  $d=j_metadata($input['draft']??[]); $id=ew_text($input,'id',24);
  if (!$id) { j_draft_files($db,$d,$a); $id=bin2hex(random_bytes(12)); ew_stmt($db,'INSERT INTO journal_manuscripts (id,account_id,draft,subject) VALUES (?,?,?,?)',[$id,$a['id'],json_encode($d),$d['subject']]); return ['id'=>$id,'revision'=>1]; }
  $m=j_owned($db,$id,$a,true); j_draft_files($db,$d,$a);
  if (!in_array($m['state'],['draft','revisions','posted'],true)) ew_fail(409,'frozen','This version is under review. Wait for an editorial decision.');
  if ((int)($input['revision']??0)!==(int)$m['revision']) ew_fail(409,'stale','This draft changed in another window. Reload before saving.');
  ew_stmt($db,'UPDATE journal_manuscripts SET draft=?,subject=?,revision=revision+1 WHERE id=?',[json_encode($d),$d['subject'],$id]);
  return ['id'=>$id,'revision'=>(int)$m['revision']+1];
 }
 $id=ew_text($input,'id',24); $m=j_owned($db,$id,$a,true); $d=json_decode($m['draft'],true); $checksum=j_checksum($d);
 if ($action==='invite') {
  if (!in_array($m['state'],['draft','revisions','posted'],true)) ew_fail(409,'frozen','This manuscript is frozen.');
  foreach ($d['authors'] as $author) {
   if ($author['email']===$who['email']) continue;
   if (j_one($db,'SELECT id FROM journal_confirmations WHERE manuscript_id=? AND checksum=? AND email=? AND expires_at>NOW()',[$id,$checksum,$author['email']])) continue;
   ew_stmt($db,'DELETE FROM journal_confirmations WHERE manuscript_id=? AND checksum=? AND email=?',[$id,$checksum,$author['email']]);
   $token=bin2hex(random_bytes(32)); $cid=bin2hex(random_bytes(16));
   ew_stmt($db,'INSERT INTO journal_confirmations (id,manuscript_id,checksum,email,token_hash,expires_at) VALUES (?,?,?,?,?,DATE_ADD(NOW(),INTERVAL 14 DAY))',[$cid,$id,$checksum,$author['email'],hash('sha256',$token)]);
   j_notify($db,$author['email'],'Confirm your authorship of “'.$d['title'].'”. Sign in using this email and review the manuscript in your dashboard: https://ethioware.org/ethioware-journal/dashboard#confirm='.$cid.'.'.$token);
  } return ['message'=>'Coauthor invitations queued. Changing the draft requires fresh confirmations.'];
 }
 if ($action==='submit') {
  if ($m['state']==='submitted') return ['message'=>'This manuscript is already submitted.','id'=>$id];
  if (!in_array($m['state'],['draft','revisions','posted'],true)) ew_fail(409,'state','This manuscript cannot be submitted now.');
  $v=j_one($db,'SELECT state FROM journal_verifications WHERE account_id=? ORDER BY id DESC LIMIT 1',[$a['id']]);
  if (($v['state']??'')!=='verified') ew_fail(403,'eligibility','Your enrollment must be verified before submission.');
  $errors=j_submit_errors($d,$who['email']); if ($errors) ew_fail(422,'incomplete','Complete the required manuscript fields.',$errors);
  $files=j_files($db,$d,$a);
  foreach ($d['authors'] as $author) if ($author['email']!==$who['email'] && !j_one($db,'SELECT id FROM journal_confirmations WHERE manuscript_id=? AND checksum=? AND email=? AND confirmed_at IS NOT NULL',[$id,$checksum,$author['email']])) ew_fail(422,'confirmations','All coauthors must confirm this exact draft.');
  $number=(int)(j_one($db,'SELECT MAX(number) AS n FROM journal_versions WHERE manuscript_id=?',[$id])['n']??0)+1;
  $snapshot=j_public_snapshot($d)+['files'=>$files]; $frozen=json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
  ew_stmt($db,'INSERT INTO journal_versions (manuscript_id,number,snapshot,corresponding_email,checksum) VALUES (?,?,?,?,?)',[$id,$number,$frozen,$d['corresponding_email'],hash('sha256',$frozen)]);
  if ($d['response']) ew_stmt($db,"INSERT INTO journal_decisions (manuscript_id,version,decision,reason,issuer,subject) VALUES (?,?,'author_response',?,?,?)",[$id,$number,$d['response'],$who['issuer'],$who['user_id']]);
  foreach ($files as $f) ew_stmt($db,'UPDATE journal_files SET expires_at=NULL WHERE id=?',[$f['id']]);
  ew_stmt($db,"UPDATE journal_manuscripts SET state='submitted' WHERE id=?",[$id]); j_audit($db,$who,'submitted',$id.':'.$number);
  $receipt=j_queue_receipt($db,$who['email'],$d['title'],$id,$number);
  j_notify_editor($db,'Manuscript '.$id.' version '.$number.' is ready for screening.');
  return ['id'=>$id,'version'=>$number,'message'=>'Submission received. Your manuscript is awaiting editorial screening.','receipt'=>$receipt];
 }
 if ($action==='report') { $message=ew_text($input,'message',3000); if (!$message) ew_fail(422,'message','Describe the acceptance, correction, or withdrawal request.'); j_audit($db,$who,'maintenance_requested',$id); ew_stmt($db,'INSERT INTO journal_decisions (manuscript_id,version,decision,reason,issuer,subject) VALUES (?,0,?,?,?,?)',[$id,'author_request',$message,$who['issuer'],$who['user_id']]); j_notify_editor($db,'A maintenance request for manuscript '.$id.' is ready for review.'); return ['message'=>'Your request is in the editorial history.']; }
 ew_fail(422,'action','Unknown workspace action.');
});
if (isset($out['receipt'])) {
 // Sent only once the submission is committed.
 $out['email_sent']=j_send_receipt($db,$out['receipt']); unset($out['receipt']);
 $out['message'].=$out['email_sent']?' We sent a confirmation email to '.$who['email'].'.':' We could not send the confirmation email just now; your submission is saved. Keep this manuscript ID: '.$out['id'].'.';
}
ew_json(['success'=>true]+$out);
