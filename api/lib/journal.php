<?php
require_once __DIR__ . '/profile.php';
require_once __DIR__ . '/journal-auth.php';
const J_POLICY = 'journal-2026-12-25';
const J_SUBJECTS = ['Computing','Engineering','Natural sciences','Mathematics','Social sciences','Humanities'];
function j_one(mysqli $db, string $sql, array $args = []): ?array { return ew_stmt($db,$sql,$args)->get_result()->fetch_assoc(); }
function j_all(mysqli $db, string $sql, array $args = []): array { return ew_stmt($db,$sql,$args)->get_result()->fetch_all(MYSQLI_ASSOC); }
function j_tx(mysqli $db, callable $work) { $db->begin_transaction(); $GLOBALS['ew_transaction']=$db; $out=$work(); $db->commit(); unset($GLOBALS['ew_transaction']); return $out; }
function j_audit(mysqli $db, array $who, string $action, string $resource): void { ew_stmt($db,'INSERT INTO journal_audit (issuer,subject,action,resource) VALUES (?,?,?,?)',[$who['issuer'],$who['user_id'],$action,$resource]); }
function j_intake(): void {
 if (!ew_enabled('JOURNAL_INTAKE_ENABLED') || !ew_enabled('JOURNAL_POLICY_APPROVED') || !filter_var(ew_setting('JOURNAL_ABANDONED_DAYS'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>90]]) || ew_setting('JOURNAL_GUARDIAN_CONTACT')==='' || ew_setting('JOURNAL_LANGUAGES')==='' || ew_setting('JOURNAL_LICENSE')!=='cc-by-4.0') ew_fail(503,'intake_paused','Journal intake is paused. You can still read posted papers.');
}
function j_account(mysqli $db, array $who): array {
 ew_stmt($db,'INSERT INTO journal_accounts (issuer,subject,email) VALUES (?,?,?) ON DUPLICATE KEY UPDATE email=IF(deleted_at IS NULL,VALUES(email),email)',[$who['issuer'],$who['user_id'],$who['email']]);
 $a=j_one($db,'SELECT * FROM journal_accounts WHERE issuer=? AND subject=?',[$who['issuer'],$who['user_id']]);
 if ($a['deleted_at']) ew_fail(403,'deleted','This journal account has been removed. Contact info@ethioware.org.'); return $a;
}
function j_staff(mysqli $db, string $permission): array {
 // One administrator holds every journal permission once email code + authenticator code are complete.
 if (j_admin_enabled()) return j_admin_staff($db);
 require_once __DIR__ . '/../../chatbot/admin/clerk.php';
 $h=$_SERVER['HTTP_AUTHORIZATION']??'';
 if (!preg_match('/^Bearer ([A-Za-z0-9_.-]{1,16000})$/',$h,$m)) ew_fail(401,'sign_in','Sign in with your restricted staff account.');
 $claims=chatbot_clerk_verify_session_token($m[1],$error);
 if (!$claims || !in_array($claims['azp']??'',ew_origins(),true) || chatbot_clerk_issuer()===ew_clerk_issuer()) ew_fail(403,'staff_only','A separate restricted staff identity is required.');
 $identity=chatbot_clerk_identity($claims);
 if (!chatbot_clerk_access_allowed($identity)) ew_fail(403,'staff_only','Staff access was not verified.');
 // Verify live session and MFA, not just a still-valid JWT.
 $sid=$claims['sid']??''; $secret=chatbot_clerk_setting('CLERK_SECRET_KEY');
 $res=$sid&&$secret?chatbot_clerk_http_get('https://api.clerk.com/v1/sessions/'.rawurlencode($sid),['Authorization: Bearer '.$secret]):null;
 $session=$res?json_decode($res['body'],true):null;
 if (!$res || $res['status']!==200 || ($session['status']??'')!=='active' || ($session['user_id']??'')!==$claims['sub']) ew_fail(403,'staff_session','Please sign in again with your staff account.');
 if (!isset($claims['fva'][1]) || (int)$claims['fva'][1]<0) ew_fail(403,'mfa_required','Complete staff multi-factor authentication.');
 $who=['issuer'=>chatbot_clerk_issuer(),'user_id'=>$claims['sub']];
 if (!j_one($db,'SELECT permission FROM journal_grants WHERE issuer=? AND subject=? AND permission=?',[$who['issuer'],$who['user_id'],$permission])) ew_fail(403,'journal_grant','This staff account has no permission for this journal action.');
 return $who;
}
function j_owned(mysqli $db, string $id, array $a, bool $lock=false): array {
 $m=j_one($db,'SELECT * FROM journal_manuscripts WHERE id=? AND account_id=?'.($lock?' FOR UPDATE':''),[$id,$a['id']]);
 if (!$m) ew_fail(404,'missing','Manuscript not found.'); return $m;
}
function j_storage(): string {
 $root=realpath(ew_setting('JOURNAL_PRIVATE_STORAGE')); $doc=realpath(__DIR__.'/../..');
 if (!$root || !is_writable($root) || $root===$doc || str_starts_with($root,$doc.DIRECTORY_SEPARATOR)) ew_fail(503,'storage','Private storage is unavailable.');
 return $root;
}
function j_file_path(string $id): string { if (!preg_match('/^[a-f0-9]{32}$/D',$id)) ew_fail(404,'missing','File not found.'); return j_storage().'/'.$id; }
function j_metadata(array $d): array {
 $out=[]; foreach (['title'=>300,'abstract'=>12000,'subject'=>60,'keywords'=>500,'ethics'=>2000,'conflicts'=>2000,'response'=>3000] as $k=>$max) $out[$k]=ew_text($d,$k,$max);
 if ($out['subject'] && !in_array($out['subject'],J_SUBJECTS,true)) ew_fail(422,'subject','Choose a listed subject.');
 $authors=$d['authors']??[]; if (!is_array($authors)||count($authors)>30) ew_fail(422,'authors','Use up to 30 authors.');
 $out['authors']=[]; foreach ($authors as $author) {
  if (!is_array($author)) ew_fail(422,'authors','Check the author details.');
  $name=ew_text($author,'name',150); $aff=ew_text($author,'affiliation',200); $email=strtolower(ew_text($author,'email',190));
  if (!$name || !filter_var($email,FILTER_VALIDATE_EMAIL) || in_array($email,array_column($out['authors'],'email'),true)) ew_fail(422,'authors','Each author needs a name and a unique valid email.');
  $out['authors'][]=['name'=>$name,'affiliation'=>$aff,'email'=>$email];
 }
 $out['corresponding_email']=strtolower(ew_text($d,'corresponding_email',190));
 $out['manuscript']=ew_text($d,'manuscript',32); $out['supplements']=$d['supplements']??[];
 if (!is_array($out['supplements']) || count($out['supplements'])>5) ew_fail(422,'files','Choose up to five supplements.');
 foreach (array_merge([$out['manuscript']],$out['supplements']) as $id) if ($id!=='' && (!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))) ew_fail(422,'files','Check your file selection.');
 foreach (['originality','authorship','posting_authorization'] as $k) $out[$k]=($d[$k]??false)===true;
 $out['license']=ew_text($d,'license',30); return $out;
}
function j_checksum(array $d): string { return hash('sha256',json_encode($d,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)); }
function j_files(mysqli $db, array $d, array $a): array {
 $files=[]; foreach (array_merge([$d['manuscript']],$d['supplements']) as $i=>$id) {
  $f=j_one($db,'SELECT * FROM journal_files WHERE id=? AND account_id=? AND removed_at IS NULL',[$id,$a['id']]);
  if (!$f || $f['kind']!==($i===0?'manuscript':'supplement')) ew_fail(422,'files','Upload your manuscript and check the supplements.');
  $path=j_file_path($id); if (!is_file($path) || !hash_equals($f['sha256'],hash_file('sha256',$path))) ew_fail(409,'file_changed','A file is unavailable. Upload it again.');
  $files[]=['id'=>$f['id'],'filename'=>$f['filename'],'sha256'=>$f['sha256'],'mime'=>$f['mime']];
 } return $files;
}
function j_submit_errors(array $d, string $email): array {
 $errors=[]; foreach (['title','abstract','subject','manuscript','ethics','conflicts'] as $key) if (empty($d[$key])) $errors[$key]='Complete this field (use “None” when applicable).';
 if (!count($d['authors']) || !in_array($email,array_column($d['authors'],'email'),true)) $errors['authors']='Add yourself as an author: your name and the email you signed in with.';
 if (!in_array($d['corresponding_email'],array_column($d['authors'],'email'),true)) $errors['corresponding_email']='Select a listed author.';
 foreach (['originality','authorship','posting_authorization'] as $key) if (!$d[$key]) $errors[$key]='Explicit confirmation is required.';
 if ($d['license']!=='cc-by-4.0') $errors['license']='Choose the publication license.'; return $errors;
}
function j_notify(mysqli $db,string $email,string $message): void { ew_stmt($db,'INSERT INTO journal_notifications (recipient,message) VALUES (?,?)',[$email,$message]); }
/** Plain-text UTF-8 journal mail. True means the local mail transport accepted it, not that it reached an inbox. */
function j_send_mail(string $email,string $subject,string $message): bool {
 return mail($email,$subject,wordwrap($message,900),['From'=>'Ethioware Journal <info@ethioware.org>','MIME-Version'=>'1.0','Content-Type'=>'text/plain; charset=UTF-8','Content-Transfer-Encoding'=>'8bit']);
}
/** The title and sender are typed by the author, so keep links and line breaks out of the title. */
function j_invitation_message(string $title,string $from,string $confirmation): string {
 $title=mb_substr(trim(preg_replace(['~(?:https?://|www\.)\S*~iu','/\s+/u'],['',' '],$title)),0,150);
 return "$from listed you as a coauthor of a paper for Ethioware Journal.\n\nTitle: $title\n\nTo review the paper and confirm your authorship, open this link and sign in with this email address:\nhttps://ethioware.org/ethioware-journal/dashboard#confirm=$confirmation\n\nThe link works for 14 days. If you do not know this person or did not work on this paper, ignore this email or contact info@ethioware.org.";
}
/** Queue inside the submission transaction, already claimed so maintenance cannot send a second copy while the request sends it. */
function j_queue_receipt(mysqli $db,string $email,string $title,string $id,int $version): array {
 $message="We received your submission to Ethioware Journal.\n\nTitle: ".preg_replace('/\s+/',' ',$title)."\nManuscript ID: $id\nVersion: $version\n\nIt is now awaiting editorial screening. This email confirms receipt; it is not an acceptance.\n\nTo follow its status or open the files you submitted, sign in at:\nhttps://ethioware.org/ethioware-journal/dashboard\n\nIf you did not submit this manuscript, contact info@ethioware.org.";
 ew_stmt($db,'INSERT INTO journal_notifications (recipient,message,attempts,next_attempt_at) VALUES (?,?,1,DATE_ADD(NOW(),INTERVAL 1 HOUR))',[$email,$message]);
 return ['row'=>$db->insert_id,'email'=>$email,'message'=>$message];
}
/** Call after commit. A mail or bookkeeping problem must never turn a saved submission into an error. */
function j_send_receipt(mysqli $db,array $receipt): bool {
 $sent=false;
 try {
  $sent=j_send_mail($receipt['email'],'We received your Ethioware Journal submission',$receipt['message']);
  // A refused message becomes due at once, so maintenance retries it when notifications are enabled.
  ew_stmt($db,$sent?'UPDATE journal_notifications SET delivered_at=NOW() WHERE id=?':'UPDATE journal_notifications SET next_attempt_at=NOW() WHERE id=?',[$receipt['row']]);
 } catch (Throwable $e) { error_log('journal receipt row='.$receipt['row'].' exception='.get_class($e)); }
 return $sent;
}
function j_public_snapshot(array $s): array {
 foreach ($s['authors'] as &$a) unset($a['email']); unset($a);
 foreach (['corresponding_email','response'] as $key) unset($s[$key]); return $s;
}
function j_delete_private(mysqli $db,array $identity): void {
 $a=j_one($db,'SELECT * FROM journal_accounts WHERE issuer=? AND subject=? FOR UPDATE',[$identity['issuer'],$identity['user_id']]); if (!$a) return;
 if ($identity['issuer'] === J_LOCAL_ISSUER) {
  if (j_is_admin_email($a['email'])) ew_fail(409,'admin_account','This email is the journal administrator sign-in, so its account cannot be removed. Nothing was changed.');
  ew_stmt($db, 'DELETE FROM journal_signin_codes WHERE email=?', [$a['email']]);
  ew_stmt($db, 'DELETE FROM journal_sessions WHERE email=?', [$a['email']]);
 }

 ew_stmt($db,"UPDATE journal_accounts SET email='',full_name='',school='',deleted_at=NOW() WHERE id=?",[$a['id']]);
 ew_stmt($db,"UPDATE journal_verifications SET full_name='',school='',reason=NULL WHERE account_id=?",[$a['id']]);
 ew_stmt($db,"UPDATE journal_files SET expires_at=NOW() WHERE account_id=? AND kind='transcript'",[$a['id']]);
 ew_stmt($db,'UPDATE journal_versions v JOIN journal_manuscripts m ON m.id=v.manuscript_id SET v.corresponding_email=NULL WHERE m.account_id=?',[$a['id']]);
 ew_stmt($db,"UPDATE journal_decisions d JOIN journal_manuscripts m ON m.id=d.manuscript_id SET d.reason='[Removed at author request]' WHERE m.account_id=? AND d.decision IN ('author_request','author_response')",[$a['id']]);
 // Preserve published scholarly records and active editorial obligations; discard unsubmitted private drafts.
 ew_stmt($db,"DELETE c FROM journal_confirmations c JOIN journal_manuscripts m ON m.id=c.manuscript_id WHERE m.account_id=?",[$a['id']]);
 ew_stmt($db,"DELETE v FROM journal_versions v JOIN journal_manuscripts m ON m.id=v.manuscript_id WHERE m.account_id=? AND v.state IN ('submitted','revisions','declined')",[$a['id']]);
 ew_stmt($db,"UPDATE journal_files SET expires_at=NOW() WHERE account_id=? AND id NOT IN (SELECT jt.file_id FROM journal_versions v JOIN JSON_TABLE(v.snapshot, '$.files[*]' COLUMNS(file_id VARCHAR(32) PATH '$.id')) AS jt)",[$a['id']]);
 ew_stmt($db,"DELETE n FROM journal_notifications n WHERE n.recipient=?",[$a['email']]);
 ew_stmt($db,"UPDATE journal_manuscripts SET draft='{}' WHERE account_id=?",[$a['id']]);
 j_audit($db,$identity,'account_deleted',(string)$a['id']);
}
function j_https_url(string $url): bool { return strlen($url)<=2000 && filter_var($url,FILTER_VALIDATE_URL) && parse_url($url,PHP_URL_SCHEME)==='https' && !parse_url($url,PHP_URL_USER) && !parse_url($url,PHP_URL_PASS); }

function j_draft_files(mysqli $db,array $d,array $a): void {
 foreach (array_merge([$d['manuscript']],$d['supplements']) as $i=>$id) {
  if ($id==='') continue;
  $f=j_one($db,'SELECT id FROM journal_files WHERE id=? AND account_id=? AND kind=? AND removed_at IS NULL',[$id,$a['id'],$i===0?'manuscript':'supplement']);
  if (!$f) ew_fail(422,'files','Choose one of your own uploaded manuscript or supplement files.');
  ew_stmt($db,'UPDATE journal_files SET expires_at=IF(expires_at IS NULL,NULL,DATE_ADD(NOW(),INTERVAL ? DAY)) WHERE id=?',[max(1,min(90,(int)ew_setting('JOURNAL_ABANDONED_DAYS'))),$id]);
 }
}

function j_notify_editor(mysqli $db,string $message): void {
 $email=ew_setting('JOURNAL_EDITOR_EMAIL');
 if (filter_var($email,FILTER_VALIDATE_EMAIL)) j_notify($db,$email,$message.' Sign in to https://ethioware.org/ethioware-journal/reviewer');
}
