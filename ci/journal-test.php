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
echo "Journal metadata, eligibility, privacy and citation checks passed\n";
