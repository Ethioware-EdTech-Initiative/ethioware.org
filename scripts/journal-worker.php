<?php
/** Install outside document root. Run once/minute. Unknown remote writes never auto-retry. */
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
$site=getenv('ETHIOWARE_SITE_ROOT')?:dirname(__DIR__); require_once $site.'/api/lib/journal.php'; require_once $site.'/api/lib/pdf-stamp.php';
ew_config(); if (!ew_enabled('JOURNAL_PUBLISH_ENABLED')) exit(0);
function j_remote(string $method,string $url,string $token,$body=null,?string $file=null): array {
 $host=parse_url($url,PHP_URL_HOST);
 if (!in_array($host,['zenodo.org','sandbox.zenodo.org'],true)||parse_url($url,PHP_URL_SCHEME)!=='https'||parse_url($url,PHP_URL_USER)||parse_url($url,PHP_URL_PORT)) throw new RuntimeException('remote_url');
 $ch=curl_init($url); $headers=['Authorization: Bearer '.$token,'User-Agent: EthiowareJournal/1.0 (+https://ethioware.org/ethioware-journal; info@ethioware.org)'];
 $options=[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>90,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2];
 $handle=null;
 if ($file!==null) { $handle=fopen($file,'rb'); $options[CURLOPT_UPLOAD]=true; $options[CURLOPT_INFILE]=$handle; $options[CURLOPT_INFILESIZE]=filesize($file); $headers[]='Content-Type: application/octet-stream'; }
 elseif ($body!==null) { $headers[]='Content-Type: application/json'; $options[CURLOPT_POSTFIELDS]=json_encode($body,JSON_THROW_ON_ERROR); }
 $options[CURLOPT_HTTPHEADER]=$headers; curl_setopt_array($ch,$options); $raw=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); if ($handle) fclose($handle);
 if ($raw===false) throw new RuntimeException('remote_unconfirmed');
 if ($code<200||$code>=300) throw new RuntimeException('remote_http_'.$code);
 return json_decode($raw,true)?:[];
}
// Zenodo tidies the text it stores (ftfy): curly quotes, ligatures, full-width forms,
// entities and invisible characters. Tidy both sides the same way before comparing.
function j_text(string $s): string {
 if (class_exists('Normalizer')) $s=Normalizer::normalize($s,Normalizer::FORM_C)?:$s;
 if (!str_contains($s,'<')) $s=html_entity_decode($s,ENT_QUOTES|ENT_HTML5,'UTF-8');
 $s=preg_replace(['/[\x{02BC}\x{2018}-\x{201B}]/u','/[\x{201C}-\x{201F}]/u'],["'",'"'],$s);
 $s=strtr($s,['ﬀ'=>'ff','ﬁ'=>'fi','ﬂ'=>'fl','ﬃ'=>'ffi','ﬄ'=>'ffl','ﬅ'=>'ſt','ﬆ'=>'st','Ĳ'=>'IJ','ĳ'=>'ij']);
 $s=mb_convert_kana($s,'asKV','UTF-8');
 $s=preg_replace('/[\x{0000}-\x{0008}\x{000E}-\x{001F}\x{007F}\x{200B}\x{FEFF}]/u','',$s);
 return trim(preg_replace('/\s+/u',' ',$s));
}
// Zenodo stores personal names as "Family, Given" and may add the space itself.
function j_names(array $creators): array {
 return array_map(fn($n)=>implode(', ',array_filter(array_map('trim',explode(',',j_text((string)$n),2)),'strlen')),array_column($creators,'name'));
}
/**
 * The files to deposit, as filename => path. The manuscript is a copy with the DOI on every page,
 * kept beside the approved original as <file>.<record> for reconciliation and public downloads.
 * A PDF that cannot be stamped is published as approved, and the editor is told.
 */
function j_publication_files(mysqli $db,array $d,string $record,string $doi,int $version): array {
 $out=[];
 foreach ($d['files'] as $i=>$f) {
  $path=j_file_path($f['id']); if (!is_file($path)||!hash_equals($f['sha256'],hash_file('sha256',$path))) throw new RuntimeException('file_checksum');
  if ($i===0&&!is_file($path.'.'.$record)) {
   try {
    $stamped=JPdfStamp::stamp(file_get_contents($path),'https://doi.org/'.$doi.'  |  Ethioware Journal preprint, version '.$version);
    if (file_put_contents($path.'.tmp',$stamped)!==strlen($stamped)||!chmod($path.'.tmp',0600)||!rename($path.'.tmp',$path.'.'.$record)) throw new RuntimeException('stamp_write');
   } catch (Throwable $e) {
    if (is_file($path.'.tmp')) unlink($path.'.tmp');
    error_log('journal doi='.$doi.' published without the DOI on its pages: '.$e->getMessage());
    j_notify_editor($db,'The PDF for '.$doi.' could not be stamped with its DOI and is being published as approved.');
   }
  }
  $out[$f['filename']]=$i===0&&is_file($path.'.'.$record)?$path.'.'.$record:$path;
 }
 return $out;
}
function j_verify_deposit(array $remote,array $files,array $metadata): void {
 if (j_text($remote['metadata']['title']??'')!==j_text($metadata['title']) || ($remote['metadata']['notes']??'')!==$metadata['notes'] || ($remote['metadata']['license']??'')!==$metadata['license'] || j_names($remote['metadata']['creators']??[])!==j_names($metadata['creators'])) throw new RuntimeException('remote_metadata');
 $expected=array_map(fn($path)=>hash_file('md5',$path),$files);
 if (count($remote['files']??[])!==count($expected)) throw new RuntimeException('remote_file_count');
 // Zenodo's deposit API returns the bare MD5; other Zenodo APIs prefix it with "md5:".
 foreach ($remote['files'] as $f) if (($expected[$f['filename']??'']??null)!==preg_replace('/^md5:/','',(string)($f['checksum']??''))) throw new RuntimeException('remote_checksum');
}
function j_process_job(mysqli $db,array $job): void {
 $v=j_one($db,'SELECT * FROM journal_versions WHERE manuscript_id=? AND number=?',[$job['manuscript_id'],$job['version']]);
 if (!$v||!hash_equals($job['checksum'],$v['checksum'])||!hash_equals($v['checksum'],hash('sha256',$v['snapshot']))||!in_array($v['state'],['approved','sandbox_posted'],true)) throw new RuntimeException('snapshot_mismatch');
 $sandbox=$job['environment']==='sandbox'; $base=$sandbox?'https://sandbox.zenodo.org':'https://zenodo.org'; $token=ew_setting($sandbox?'JOURNAL_ZENODO_SANDBOX_TOKEN':'JOURNAL_ZENODO_PRODUCTION_TOKEN'); if (!$token) throw new RuntimeException('token_missing');
 $api=$base.'/api/deposit/depositions'; $d=json_decode($v['snapshot'],true); $marker='ethioware:'.$job['manuscript_id'].':v'.$job['version'].':'.$job['checksum'];
 $metadata=['upload_type'=>'publication','publication_type'=>'preprint','title'=>$d['title'],'description'=>nl2br(htmlspecialchars($d['abstract'],ENT_QUOTES,'UTF-8')),'creators'=>array_map(fn($a)=>['name'=>$a['name'],'affiliation'=>$a['affiliation']],$d['authors']),'access_right'=>'open','license'=>$d['license'],'keywords'=>array_values(array_filter(array_map('trim',explode(',',$d['keywords'])))),'notes'=>$marker,'related_identifiers'=>[['identifier'=>'https://ethioware.org/ethioware-journal/articles/'.$job['manuscript_id'].'/versions/'.$job['version'],'relation'=>'isAlternateIdentifier','scheme'=>'url']]];
 $remote=null;
 if ($job['draft_id']) {
  $remote=j_remote('GET',$api.'/'.$job['draft_id'],$token);
  if (($remote['metadata']['notes']??'')!==$marker) throw new RuntimeException('deposit_marker_mismatch');
 } else {
  // State was durably set to reconcile before this non-idempotent call.
  $previous=j_one($db,"SELECT record_id FROM journal_versions WHERE manuscript_id=? AND number<? AND state=? AND record_id IS NOT NULL ORDER BY number DESC LIMIT 1",[$job['manuscript_id'],$job['version'],$sandbox?'sandbox_posted':'posted']);
  if ($previous) {
   $old=j_remote('POST',$api.'/'.$previous['record_id'].'/actions/newversion',$token);
   $url=$old['links']['latest_draft']??''; if (!str_starts_with($url,$api.'/')) throw new RuntimeException('version_link');
   $remote=j_remote('GET',$url,$token);
  } else $remote=j_remote('POST',$api,$token,['metadata'=>$metadata]);
  $rid=(string)($remote['id']??''); if (!preg_match('/^[1-9][0-9]*$/D',$rid)) throw new RuntimeException('missing_deposit');
  ew_stmt($db,'UPDATE journal_jobs SET draft_id=? WHERE id=?',[$rid,$job['id']]); $job['draft_id']=$rid;
  // A fresh version inherits metadata and files: replace both before publishing.
  $remote=j_remote('PUT',$api.'/'.$rid,$token,['metadata'=>$metadata]);
 }
 $rid=(string)$job['draft_id'];
 // Zenodo mints <prefix>/zenodo.<record>, so the DOI is known before the files are sent.
 $doi=($sandbox?'10.5072':'10.5281').'/zenodo.'.$rid;
 // Checks the approved bytes locally before sending any file.
 $files=j_publication_files($db,$d,$rid,$doi,(int)$job['version']);
 if (!($remote['submitted']??false)) {
  foreach (($remote['files']??[]) as $f) { $fid=(string)($f['id']??''); if (!preg_match('/^[A-Za-z0-9-]+$/D',$fid)) throw new RuntimeException('file_id'); j_remote('DELETE',$api.'/'.$rid.'/files/'.$fid,$token); }
  $bucket=$remote['links']['bucket']??''; if (!str_starts_with($bucket,$base.'/api/files/')) throw new RuntimeException('bucket');
  foreach ($files as $name=>$path) j_remote('PUT',$bucket.'/'.rawurlencode($name),$token,null,$path);
  $remote=j_remote('GET',$api.'/'.$rid,$token);
  j_verify_deposit($remote,$files,$metadata);
  j_remote('POST',$api.'/'.$rid.'/actions/publish',$token);
  $remote=j_remote('GET',$api.'/'.$rid,$token);
 }
 j_verify_deposit($remote,$files,$metadata);
 if (!($remote['submitted']??false)||($remote['state']??'')!=='done') throw new RuntimeException('publication_unconfirmed');
 if (($remote['doi']??($remote['metadata']['doi']??''))!==$doi) throw new RuntimeException('doi_mismatch');
 j_tx($db,function()use($db,$job,$remote,$doi,$sandbox,$rid,$d,$v) {
  ew_stmt($db,'UPDATE journal_versions SET state=?,doi=?,concept_doi=?,record_id=?,posted_at=NOW() WHERE manuscript_id=? AND number=?',[$sandbox?'sandbox_posted':'posted',$doi,$remote['conceptdoi']??null,$rid,$job['manuscript_id'],$job['version']]);
  ew_stmt($db,"UPDATE journal_jobs SET state='done',last_error=NULL WHERE id=?",[$job['id']]);
  if ($sandbox) ew_stmt($db,"UPDATE journal_manuscripts SET state='posted' WHERE id=?",[$job['manuscript_id']]);
  if (!$sandbox) { ew_stmt($db,"UPDATE journal_manuscripts SET state='posted',public_version=?,posted_at=COALESCE(posted_at,NOW()) WHERE id=?",[$job['version'],$job['manuscript_id']]); $recipient=j_one($db,'SELECT corresponding_email FROM journal_versions WHERE manuscript_id=? AND number=?',[$job['manuscript_id'],$job['version']])['corresponding_email']; if ($recipient) j_notify($db,$recipient,'Your preprint is posted: https://ethioware.org/ethioware-journal/articles/'.$job['manuscript_id'].' DOI: https://doi.org/'.$doi); }
 });
}
$db=ew_db();
// Database advisory lock protects against overlapping cron invocations on multiple hosts.
if ((int)(j_one($db,"SELECT GET_LOCK('ethioware-journal-publisher',0) AS acquired")['acquired']??0)!==1) exit(0);
try {
 foreach (j_all($db,"SELECT * FROM journal_jobs WHERE state='pending' ORDER BY id LIMIT 5") as $job) {
  ew_stmt($db,"UPDATE journal_jobs SET state='reconcile',last_error='operation_in_progress' WHERE id=? AND state='pending'",[$job['id']]);
  try { j_process_job($db,$job); } catch (Throwable $e) { $safe=in_array($e->getMessage(),['snapshot_mismatch','token_missing','deposit_marker_mismatch','file_checksum','remote_checksum','remote_file_count','remote_metadata','publication_unconfirmed','doi_mismatch'],true)||preg_match('/^remote_http_[0-9]{3}$/D',$e->getMessage())?$e->getMessage():'remote_unconfirmed'; ew_stmt($db,"UPDATE journal_jobs SET last_error=? WHERE id=?",[$safe,$job['id']]); j_notify_editor($db,'Publication job '.$job['id'].' needs remote reconciliation.'); error_log('journal job='.$job['id'].' requires_reconciliation'); }
 }
} finally { ew_stmt($db,"SELECT RELEASE_LOCK('ethioware-journal-publisher')"); }
