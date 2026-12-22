<?php
declare(strict_types=1);

use Lms\App;
use Lms\Auth;
use Lms\Capstone;
use Lms\Certificates;
use Lms\Config;
use Lms\Db;
use Lms\Letters;
use Lms\ReleaseWeeks;
use Lms\Request;
use Lms\Response;
use Lms\Scores;
use Lms\Tests\Fixtures;
use Lms\Tests\T;

T::suite('Capstone, scores, certificates and letters over HTTP');

Config::set('LMS_ENV', 'local');
Config::set('LMS_BASE_URL', 'http://localhost:8080');
$tmp = sys_get_temp_dir() . '/lms-cert-http-' . bin2hex(random_bytes(4));
mkdir("$tmp/assets", 0777, true);
mkdir("$tmp/store", 0777, true);
Config::set('LMS_STORAGE', "$tmp/store");
Config::set('LMS_CERT_ASSETS', "$tmp/assets");
register_shutdown_function(static fn() => Fixtures::removeDir($tmp));

$at = static fn(string $s) => new DateTimeImmutable($s, new DateTimeZone('UTC'));
$v = Fixtures::database();
$cohort = Fixtures::cohort($v, ['medicine'], '2027-02-08', 'Http Cert Cohort');
$amy = Fixtures::learner($cohort, 'medicine', 'amy@example.org', 'h-amy');
$ben = Fixtures::learner($cohort, 'medicine', 'ben@example.org', 'h-ben');
$out = Fixtures::learner(Fixtures::cohort($v, ['medicine'], '2027-06-07', 'Http Cert Other'), 'medicine', 'out@example.org', 'h-out');
Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', ['Amy Alem', $amy['user']]);
Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', ['Ben Bekele', $ben['user']]);
Db::exec('UPDATE lms_enrollments SET certificate_name = ? WHERE id = ?', ['Amy Alem', $amy['enrolment']]);
Db::exec('UPDATE lms_enrollments SET certificate_name = ? WHERE id = ?', ['Ben Bekele', $ben['enrolment']]);
$edu = Fixtures::user('h-edu', 'edu@example.org', 'staff');
$lead = Fixtures::user('h-pl', 'pl@example.org', 'staff');
$ops = Fixtures::user('h-ops', 'ops@example.org', 'staff');
foreach ([[$edu, 'education_lead'], [$lead, 'program_lead'], [$ops, 'operations']] as [$u, $role]) {
    Db::insert('lms_staff_roles', ['user_id' => $u, 'role' => $role, 'granted_at' => Db::now()]);
}
Db::exec('UPDATE lms_enrollments SET onboarding_done_at = ? WHERE cohort_id = ?', [Db::now(), $cohort]);
Db::exec("UPDATE lms_cohorts SET status = 'graduation' WHERE id = ?", [$cohort]);
ReleaseWeeks::run($at('2027-03-22 00:00:00'));

$session = static function (int $userId): array {
    $s = Auth::createSession($userId, '203.0.113.9', 'test');
    return [$s['token'], $s['csrf']];
};
$get = static fn(string $path, string $token = '', array $q = []): Response => App::handle(new Request('GET', $path, $q, [], $token === '' ? [] : ['lms_session' => $token], [], '203.0.113.9'));
$post = static fn(string $path, array $form, string $token, string $csrf): Response => App::handle(new Request('POST', $path, [], $form + ['_csrf' => $csrf], ['lms_session' => $token], [], '203.0.113.9'));
[$at1, $ac] = $session($amy['user']);
[$bt, $bc] = $session($ben['user']);
[$xt] = $session($out['user']);
[$et, $ec] = $session($edu);
[$pt, $pc] = $session($lead);
[$ot] = $session($ops);

// ---- learner: capstone
T::eq(303, $get('/capstone')->status, 'signed-out visitors cannot open the capstone page');
$r = $get('/capstone', $at1);
T::eq(200, $r->status, 'a learner opens the capstone page');
T::ok(str_contains($r->body, 'name="slides_url"'), 'it has the submission form');
$r = $post('/capstone', ['title' => 'Malaria in Oromia', 'summary' => 'What we found.', 'slides_url' => 'http://insecure.example/x', 'english' => '1'], $at1, $ac);
T::ok(Db::val('SELECT COUNT(*) FROM lms_capstones WHERE enrollment_id = ?', [$amy['enrolment']]) == 0, 'a non-https slides link is refused');
$r = $post('/capstone', ['title' => 'Malaria in Oromia', 'summary' => 'What we found.', 'slides_url' => 'https://example.org/slides', 'english' => '1'], $at1, $ac);
T::eq(303, $r->status, 'a valid capstone is saved and the learner is sent back');
T::eq('Malaria in Oromia', Db::val('SELECT title FROM lms_capstones WHERE enrollment_id = ?', [$amy['enrolment']]), 'the capstone is stored');
Capstone::submit($ben['enrolment'], $ben['user'], 'Ben capstone', 'Summary.', 'https://example.org/b', true, $at('2027-03-24 10:00:00'));

// ---- staff: graduation page and attendance
T::eq(403, $get("/lead/cohorts/$cohort/graduation", $at1)->status, 'learners cannot open the graduation page');
T::eq(403, $get("/lead/cohorts/$cohort/graduation", $ot)->status, 'operations staff cannot either');
$r = $get("/lead/cohorts/$cohort/graduation", $pt);
T::eq(200, $r->status, 'the Program Lead opens the graduation page');
T::ok(str_contains($r->body, 'Malaria in Oromia') && str_contains($r->body, 'Ben capstone'), 'it lists the capstones');
$a = $post("/lead/cohorts/$cohort/graduation", ['seen' => [(string) $amy['enrolment'] => '1', (string) $ben['enrolment'] => '1'], 'present' => [(string) $amy['enrolment'] => '1', (string) $ben['enrolment'] => '1']], $pt, $pc);
T::eq(303, $a->status, 'attendance is saved');
T::eq([1, 1], [(int) Db::val('SELECT graduation_attended FROM lms_enrollments WHERE id = ?', [$amy['enrolment']]), (int) Db::val('SELECT graduation_attended FROM lms_enrollments WHERE id = ?', [$ben['enrolment']])], 'both are marked present');
$post("/lead/capstones/{$amy['enrolment']}/review", ['feedback' => 'Clear and well argued.'], $pt, $pc);
T::ok(str_contains($get('/capstone', $at1)->body, 'Clear and well argued.'), 'the learner sees the feedback');

// ---- scores
T::eq(403, $get("/lead/cohorts/$cohort/scores", $at1)->status, 'learners cannot open scores');
T::eq(200, $get("/lead/cohorts/$cohort/scores", $pt)->status, 'the Program Lead opens the scores page');
$post("/lead/cohorts/$cohort/scores/quiz", ['pct' => [(string) $amy['enrolment'] => '90', (string) $ben['enrolment'] => '70']], $pt, $pc);
T::eq(2, (int) Db::val('SELECT COUNT(*) FROM lms_quiz_scores WHERE enrollment_id IN (?, ?)', [$amy['enrolment'], $ben['enrolment']]), 'quiz results are saved');
$c = $post("/lead/cohorts/$cohort/scores/compute", ['kind' => 'final'], $pt, $pc);
T::eq(303, $c->status, 'a final run is computed');
$runId = (int) Db::val("SELECT MAX(id) FROM lms_score_runs WHERE cohort_id = ?", [$cohort]);
$page = $get("/lead/scores/$runId", $pt);
T::eq(200, $page->status, 'the run opens');
T::ok(str_contains($page->body, 'Amy Alem'), 'the run lists the learners');
T::ok(!str_contains($page->body, "/lead/scores/$runId/approve"), 'the Program Lead sees no approve button');
T::eq(403, $post("/lead/scores/$runId/approve", [], $pt, $pc)->status, 'and cannot approve');
T::ok(str_contains($get("/lead/scores/$runId", $et)->body, "/lead/scores/$runId/approve"), 'the Education Lead sees it');
$csv = $get("/lead/scores/$runId/csv", $pt);
T::eq(200, $csv->status, 'the CSV downloads');
T::ok(str_starts_with($csv->body, "\xEF\xBB\xBF"), 'with a BOM');
T::eq(404, $get('/lead/scores/999999', $pt)->status, 'an unknown run is not found');
T::eq(303, $post("/lead/scores/$runId/approve", [], $et, $ec)->status, 'the Education Lead approves');
T::ok(Db::val('SELECT approved_at FROM lms_score_runs WHERE id = ?', [$runId]) !== null, 'the run is approved');
$post("/lead/scores/$runId/publish", [], $et, $ec);
$prog = $get('/progress', $at1)->body;
T::ok(str_contains($prog, 'Your final result') && str_contains($prog, 'rank'), 'the learner sees their own result and rank');
T::ok(!str_contains($prog, 'Ben Bekele'), 'and nobody else');

// ---- certificates: staff
T::eq(403, $get('/lead/certificates', $at1)->status, 'learners cannot open the certificate console');
T::eq(403, $get('/lead/certificates', $ot)->status, 'nor can operations');
$page = $get('/lead/certificates', $pt, ['cohort' => (string) $cohort]);
T::eq(200, $page->status, 'the Program Lead opens the console');
T::ok(str_contains($page->body, 'Artwork missing'), 'missing artwork is flagged');
T::ok(!str_contains($page->body, 'Approve all drafts'), 'the Program Lead has no approve button');
$post('/lead/certificates/prepare', ['cohort' => (string) $cohort], $pt, $pc);
T::eq(2, (int) Db::val("SELECT COUNT(*) FROM lms_certificates c JOIN lms_enrollments e ON e.id = c.enrollment_id WHERE e.cohort_id = ? AND c.status = 'draft'", [$cohort]), 'two drafts are prepared');
T::eq(403, $post('/lead/certificates/approve', ['cohort' => (string) $cohort], $pt, $pc)->status, 'the Program Lead cannot approve');
$post('/lead/certificates/approve', ['cohort' => (string) $cohort], $et, $ec);
T::eq(0, (int) Db::val("SELECT COUNT(*) FROM lms_certificates c JOIN lms_enrollments e ON e.id = c.enrollment_id WHERE e.cohort_id = ? AND c.status IN ('approved','issued')", [$cohort]), 'nothing is approved while artwork is missing');
foreach (Certificates::requiredAssets((int) Db::val('SELECT track_id FROM lms_enrollments WHERE id = ?', [$amy['enrolment']])) as $f) {
    $im = imagecreatetruecolor(40, 40);
    imagefill($im, 0, 0, imagecolorallocate($im, 90, 110, 160));
    imagepng($im, "$tmp/assets/$f");
}
$post('/lead/certificates/prepare', ['cohort' => (string) $cohort], $pt, $pc);
$post('/lead/certificates/approve', ['cohort' => (string) $cohort], $et, $ec);
$codes = array_column(Db::all("SELECT c.code FROM lms_certificates c JOIN lms_enrollments e ON e.id = c.enrollment_id WHERE e.cohort_id = ? AND c.status = 'issued' ORDER BY c.code", [$cohort]), 'code');
T::eq(2, count($codes), 'with artwork in place, both certificates are approved and issued');
$code = (string) Db::val('SELECT code FROM lms_certificates WHERE enrollment_id = ?', [$amy['enrolment']]);
T::ok($get("/lead/certificates/$code/image", $pt)->status === 200, 'staff can preview a certificate picture');
T::eq(404, $get('/lead/certificates/XX123/image', $pt)->status, 'a malformed code is not found');

// ---- learner certificate
$cp = $get('/certificate', $at1);
T::eq(200, $cp->status, 'the learner opens their certificate page');
T::ok(str_contains($cp->body, $code) && str_contains($cp->body, 'Download PDF'), 'it shows the code and the download');
$pdf = $get('/certificate/file/pdf', $at1);
T::eq(200, $pdf->status, 'the PDF downloads');
T::ok(str_starts_with($pdf->body, '%PDF'), 'and is a PDF');
T::eq('image/webp', $get('/certificate/file/webp', $at1)->headers['Content-Type'] ?? '', 'the image downloads as WebP');
T::eq(404, $get('/certificate/file/exe', $at1)->status, 'other file kinds are refused');
T::eq(404, $get('/certificate/file/pdf', $xt)->status, 'a learner with no certificate gets nothing');

// ---- public verification
$vp = $get("/verify/$code");
T::eq(200, $vp->status, 'anyone can verify the code');
T::ok(str_contains($vp->body, 'Amy Alem') && str_contains($vp->body, 'Certificate verified'), 'the page names the holder');
T::ok(str_contains($vp->body, 'id="pdfcheck"') && str_contains($vp->body, hash('sha256', $pdf->body)), 'and carries the PDF hash for the in-browser check');
T::ok(!str_contains($vp->body, 'amy@example.org') && !str_contains($vp->body, 'Ben Bekele'), 'without anything else about anyone');
T::eq(200, $get("/verify/$code/image")->status, 'the picture is public for issued certificates');
$qr = $get('/verify/' . $code . '.png');
T::ok($qr->status === 200 && str_starts_with($qr->body, "\x89PNG"), 'the QR code is served as a PNG');
T::eq(404, $get('/verify/MB0101279999')->status, 'an unknown code is not found');
T::eq(404, $get('/verify/MB0101279999/image')->status, 'and has no picture');
T::eq(403, $post("/lead/certificates/$code/revoke", ['cohort' => (string) $cohort, 'reason' => 'x'], $pt, $pc)->status, 'the Program Lead cannot withdraw a certificate');
$post("/lead/certificates/$code/revoke", ['cohort' => (string) $cohort, 'reason' => 'Issued in error'], $et, $ec);
T::ok(str_contains($get("/verify/$code")->body, 'withdrawn'), 'a withdrawn certificate says so');
T::eq(404, $get("/verify/$code/image")->status, 'and its picture is no longer public');
T::eq(404, $get("/verify/$code.png")->status, 'nor its QR code');

// ---- letters
$req = Letters::request($amy['enrolment'], $amy['user'], 'BSc Medicine, AAU', 'Admissions', null, '');
T::eq(403, $get("/lead/letters/$req", $at1)->status, 'learners cannot open the letter editor');
T::eq(403, $get("/lead/letters/$req", $ot)->status, 'nor can operations');
T::eq(200, $get("/lead/letters/$req", $pt)->status, 'the Program Lead can open it');
$post("/lead/letters/$req/start", [], $pt, $pc);
$ed = $get("/lead/letters/$req", $pt)->body;
T::ok(str_contains($ed, 'Add a short, personal paragraph') && !str_contains($ed, 'Save and approve'), 'the draft starts with the prompt, and the Program Lead cannot approve');
T::eq(403, $post("/lead/letters/$req/approve", [], $pt, $pc)->status, 'approval by the Program Lead is refused');
T::ok(str_contains($get("/lead/letters/$req", $et)->body, 'Save and approve'), 'the Education Lead sees the approve button');
T::eq(404, $get("/letters/$req/pdf", $at1)->status, 'no PDF before approval');
$draft = preg_replace('/\[Add a short[^\]]*\]/', 'Amy led her team with calm and care.', Letters::get($req)['draft_md']);
$post("/lead/letters/$req/approve", ['draft' => $draft], $et, $ec);
T::eq('approved', Db::val('SELECT status FROM lms_recommendation_requests WHERE id = ?', [$req]), 'the Education Lead approves it');
$lp = $get("/letters/$req/pdf", $at1);
T::ok($lp->status === 200 && str_starts_with($lp->body, '%PDF'), 'the learner downloads the PDF');
T::eq(404, $get("/letters/$req/pdf", $bt)->status, 'another learner cannot');
T::ok(str_contains($get('/letters', $at1)->body, "/letters/$req/pdf"), 'the letters page links to it');
