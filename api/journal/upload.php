<?php
require_once __DIR__.'/../lib/journal.php';
// Separate bounded multipart boundary: the shared 64 KiB JSON limit is unchanged.
ew_config();
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') { header('Allow: POST'); ew_fail(405,'method','Use POST.'); }
if (!in_array($_SERVER['HTTP_ORIGIN']??'',ew_origins(),true)) ew_fail(403,'origin','Upload from the Ethioware website.');
if ((int)($_SERVER['CONTENT_LENGTH']??0)>22020096) ew_fail(413,'too_large','Upload one file of at most 20 MiB.');
j_intake(); $who=ew_public_auth(); $db=ew_db(); ew_rate_limit($db,'journal-upload',25); $a=j_account($db,$who);
$kind=$_POST['kind']??'';
if (!is_string($kind)||!in_array($kind,['transcript','manuscript','supplement'],true)) ew_fail(422,'kind','Choose a file purpose.');
if ($kind==='transcript' && ($_POST['consent']??'')!=='true') ew_fail(422,'consent','Review the transcript processing notice first.');
$f=$_FILES['file']??[]; $tmp=$f['tmp_name']??'';
if (!is_string($tmp)||($f['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file($tmp)) ew_fail(422,'upload','Choose a file and retry.');
$bytes=filesize($tmp); $max=$kind==='transcript'?5242880:20971520;
if ($bytes===0||$bytes>$max) ew_fail(413,'too_large',$kind==='transcript'?'Transcript limit: 5 MiB.':'File limit: 20 MiB.');
$mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp); $ext=strtolower(pathinfo($f['name'],PATHINFO_EXTENSION));
$allowed=$kind==='transcript'?['pdf'=>['application/pdf'],'png'=>['image/png'],'jpg'=>['image/jpeg'],'jpeg'=>['image/jpeg']]:($kind==='manuscript'?['pdf'=>['application/pdf']]:['pdf'=>['application/pdf'],'csv'=>['text/plain','text/csv'],'txt'=>['text/plain'],'png'=>['image/png'],'jpg'=>['image/jpeg']]);
if (!isset($allowed[$ext])||!in_array($mime,$allowed[$ext],true)) ew_fail(422,'file_type','Unsupported file type. Use the formats listed in author guidelines.');
if ($mime==='application/pdf' && file_get_contents($tmp,false,null,0,5)!=='%PDF-') ew_fail(422,'file_type','This is not a PDF.');
$id=bin2hex(random_bytes(16)); $path=j_file_path($id); $sha=hash_file('sha256',$tmp);
$db->begin_transaction(); $GLOBALS['ew_transaction']=$db;
$locked=j_one($db,'SELECT deleted_at FROM journal_accounts WHERE id=? FOR UPDATE',[$a['id']]); if ($locked['deleted_at']) ew_fail(403,'deleted','This journal account has been removed.');
if (!move_uploaded_file($tmp,$path)) ew_fail(503,'storage','Upload could not be saved.'); chmod($path,0600);
try {
 $days=max(1,min(90,(int)ew_setting('JOURNAL_ABANDONED_DAYS')));
 // Public filenames contain no client-provided path or student document name.
 $name=($kind==='transcript'?'verification':$kind).'-'.substr($id,0,12).'.'.$ext;
 ew_stmt($db,'INSERT INTO journal_files (id,account_id,kind,filename,mime,bytes,sha256,expires_at) VALUES (?,?,?,?,?,?,?,DATE_ADD(NOW(),INTERVAL ? DAY))',[$id,$a['id'],$kind,$name,$mime,$bytes,$sha,$days]);
 j_audit($db,$who,'file_uploaded',$id); $db->commit(); unset($GLOBALS['ew_transaction']);
} catch (Throwable $e) { unlink($path); throw $e; }
ew_json(['success'=>true,'file'=>['id'=>$id,'filename'=>$name,'kind'=>$kind]]);
