<?php
require_once __DIR__.'/../api/lib/journal-public.php';
function expect(bool $condition,string $message): void { if (!$condition) { fwrite(STDERR,$message."\n"); exit(1); } }
$d=j_metadata(['title'=>'Test','authors'=>[['name'=>'Student','email'=>'student@example.org','affiliation'=>'School']],'corresponding_email'=>'student@example.org']);
expect(count(j_submit_errors($d,'student@example.org'))>=7,'Incomplete drafts must not submit');
$d=array_replace($d,['abstract'=>'Abstract','subject'=>'Computing','manuscript'=>str_repeat('a',32),'ethics'=>'None','conflicts'=>'None','license'=>'cc-by-4.0','originality'=>true,'authorship'=>true,'posting_authorization'=>true]);
expect(!j_submit_errors($d,'student@example.org'),'Complete metadata should validate');
expect(isset(j_submit_errors($d,'other@example.org')['authors']),'Submitter must be an author');
expect(!isset(j_public_snapshot($d)['authors'][0]['email']),'Author emails must stay private');
expect(!isset(j_public_snapshot($d)['corresponding_email']),'Corresponding email must stay private');
expect(j_checksum($d)!==j_checksum(array_replace($d,['abstract'=>'Changed'])),'Edits invalidate confirmations');
expect(!j_https_url('javascript:alert(1)')&&!j_https_url('https://user:pass@example.org')&&j_https_url('https://doi.org/10.1234/example'),'Publisher URLs require safe HTTPS');
$p=['id'=>str_repeat('b',24),'number'=>2,'doi'=>'10.5281/zenodo.123','version_posted_at'=>'2026-11-22 00:00:00'];
expect(str_contains(j_bibtex($p,$d),'Version 2')&&str_contains(j_ris($p,$d),'10.5281/zenodo.123'),'Citations must bind version and DOI');
// The DOI stamp reads modern PDFs too: compressed object streams and a cross-reference stream.
require_once __DIR__.'/../api/lib/pdf-stamp.php';
$objects=['<< /Type /Catalog /Pages 2 0 R >>','<< /Type /Pages /Kids [3 0 R] /Count 1 /MediaBox [0 0 612 792] >>','<< /Type /Page /Parent 2 0 R >>'];
$head=''; $body=''; foreach ($objects as $i=>$o) { $head.=($i+1).' '.strlen($body).' '; $body.=$o."\n"; }
$packed=gzcompress($head.$body); $pdf="%PDF-1.5\n"; $at=strlen($pdf);
$pdf.="4 0 obj\n<< /Type /ObjStm /N 3 /First ".strlen($head)." /Filter /FlateDecode /Length ".strlen($packed)." >>\nstream\n".$packed."\nendstream\nendobj\n";
$start=strlen($pdf); $rows=pack('CNn',0,0,0).pack('CNn',2,4,0).pack('CNn',2,4,1).pack('CNn',2,4,2).pack('CNn',1,$at,0).pack('CNn',1,$start,0);
$pdf.="5 0 obj\n<< /Type /XRef /Size 6 /W [1 4 2] /Root 1 0 R /Length ".strlen($rows)." >>\nstream\n".$rows."\nendstream\nendobj\nstartxref\n$start\n%%EOF\n";
$stamped=JPdfStamp::stamp($pdf,'https://doi.org/10.5281/zenodo.123');
expect(str_starts_with($stamped,$pdf)&&str_contains($stamped,'(https://doi.org/10.5281/zenodo.123) Tj')&&$stamped===JPdfStamp::stamp($pdf,'https://doi.org/10.5281/zenodo.123'),'The DOI stamp must append to the original and repeat exactly');
expect(str_contains(JPdfStamp::stamp($stamped,'again'),'(again) Tj'),'A stamped PDF must still be readable');
foreach (["not a pdf","%PDF-1.4\nbroken"] as $bad) { try { JPdfStamp::stamp($bad,'x'); expect(false,'Unreadable files must be refused'); } catch (RuntimeException $e) {} }
echo "Journal metadata, eligibility, privacy and citation checks passed\n";
