<?php
require_once __DIR__.'/../lib/journal-public.php'; ew_request(['GET']); $db=j_public_db();
$id=ew_text($_GET,'article',24); $n=(int)($_GET['version']??0); $p=$db?j_article($db,$id,$n):null;
if (!$p) ew_fail(404,'missing','Posted preprint not found.'); $d=json_decode($p['snapshot'],true); $wanted=ew_text($_GET,'file',32); $f=null;
foreach ($d['files'] as $candidate) if ($wanted===''||$candidate['id']===$wanted) { $f=$candidate; break; }
if (!$f) ew_fail(404,'missing','File not found.'); $path=j_file_path($f['id']);
if (!is_file($path)||!hash_equals($f['sha256'],hash_file('sha256',$path))) ew_fail(503,'file_unavailable','The preprint is temporarily unavailable. Use the Zenodo record link.');
// Serve the copy that carries the DOI, the same bytes that were deposited.
$record=(string)$p['record_id']; if (preg_match('/^[1-9][0-9]*$/D',$record)&&is_file($path.'.'.$record)) $path.='.'.$record;
header('Content-Type: '.$f['mime']); header('Content-Disposition: attachment; filename="'.$f['filename'].'"'); header('Content-Length: '.filesize($path)); header('Cache-Control: public, max-age=300'); readfile($path);
