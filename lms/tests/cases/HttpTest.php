<?php
declare(strict_types=1);

use Lms\App;
use Lms\Auth;
use Lms\Config;
use Lms\Db;
use Lms\Faq;
use Lms\ReleaseWeeks;
use Lms\Request;
use Lms\Response;
use Lms\Tests\Fixtures;
use Lms\Tests\T;

T::suite('HTTP: guards, learner flow, staff console');

Config::set('LMS_ENV', 'local');
Config::set('LMS_BASE_URL', 'http://localhost:8080');
$v = Fixtures::database();
$utc = new DateTimeZone('UTC');
// A cohort that began last Monday, so Weeks 1 and 2 are open "now" whatever day the tests run.
$start = (new DateTimeImmutable('monday this week', $utc))->modify('-7 days')->format('Y-m-d');
$cohort = Fixtures::cohort($v, ['medicine'], $start, 'Http Cohort');
ReleaseWeeks::run();
$learner = Fixtures::learner($cohort, 'medicine', 'lena@example.org', 'lena');
$other = Fixtures::learner($cohort, 'medicine', 'omar@example.org', 'omar');
Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', ['Lena Tester', $learner['user']]);

/** @return array{0:string,1:string} token and csrf of a fresh session */
$session = static function (int $userId): array {
    $s = Auth::createSession($userId, '203.0.113.9', 'test');
    return [$s['token'], $s['csrf']];
};
$get = static function (string $path, ?string $token = null, array $query = [], array $cookies = []) use ($utc): Response {
    $c = $cookies + ($token ? ['lms_session' => $token] : []);
    return App::handle(new Request('GET', $path, $query, [], $c, [], '203.0.113.9'));
};
$post = static function (string $path, array $form, ?string $token = null, ?string $csrf = null, array $cookies = []): Response {
    $c = $cookies + ($token ? ['lms_session' => $token] : []);
    if ($csrf !== null) {
        $form['_csrf'] = $csrf;
    }
    return App::handle(new Request('POST', $path, [], $form, $c, [], '203.0.113.9'));
};
$postJson = static function (string $path, array $data, string $token, string $csrf): Response {
    return App::handle(new Request('POST', $path, [], [], ['lms_session' => $token],
        ['content-type' => 'application/json', 'accept' => 'application/json', 'x-csrf-token' => $csrf], '203.0.113.9', (string) json_encode($data)));
};
$cookieVal = static function (Response $r, string $name): string {
    foreach ($r->cookies as $line) {
        if (str_starts_with($line, $name . '=')) {
            return explode(';', substr($line, strlen($name) + 1))[0];
        }
    }
    return '';
};
$flashOf = static fn(Response $r): array => $cookieVal($r, 'lms_flash') !== '' ? ['lms_flash' => $cookieVal($r, 'lms_flash')] : [];

// ---- public pages and sign-in guards
$r = $get('/');
T::eq(200, $r->status, 'home page renders');
T::ok(str_contains($r->body, 'Medicine'), 'home lists the published courses');
T::ok(str_contains($r->headers['Content-Security-Policy'] ?? '', "default-src 'self'") && ($r->headers['X-Frame-Options'] ?? '') === 'DENY', 'security headers are set');
T::ok(!str_contains($r->body, 'style="'), 'no inline styles anywhere (the CSP forbids them)');

$r = $get('/courses/medicine');
T::ok($r->status === 200 && str_contains($r->body, 'Week 1') && str_contains($r->body, 'core hours'), 'course page shows the weekly plan with core hours');
$approvedAt = Db::val('SELECT approved_at FROM lms_curriculum_versions WHERE id = ?', [$v]);
Db::exec('UPDATE lms_curriculum_versions SET approved_at = NULL WHERE id = ?', [$v]);
$r = $get('/courses/medicine');
T::ok($r->status === 200 && !str_contains($r->body, 'core hours') && str_contains($r->body, 'once it is approved'), 'course page keeps a draft weekly plan private');
Db::exec('UPDATE lms_curriculum_versions SET approved_at = ? WHERE id = ?', [$approvedAt, $v]);
T::eq(404, $get('/courses/astrology')->status, 'unknown course is a 404');
T::eq(404, $get('/nothing-here')->status, 'unknown path is a 404');

$r = $get('/dashboard');
T::ok($r->status === 303 && $r->headers['Location'] === '/signin', 'dashboard sends signed-out visitors to sign in');
$r = $get('/lead');
T::ok($r->status === 303 && $r->headers['Location'] === '/staff/signin', 'the console sends signed-out visitors to staff sign in');
$r = $post('/auth/session', ['token' => 'x']);
T::eq(503, $r->status, 'sign-in exchange reports "not available" when Clerk is not configured');
$r = App::handle(new Request('POST', '/auth/session', [], [], [], ['origin' => 'https://evil.example'], '203.0.113.9'));
T::eq(403, $r->status, 'sign-in exchange rejects a foreign Origin');
$r = $get('/signin');
T::ok($r->status === 200 && str_contains($r->body, 'not set up on this server'), 'sign-in page explains missing configuration instead of breaking');

// ---- help centre
$r = $get('/help');
T::ok($r->status === 200 && str_contains($r->body, 'Help centre'), 'help centre renders');
$q = (string) Db::val("SELECT question FROM lms_faq_entries WHERE slug = 'weekly-deadline'");
T::ok(str_contains($r->body, e($q)), 'help centre lists the deadline question');
$r = $get('/help', null, ['q' => '<script>alert(1)</script>']);
T::ok(!str_contains($r->body, '<script>alert') && str_contains($r->body, '&lt;script&gt;'), 'search text is escaped when echoed');
T::eq(200, $get('/help/weekly-deadline')->status, 'a single answer has its own link');
T::eq(404, $get('/help/not-a-slug')->status, 'unknown answer is a 404');

// ---- certificate verification
$mk = static function (string $code, string $status) use ($v): void {
    Db::insert('lms_certificates', [
        'code' => $code, 'source' => 'legacy_import', 'track_id' => (int) Db::val("SELECT id FROM lms_tracks WHERE slug = 'medicine'"),
        'name_on_certificate' => 'Abebe Kebede', 'training_start' => '2027-02-08', 'training_end' => '2027-04-03', 'issued_on' => '2027-04-08',
        'seq' => 1, 'status' => $status, 'revoked_at' => $status === 'revoked' ? Db::now() : null,
    ]);
};
$mk('MB0804271', 'issued');
$mk('MB0804272', 'revoked');
$mk('MB0804273', 'draft');
$r = $get('/verify/MB0804271');
T::ok($r->status === 200 && str_contains($r->body, 'Certificate verified') && str_contains($r->body, 'Abebe Kebede') && str_contains($r->body, 'Medicine'), 'an issued certificate verifies and shows only name, track and dates');
T::eq(1, (int) Db::val("SELECT verify_count FROM lms_certificates WHERE code = 'MB0804271'"), 'the check is counted');
T::ok(($r->headers['X-Robots-Tag'] ?? '') === 'noindex', 'verification pages are not indexed');
T::ok(str_contains($get('/verify/mb0804271')->body, 'Certificate verified'), 'codes are case-insensitive');
T::ok(str_contains($get('/verify/MB0804272')->body, 'withdrawn'), 'a revoked certificate says so');
$r = $get('/verify/MB0804273');
T::ok($r->status === 404 && str_contains($r->body, 'could not find'), 'a draft certificate is treated as not found, never revealed');
T::eq(404, $get('/verify/%27%20OR%201%3D1')->status, 'a malformed code is not found');

// ---- learner flow
[$tok, $csrf] = $session($learner['user']);
$r = $get('/dashboard', $tok);
T::ok($r->status === 303 && $r->headers['Location'] === '/onboarding', 'a new learner is taken to onboarding first');
$r = $get('/onboarding', $tok);
T::ok($r->status === 200 && str_contains($r->body, 'Join your Khan Academy class'), 'onboarding renders');
// Browsers drop a <form> opened inside another one, which once left "Start learning" outside any form.
preg_match_all('#<form\b|</form>#', $r->body, $tags);
$depth = 0;
$deepest = 0;
foreach ($tags[0] as $t) {
    $depth += $t === '</form>' ? -1 : 1;
    $deepest = max($deepest, $depth);
}
T::ok($deepest === 1 && str_contains($r->body, 'form="onboard" type="submit"'), 'the onboarding form is not broken by the help blocks');
$r = $post('/onboarding', ['ack' => '1'], $tok);
T::eq(419, $r->status, 'a POST without the CSRF token is refused');
$r = $post('/onboarding', ['ka_display_name' => 'Lena T', 'ka_joined' => '1'], $tok, $csrf);
T::ok($r->status === 303 && $r->headers['Location'] === '/dashboard', 'a rule failure redirects back (to the fallback when the form names no page)');
$hop = $get('/dashboard', $tok, [], $flashOf($r)); // dashboard bounces to onboarding: the message must survive the extra hop
T::ok($hop->status === 303 && str_contains($get('/onboarding', $tok, [], $flashOf($hop))->body, 'programme rules'), 'a message survives a redirect chain and is shown once the page renders');
$r = $post('/onboarding', ['ka_display_name' => 'Lena T', 'ka_joined' => '1', 'return' => '/onboarding'], $tok, $csrf);
T::ok($r->headers['Location'] === '/onboarding' && str_contains($get('/onboarding', $tok, [], $flashOf($r))->body, 'programme rules'), 'a failed onboarding returns to the form with the reason');
$r = $post('/onboarding', ['ack' => '1', 'ka_display_name' => 'Lena T', 'ka_joined' => '1', 'return' => '//evil.example'], $tok, $csrf);
T::ok($r->status === 303 && $r->headers['Location'] === '/dashboard', 'onboarding completes');
T::ok(Db::val('SELECT onboarding_done_at FROM lms_enrollments WHERE id = ?', [$learner['enrolment']]) !== null, 'onboarding is stored');
$r = $post('/onboarding', ['ka_display_name' => 'x', 'return' => '//evil.example'], $tok, $csrf);
T::ok(!str_contains((string) ($r->headers['Location'] ?? ''), 'evil'), 'a form can never redirect off-site');

$r = $get('/dashboard', $tok);
T::ok($r->status === 200 && str_contains($r->body, 'Week 2') && str_contains($r->body, 'Give me more time') && str_contains($r->body, 'Hello, Lena'), 'dashboard shows this week and the one-tap extension');
$dq = Faq::forSlot('dashboard.this_week', ['week' => 2]);
T::ok($dq !== [] && str_contains($r->body, e($dq[0]['question'])), 'FAQ answers sit on the dashboard where the question arises');
T::ok(str_contains($get('/week/2', $tok)->body, 'Required'), 'the week page lists required items');
$r = $get('/week/8', $tok);
T::ok($r->status === 200 && str_contains($r->body, 'opens on'), 'an unreleased week says when it opens');
T::eq(404, $get('/week/9', $tok)->status, 'weeks beyond 8 do not exist');
T::ok(str_contains($get('/progress', $tok)->body, 'Your name on the certificate'), 'progress page offers certificate name confirmation');

// authorisation boundaries
T::eq(403, $get('/lead/cohorts', $tok)->status, 'a learner cannot open the console');
T::eq(403, $post('/lead/tasks/1/done', [], $tok, $csrf)->status, 'a learner cannot POST to the console');
[$otok] = $session($other['user']);
T::ok(!str_contains($get('/dashboard', $tok)->body, 'omar@example.org'), 'a learner never sees another learner');

// ---- one-tap extension
$before = (string) Db::val('SELECT MIN(p.due_at) FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id WHERE p.enrollment_id = ? AND i.week_no = 2', [$learner['enrolment']]);
$r = $postJson('/api/extension/self', ['week' => 2], $tok, $csrf);
$j = json_decode($r->body, true);
T::ok($r->status === 200 && ($j['ok'] ?? false) === true && isset($j['new_due_text']), 'the button works over JSON and returns the new due date');
$after = (string) Db::val('SELECT MIN(p.due_at) FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id WHERE p.enrollment_id = ? AND i.week_no = 2', [$learner['enrolment']]);
T::ok($after > $before, 'the learner\'s own deadline moved');
$r = $postJson('/api/extension/self', ['week' => 2], $tok, $csrf);
$j = json_decode($r->body, true);
T::ok($r->status === 422 && ($j['reason'] ?? '') === 'already_used', 'a second tap is refused with a clear reason');
$r = $post('/extension/self', ['week' => 1], $tok, $csrf);
T::ok($r->status === 303 && str_contains($flashOf($r)['lms_flash'] ?? '', '.'), 'the plain form path reports the refusal as a flash message');
T::ok(str_contains($get('/week/2', $tok)->body, 'used your one-tap extension'), 'the week page now offers "ask for more time" instead');
T::ok(!str_contains($get('/week/2', $otok)->body, 'used your one-tap extension'), 'another learner still has theirs');

// ---- asking for more, and the staff decision
$r = $post('/extension/request', ['week' => 2, 'days' => 3, 'reason' => 'Exams at school this week', 'return' => '/dashboard'], $tok, $csrf);
T::ok($r->status === 303, 'a further request is accepted after the button was used');
$staffId = Fixtures::user('lead-1', 'lead@example.org', 'staff');
Db::insert('lms_staff_roles', ['user_id' => $staffId, 'role' => 'program_lead', 'granted_at' => Db::now()]);
[$stok, $scsrf] = $session($staffId);
$r = $get('/lead', $stok);
T::ok($r->status === 200 && str_contains($r->body, 'extension requests waiting'), 'Today page renders for the Program Lead');
$r = $get('/lead/extensions', $stok);
T::ok($r->status === 200 && str_contains($r->body, 'Exams at school this week') && str_contains($r->body, 'lena@example.org'), 'the request is in the queue');
$reqId = (int) Db::val("SELECT id FROM lms_extension_requests WHERE status = 'pending'");
$r = $post("/lead/extensions/$reqId/decide", ['decision' => 'approve', 'days' => 3], $stok, $scsrf);
T::ok($r->status === 303 && Db::val('SELECT status FROM lms_extension_requests WHERE id = ?', [$reqId]) === 'approved', 'the Program Lead approves it');
$r = $get('/lead/cohorts/' . $cohort, $stok);
T::ok($r->status === 200 && str_contains($r->body, 'Roster') && str_contains($r->body, 'Give another'), 'cohort page shows the roster and the "give another" control');
$r = $get('/lead/cohorts/' . $cohort . '/khan', $stok);
T::ok($r->status === 200 && str_contains($r->body, 'Khan Academy setup sheet') && str_contains($r->body, 'Unit mission'), 'Khan setup sheet renders');

// ---- Khan import screens
$eduId = Fixtures::user('edu-1', 'edu@example.org', 'staff');
Db::insert('lms_staff_roles', ['user_id' => $eduId, 'role' => 'education_lead', 'granted_at' => Db::now()]);
[$etok, $ecsrf] = $session($eduId);
$kaCsv = "Student name,Percent completed,Unit Mission: Online data security\n,,Due " . (new DateTimeImmutable($start . ' +6 days', $utc))->format('Y-m-d') . "\nOmar Fake,40,Completed\nLena Tester,10,35\n";
Db::exec('UPDATE lms_enrollments SET ka_display_name = ? WHERE id = ?', ['Lena Tester', $learner['enrolment']]);
Db::exec("UPDATE lms_cohorts SET status = 'running' WHERE id = ?", [$cohort]);
$r = $get("/lead/cohorts/$cohort/khan/import", $stok);
T::ok($r->status === 200 && str_contains($r->body, 'Upload and preview') && str_contains($r->body, 'enctype="multipart/form-data"'), 'the import page offers an upload form');
$upload = static fn(string $path, array $form, string $csv, string $t, string $c): Response => App::handle(new Request(
    'POST', $path, [], $form + ['_csrf' => $c], ['lms_session' => $t], [], '203.0.113.9', '', ['report' => ['error' => UPLOAD_ERR_OK, 'content' => $csv, 'name' => 'report.csv']]));
$trackId = (int) Db::val("SELECT id FROM lms_tracks WHERE slug = 'medicine'");
T::eq(403, $upload("/lead/cohorts/$cohort/khan/import", ['track_id' => $trackId], $kaCsv, $etok, $ecsrf)->status, 'the Education Lead cannot upload Khan reports');
$r = $upload("/lead/cohorts/$cohort/khan/import", ['track_id' => $trackId], '', $stok, $scsrf);
T::ok($r->status === 303 && $flashOf($r) !== [], 'an empty upload is explained, not crashed');
$r = $upload("/lead/cohorts/$cohort/khan/import", ['track_id' => $trackId], "not,a,khan,file\n1,2,3\n", $stok, $scsrf);
T::ok($r->status === 303 && $flashOf($r) !== [] && Db::val('SELECT COUNT(*) FROM lms_ka_imports') == 0, 'a file that is not a Khan report is refused');
$r = $upload("/lead/cohorts/$cohort/khan/import", ['track_id' => $trackId], $kaCsv, $stok, $scsrf);
$impId = (int) Db::val('SELECT MAX(id) FROM lms_ka_imports');
T::ok($r->status === 303 && $r->headers['Location'] === "/lead/khan-imports/$impId", 'a good report goes to the preview');
$r = $get("/lead/khan-imports/$impId", $stok);
T::ok($r->status === 200 && str_contains($r->body, 'Lena Tester') && str_contains($r->body, 'Omar Fake') && str_contains($r->body, 'Apply to learner progress'), 'the preview lists the names and the Apply button');
T::eq(0, (int) Db::val('SELECT COUNT(*) FROM lms_ka_snapshots'), 'previewing changes nothing');
$r = $get("/lead/khan-imports/$impId", $etok);
T::ok($r->status === 200 && !str_contains($r->body, 'Apply to learner progress'), 'staff who cannot import see the preview without an Apply button');
T::eq(403, $post("/lead/khan-imports/$impId/apply", [], $etok, $ecsrf)->status, 'and cannot apply it');
$r = $post("/lead/khan-imports/$impId/apply", ['student' => [0 => (string) $other['enrolment']]], $stok, $scsrf);
T::ok($r->status === 303 && Db::val('SELECT status FROM lms_ka_imports WHERE id = ?', [$impId]) === 'applied', 'the Program Lead applies the import and confirms a name');
$r = $get('/lead/cohorts/' . $cohort, $stok);
T::ok($r->status === 200 && str_contains($r->body, 'Khan score') && str_contains($r->body, '% of top'), 'the roster shows Khan scores');
$r = $get('/progress', $tok);
T::ok(str_contains($r->body, 'Your Khan Academy score') && str_contains($r->body, 'of the top score'), 'the learner sees their own Khan score');
$r = $get('/week/1', $tok);
T::ok(str_contains($r->body, 'Khan progress last updated'), 'the week page says when Khan progress was last updated');
T::eq(303, $post("/lead/khan-imports/$impId/apply", [], $stok, $scsrf)->status, 'applying twice is handled gently');
T::ok($flashOf($post("/lead/khan-imports/$impId/apply", [], $stok, $scsrf)) !== [], 'with an explanation');

// ---- role separation inside staff
$opsId = Fixtures::user('ops-1', 'ops@example.org', 'staff');
Db::insert('lms_staff_roles', ['user_id' => $opsId, 'role' => 'operations', 'granted_at' => Db::now()]);
[$optok, $opcsrf] = $session($opsId);
T::eq(403, $post('/lead/cohorts/' . $cohort . '/status', ['status' => 'graduation'], $optok, $opcsrf)->status, 'Operations cannot change a cohort\'s status');
T::eq(200, $get('/lead', $optok)->status, 'Operations can open the console home');
T::eq(403, $get('/lead/letters', $optok)->status, 'Operations cannot open the letters queue');
$r = $post('/lead/payments', ['name' => 'Newcomer', 'email' => 'new@example.org', 'tracks' => ['medicine'], 'amount' => '100', 'transaction_ref' => 'TX1'], $optok, $opcsrf);
T::ok($r->status === 303 && (int) Db::val("SELECT COUNT(*) FROM lms_payments WHERE learner_email = 'new@example.org'") === 1, 'Operations records a payment');
$pid = (int) Db::val("SELECT id FROM lms_payments WHERE learner_email = 'new@example.org'");
$r = $post('/lead/cohorts/' . $cohort . '/enrol', ['track' => 'medicine', 'payment_id' => $pid], $stok, $scsrf);
T::ok($r->status === 303 && (int) Db::val("SELECT COUNT(*) FROM lms_enrollments WHERE invite_email = 'new@example.org'") === 0, 'no seat from an unverified payment, even through the web form');
T::ok($flashOf($r) !== [], 'the refusal is explained to the staff member');
$r = $post("/lead/payments/$pid/verify", [], $stok, $scsrf);
T::eq(403, $r->status, 'the Program Lead cannot verify payments (separation of duties)');
$r = $post("/lead/payments/$pid/verify", [], $optok, $opcsrf);
T::ok($r->status === 303 && Db::val('SELECT status FROM lms_payments WHERE id = ?', [$pid]) === 'verified', 'Operations verifies the payment');
$r = $post('/lead/cohorts/' . $cohort . '/enrol', ['track' => 'medicine', 'payment_id' => $pid], $stok, $scsrf);
T::ok($r->status === 303 && (int) Db::val("SELECT COUNT(*) FROM lms_enrollments WHERE invite_email = 'new@example.org'") === 1, 'after verification the Program Lead can enrol');

// ---- cohort-wide extension through the web form
$weekDue = (string) Db::val('SELECT due_at FROM lms_cohort_weeks WHERE cohort_id = ? AND week_no = 2', [$cohort]);
$newDay = Lms\Calendar::fromDb($weekDue)->setTimezone(Lms\Calendar::eat())->modify('+4 days')->format('Y-m-d');
$r = $post('/lead/cohorts/' . $cohort . '/cohort-extension', ['week' => 2, 'track_id' => 0, 'new_due_date' => $newDay, 'reason' => 'Holiday'], $stok, $scsrf);
T::ok($r->status === 303 && (int) Db::val('SELECT COUNT(*) FROM lms_cohort_extensions WHERE cohort_id = ?', [$cohort]) === 1, 'a cohort-wide extension is recorded');
$r = $post('/lead/cohorts/' . $cohort . '/cohort-extension', ['week' => 2, 'new_due_date' => '2020-01-01'], $stok, $scsrf);
T::ok((int) Db::val('SELECT COUNT(*) FROM lms_cohort_extensions WHERE cohort_id = ?', [$cohort]) === 1, 'a cohort-wide extension can never shorten a deadline');

// ---- letters and certificate name
$r = $post('/letters', ['purpose' => 'BSc Medicine, AAU', 'addressee' => 'Admissions', 'needed_by' => '', 'notes' => ''], $tok, $csrf);
T::ok($r->status === 303 && (int) Db::val('SELECT COUNT(*) FROM lms_recommendation_requests WHERE enrollment_id = ?', [$learner['enrolment']]) === 1, 'a recommendation letter can be requested any time');
T::eq(200, $get('/lead/letters', $stok)->status, 'the Program Lead can open the letters queue and draft (approval stays with the Education Lead)');
$r = $get('/lead/letters', $etok);
T::ok($r->status === 200 && str_contains($r->body, 'BSc Medicine, AAU'), 'the Education Lead sees the request');
$r = $post('/certificate-name', ['name' => '<b>Lena</b>', 'confirm' => '1'], $tok, $csrf);
T::ok(Db::val('SELECT certificate_name_confirmed_at FROM lms_enrollments WHERE id = ?', [$learner['enrolment']]) === null, 'markup in a certificate name is rejected');
$r = $post('/certificate-name', ['name' => "Lena  O'Brien-Tester", 'confirm' => '1', 'return' => '/progress'], $tok, $csrf);
T::eq("Lena O'Brien-Tester", Db::val('SELECT certificate_name FROM lms_enrollments WHERE id = ?', [$learner['enrolment']]), 'a valid name is saved with tidy spacing');

// ---- sign out
$r = $post('/logout', [], $tok, $csrf);
T::ok($r->status === 303 && str_contains($cookieVal($r, 'lms_session') . implode('|', $r->cookies), 'Max-Age=0'), 'sign out clears the cookie');
T::eq(303, $get('/dashboard', $tok)->status, 'the old session no longer works');
T::eq(200, $get('/verify/MB0804271')->status, 'public pages keep working after sign out');

// ---- the real sign-in page (Clerk itself cannot be reached from tests)
Config::set('LMS_CLERK_PUBLISHABLE_KEY', 'pk_test_' . base64_encode('clerk.example.com$'));
$r = $get('/signin');
T::ok(str_contains($r->body, 'data-src="https://clerk.example.com/npm/@clerk/clerk-js@6.50.1/dist/clerk.browser.js"'), 'sign-in configures the supported Clerk browser SDK');
T::ok(str_contains($r->body, 'data-ui="https://clerk.example.com/npm/@clerk/ui@1.47.2/dist/ui.browser.js"'), 'the sign-in page names the Clerk UI bundle that clerk-js 6 needs');
$csp = $r->headers['Content-Security-Policy'] ?? '';
T::ok(preg_match('/script-src [^;]*https:\/\/clerk\.example\.com [^;]*https:\/\/challenges\.cloudflare\.com/', $csp) === 1, 'its security rules allow Clerk and its bot check');
$r = $post('/logout', [], $stok, $scsrf);
T::eq('/staff/signin?out=1', $r->headers['Location'] ?? '', 'staff are signed out of the staff sign-in, not the learner one');

Config::reset();
