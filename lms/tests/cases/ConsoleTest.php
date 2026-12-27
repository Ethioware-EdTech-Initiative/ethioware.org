<?php
declare(strict_types=1);

use Lms\App;
use Lms\Auth;
use Lms\Config;
use Lms\Db;
use Lms\Engagement;
use Lms\Push;
use Lms\ReleaseWeeks;
use Lms\Reminders;
use Lms\Request;
use Lms\Response;
use Lms\Settings;
use Lms\Tests\Fixtures;
use Lms\Tests\T;

T::suite('Help inbox, account pages, staff console, administration, intake and push');

$tmp = sys_get_temp_dir() . '/lms-console-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
register_shutdown_function(static fn() => Fixtures::removeDir($tmp));
Config::set('LMS_ENV', 'local');
Config::set('LMS_BASE_URL', 'http://localhost:8080');
Config::set('LMS_STORAGE', $tmp);
Config::set('LMS_CERT_ASSETS', "$tmp/assets");

$v = Fixtures::database();
$utc = new DateTimeZone('UTC');
$monday = new DateTimeImmutable('monday this week', $utc);
$cohort = Fixtures::cohort($v, ['medicine'], $monday->modify('-21 days')->format('Y-m-d'), 'Console Cohort');
ReleaseWeeks::run();
$later = \Lms\Cohorts::create('Later Cohort', $v, $monday->modify('+70 days')->format('Y-m-d'), ['medicine']);
$amy = Fixtures::learner($cohort, 'medicine', 'amy@example.org', 'c-amy');
$ben = Fixtures::learner($cohort, 'medicine', 'ben@example.org', 'c-ben');
ReleaseWeeks::run();
Db::exec('UPDATE lms_enrollments SET onboarding_done_at = ? WHERE id = ?', [Db::now(), $amy['enrolment']]);

$staff = static function (string $subject, string $role): int {
    $id = Fixtures::user($subject, "$subject@example.org", 'staff');
    Db::insert('lms_staff_roles', ['user_id' => $id, 'role' => $role, 'granted_at' => Db::now()]);
    return $id;
};
$lead = $staff('c-lead', 'program_lead');
$edu = $staff('c-edu', 'education_lead');
$ops = $staff('c-ops', 'operations');
$admin = $staff('c-admin', 'admin');

$sess = [];
$as = static function (int $uid) use (&$sess): array {
    return $sess[$uid] ??= Auth::createSession($uid, '203.0.113.5', 'test');
};
$get = static function (string $path, ?int $uid = null, array $query = []) use ($as): Response {
    return App::handle(new Request('GET', $path, $query, [], $uid ? ['lms_session' => $as($uid)['token']] : [], [], '203.0.113.5'));
};
$post = static function (string $path, int $uid, array $form = [], array $files = []) use ($as): Response {
    return App::handle(new Request('POST', $path, [], $form + ['_csrf' => $as($uid)['csrf']], ['lms_session' => $as($uid)['token']], [], '203.0.113.5', '', $files));
};
$file = static fn(string $name, string $content): array => ['name' => $name, 'error' => UPLOAD_ERR_OK, 'content' => $content, 'size' => strlen($content)];
$flash = static function (Response $r): string {
    foreach ($r->cookies as $line) {
        if (str_starts_with($line, 'lms_flash=')) {
            return $line;
        }
    }
    return '';
};
$ok = static function (Response $r, string $label, string $contains = ''): void {
    T::ok($r->status === 200 && ($contains === '' || str_contains($r->body, $contains)) && !str_contains($r->body, ' style="'), $label . ($r->status !== 200 ? " (status {$r->status})" : ''));
};

// ---- learner pages
$ok($get('/dashboard', $amy['user']), 'dashboard renders with the new navigation', 'href="/graduation"');
$ok($get('/khan', $amy['user']), 'Khan page', 'Khan Academy');
$ok($get('/graduation', $amy['user']), 'graduation page', 'Graduation');
$ok($get('/experts', $amy['user']), 'expert library');
$ok($get('/help/ask', $amy['user']), 'ask-for-help form', 'name="topic"');
$r = $get('/week/1/pdf', $amy['user']);
T::ok($r->status === 200 && str_starts_with($r->body, '%PDF'), 'the week sheet downloads as a PDF');
T::eq(404, $get('/week/7/pdf', $amy['user'])->status, 'no sheet for a week that is not open');

// ---- help inbox
$r = $post('/help/ask', $amy['user'], ['topic' => 'khan_academy', 'body' => 'My Khan class code does not work.']);
T::eq(303, $r->status, 'a question is accepted');
$hid = (int) Db::val('SELECT id FROM lms_help_requests ORDER BY id DESC LIMIT 1');
T::eq(1, (int) Db::val('SELECT COUNT(*) FROM lms_staff_tasks WHERE dedupe_key = ?', ["help-$hid"]), 'it creates a task for the Program Lead');
T::eq(404, $get("/help/requests/$hid", $ben['user'])->status, 'another learner cannot read it');
$post("/help/requests/$hid/reply", $ben['user'], ['body' => 'intruding']);
T::eq(0, (int) Db::val('SELECT COUNT(*) FROM lms_help_replies'), 'or reply to it');
$ok($get('/lead/help', $lead), 'staff inbox', 'Khan Academy');
$ok($get("/lead/help/$hid", $lead), 'staff view of a question', 'class code does not work');
$post("/lead/help/$hid/reply", $lead, ['body' => 'Use the code on your Khan page.']);
T::eq('answered', Db::val('SELECT status FROM lms_help_requests WHERE id = ?', [$hid]), 'a staff reply marks it answered');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_notifications WHERE user_id = ? AND kind = 'help_reply'", [$amy['user']]), 'and tells the learner');
$ok($get("/help/requests/$hid", $amy['user']), 'the learner reads the reply', 'Use the code on your Khan page');
$r = $post("/lead/help/$hid/faq", $lead, ['question' => 'Why does my class code fail?', 'answer_md' => 'Copy it from your Khan page.', 'bucket' => 'khan_academy', 'placements' => 'ka.panel_header', 'is_published' => '1']);
T::ok($r->status === 303 && str_starts_with($r->headers['Location'], '/lead/faq/'), 'the answer can become a Help entry');
$ok($get('/lead/faq', $lead), 'FAQ list', 'Why does my class code fail?');
$ok($get('/lead/faq/new', $lead), 'new FAQ form');
$ok($get('/khan', $amy['user']), 'the new entry shows where it was placed', 'Why does my class code fail?');

// ---- notifications and settings
T::ok($get('/api/notifications', $amy['user'])->status === 200, 'notification count API');
$ok($get('/notifications', $amy['user']), 'notifications page', 'Your question has a reply');
T::eq(0, (int) Db::val('SELECT COUNT(*) FROM lms_notifications WHERE user_id = ? AND read_at IS NULL', [$amy['user']]), 'opening it marks them read');
$ok($get('/settings', $amy['user']), 'settings page', 'name="email_digest"');
$post('/settings', $amy['user'], ['display_name' => 'Amy A.', 'phone' => '+251 900 000000', 'email_digest' => 'instant', 'low_data_mode' => '1', 'ka_display_name' => 'Amy K']);
T::eq('instant', Db::val('SELECT email_digest FROM lms_users WHERE id = ?', [$amy['user']]), 'settings are saved');
$r = $post('/settings', $amy['user'], ['display_name' => '<b>x</b>']);
T::ok($flash($r) !== '' && Db::val('SELECT display_name FROM lms_users WHERE id = ?', [$amy['user']]) === 'Amy A.', 'markup in a display name is refused');
$ok($get('/settings', $lead), 'staff have settings too');

// ---- guards
T::eq(403, $get('/staff/users', $lead)->status, 'only an admin manages roles');
T::eq(403, $get("/lead/cohorts/$cohort/settings", $ops)->status, 'Operations cannot change cohort settings');
T::ok($get('/staff', $amy['user'])->status !== 200, 'administration is closed to learners');

// ---- cohort settings
$ok($get("/lead/cohorts/$cohort/settings", $lead), 'cohort settings', 'name="graduation_date"');
$gradDay = $monday->modify('+30 days')->format('Y-m-d');
$track = (int) Db::val("SELECT id FROM lms_tracks WHERE slug = 'medicine'");
$post("/lead/cohorts/$cohort/settings", $lead, [
    'graduation_date' => $gradDay, 'graduation_time' => '15:00', 'graduation_url' => 'https://meet.example.org/g', 'self_extension_enabled' => '1',
    'self_extension_days' => '3', 'self_extension_first_week' => '2', 'self_extension_last_week' => '5', 'ka_code' => [$track => 'abc123'], 'ka_id' => [$track => 'XY12'], 'ka_strategy' => [$track => 'weekly'], 'announce' => '1',
]);
$c = Db::one('SELECT * FROM lms_cohorts WHERE id = ?', [$cohort]);
T::eq("$gradDay 12:00:00", $c['graduation_at'], 'graduation time is entered in Addis Ababa time and stored in UTC');
T::eq(3, (int) $c['self_extension_days'], 'extension length saved');
T::eq('ABC123', Db::val('SELECT ka_class_code FROM lms_cohort_tracks WHERE cohort_id = ? AND track_id = ?', [$cohort, $track]), 'Khan class code saved');
T::ok(Db::val("SELECT 1 FROM lms_messages WHERE body LIKE 'Graduation is on%'") !== null, 'the date is announced');
$r = $post("/lead/cohorts/$cohort/settings", $lead, ['graduation_url' => 'javascript:alert(1)']);
T::ok($flash($r) !== '' && Db::val('SELECT graduation_url FROM lms_cohorts WHERE id = ?', [$cohort]) === 'https://meet.example.org/g', 'only https links are accepted');
$ok($get('/graduation', $amy['user']), 'the learner sees the graduation link', 'meet.example.org/g');

// ---- board, nudges, learner profile
$ok($get("/lead/cohorts/$cohort/board", $lead), 'progress board', 'Test c-amy');
foreach (array_keys(\Lms\Board::FILTERS) as $f) {
    $ok($get("/lead/cohorts/$cohort/board", $ops, ['filter' => $f]), "board filter $f");
}
Db::exec('DELETE FROM lms_activity_days WHERE user_id = ?', [$ben['user']]);
$ok($get("/lead/cohorts/$cohort/nudges", $lead), 'nudge page lists the quiet learner', 'Test c-ben');
$post("/lead/cohorts/$cohort/nudges", $lead, ['enrolments' => [(string) $ben['enrolment']], 'message' => 'Hi {name}, see {link}']);
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_messages WHERE body = 'Hi Test, see http://localhost:8080/dashboard'"), 'the nudge arrives as a private message');
$r = $post("/lead/cohorts/$cohort/nudges", $lead, ['enrolments' => [(string) $ben['enrolment']], 'message' => 'again']);
T::eq(0, (int) Db::val("SELECT COUNT(*) FROM lms_messages WHERE body = 'again'"), 'but at most once a day');
T::ok(Engagement::flag(new DateTimeImmutable('now', $utc)) >= 1, 'two quiet weeks raise a check-in task');

$eid = $ben['enrolment'];
$ok($get("/lead/enrollments/$eid", $lead), 'learner profile', 'ben@example.org');
$post("/lead/enrollments/$eid/note", $lead, ['body' => 'Prefers evenings.']);
$ok($get("/lead/enrollments/$eid", $lead), 'note is shown to staff', 'Prefers evenings.');
$r = $post("/lead/enrollments/$eid/message", $lead);
T::ok($r->status === 303 && str_starts_with($r->headers['Location'], '/chat/'), 'staff can open a private chat from the profile');
$post("/lead/enrollments/$eid/withdraw", $lead, ['reason' => '']);
T::eq('active', Db::val('SELECT status FROM lms_enrollments WHERE id = ?', [$eid]), 'withdrawal needs a reason');
$post("/lead/enrollments/$eid/withdraw", $lead, ['reason' => 'Exams']);
T::eq('withdrawn', Db::val('SELECT status FROM lms_enrollments WHERE id = ?', [$eid]), 'withdraw');
$post("/lead/enrollments/$eid/reinstate", $lead);
T::eq('active', Db::val('SELECT status FROM lms_enrollments WHERE id = ?', [$eid]), 'reinstate');
$r = $post("/lead/enrollments/$eid/defer", $lead, ['cohort_id' => (string) $later]);
$new = (int) Db::val('SELECT id FROM lms_enrollments WHERE cohort_id = ? AND user_id = ?', [$later, $ben['user']]);
T::ok($new > 0 && Db::val('SELECT status FROM lms_enrollments WHERE id = ?', [$eid]) === 'deferred', 'defer moves the seat to the later cohort');
$third = \Lms\Cohorts::create('Third Cohort', $v, $monday->modify('+140 days')->format('Y-m-d'), ['medicine']);
$post("/lead/enrollments/$new/defer", $lead, ['cohort_id' => (string) $third]);
T::eq(0, (int) Db::val('SELECT COUNT(*) FROM lms_enrollments WHERE cohort_id = ?', [$third]), 'a learner defers only once');

// ---- payments
$csv = "Timestamp,Select package,Full Name(s),Email Address,Telegram username,Program,Transaction ID,Account holder name\n"
    . "1,12$,Sara Test,sara@example.org,@sara,Medicine Basics,TX100,Sara Test\n"
    . "2,17$,\"Ali Test and Bina Test\",ali@example.org,@ali,Law Basics,TX200,Ali Test\n";
T::eq(403, $post('/lead/payments/import', $lead, [], ['sheet' => $file('p.csv', $csv)])->status, 'only Operations imports payments');
$post('/lead/payments/import', $ops, [], ['sheet' => $file('p.csv', $csv)]);
T::eq(3, (int) Db::val("SELECT COUNT(*) FROM lms_payments WHERE source = 'payment_form_import'"), 'three learners from two responses');
$post('/lead/payments/import', $ops, [], ['sheet' => $file('p.csv', $csv)]);
T::eq(3, (int) Db::val("SELECT COUNT(*) FROM lms_payments WHERE source = 'payment_form_import'"), 're-importing adds nothing');
$bina = (int) Db::val("SELECT id FROM lms_payments WHERE learner_name = 'Bina Test'");
$post("/lead/payments/$bina/verify", $ops);
T::eq('unmatched', Db::val('SELECT status FROM lms_payments WHERE id = ?', [$bina]), 'a payment without an email cannot be verified');
$post("/lead/payments/$bina/edit", $ops, ['name' => 'Bina Test', 'email' => 'bina@example.org', 'tracks' => ['law'], 'amount' => '17', 'discount' => '', 'notes' => '']);
$post("/lead/payments/$bina/verify", $ops);
T::eq('verified', Db::val('SELECT status FROM lms_payments WHERE id = ?', [$bina]), 'after correcting it, it can');
$ok($get('/lead/payments', $ops), 'payments page', 'Import the payment form');

// ---- administration
$ok($get('/staff', $lead), 'administration home', 'Health');
$ok($get('/staff/users', $admin), 'staff list', 'c-lead@example.org');
$post("/staff/users/$admin", $admin, ['roles' => ['operations']]);
T::ok(Db::val("SELECT 1 FROM lms_staff_roles WHERE user_id = ? AND role = 'admin'", [$admin]) !== null, 'the last admin cannot remove the role');
$post("/staff/users/$lead", $admin, ['roles' => ['program_lead', 'operations']]);
T::eq(2, (int) Db::val('SELECT COUNT(*) FROM lms_staff_roles WHERE user_id = ?', [$lead]), 'roles can be added');
$post("/staff/users/$lead", $admin, ['roles' => ['program_lead']]);
$ok($get('/staff/curriculum', $edu), 'curriculum page', 'approved');
Db::exec('UPDATE lms_curriculum_versions SET approved_at = NULL');
$post("/staff/curriculum/$v/approve", $edu);
T::ok(Db::val('SELECT approved_at FROM lms_curriculum_versions WHERE id = ?', [$v]) !== null, 'the Education Lead approves a version');
$ok($get('/staff/certificates/templates', $edu), 'certificate admin', 'seal-with-signature.png');
$im = imagecreatetruecolor(20, 20);
ob_start();
imagepng($im);
$png = (string) ob_get_clean();
$post('/staff/certificates/assets', $edu, ['slot' => 'ethioware-logo.png'], ['file' => $file('x.png', $png)]);
T::ok(is_file("$tmp/assets/ethioware-logo.png"), 'artwork upload');
$post('/staff/certificates/assets', $edu, ['slot' => '../evil.png'], ['file' => $file('x.png', $png)]);
$post('/staff/certificates/assets', $edu, ['slot' => 'seal-with-signature.png'], ['file' => $file('x.png', '<?php echo 1;')]);
T::ok(!is_file("$tmp/evil.png") && !is_file("$tmp/assets/seal-with-signature.png"), 'unknown names and non-images are refused');
$tpl = (int) Db::val('SELECT id FROM lms_certificate_templates ORDER BY id LIMIT 1');
Db::exec('UPDATE lms_certificate_templates SET is_active = 0, approved_at = NULL, approved_by = NULL WHERE id = ?', [$tpl]);
$post("/staff/certificates/templates/$tpl/approve", $edu);
T::eq(1, (int) Db::val('SELECT is_active FROM lms_certificate_templates WHERE id = ?', [$tpl]), 'wording approval');
$post('/staff/certificates/legacy', $edu, [], ['file' => $file('old.csv', "code,name,start,end\nMB0103261,Old Graduate,2026-01-05,2026-02-28\nBAD,x,y,z\n")]);
T::eq('issued', Db::val("SELECT status FROM lms_certificates WHERE code = 'MB0103261'"), 'older certificate loaded');
$ok($get('/verify/MB0103261'), 'and it verifies in public', 'Old Graduate');
$ok($get('/staff/settings', $lead), 'settings screen', 'status_banner');
$post('/staff/settings', $lead, ['program_lead_name' => 'Test Lead', 'status_banner' => 'Maintenance on Sunday', 'meeting_link' => 'https://meet.example.org/m', 'trustpilot_url' => 'https://reviews.example.org/']);
$ok($get('/help'), 'the notice banner shows on every page', 'Maintenance on Sunday');
$ok($get('/staff/audit', $edu), 'audit log', 'settings.set');
$ok($get('/staff/analytics', $lead), 'numbers page', 'Console Cohort');

// ---- review request after graduation
Db::exec('UPDATE lms_cohorts SET graduation_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 5 * 3600), $cohort]);
Db::exec('UPDATE lms_enrollments SET graduation_attended = 1 WHERE id = ?', [$amy['enrolment']]);
T::eq(1, Reminders::reviewRequests(new DateTimeImmutable('now', $utc))['sent'], 'one review request after graduation');
T::eq(0, Reminders::reviewRequests(new DateTimeImmutable('now', $utc))['sent'], 'never twice');

// ---- payment intake
$intake = static function (array $data, ?string $secret, int $ts): Response {
    $body = (string) json_encode($data);
    return App::handle(new Request('POST', '/api/intake/payment', [], [], [], [
        'content-type' => 'application/json', 'x-lms-timestamp' => (string) $ts, 'x-lms-signature' => hash_hmac('sha256', "$ts.$body", (string) $secret),
    ], '203.0.113.7', $body));
};
$row = ['name' => 'Web Learner', 'email' => 'web@example.org', 'program' => 'Engineering Basics', 'transaction_ref' => 'TX900'];
$secret = str_repeat('s', 48);
T::eq(404, $intake($row, $secret, time())->status, 'the intake endpoint is off until a secret is set');
Config::set('LMS_INTAKE_SECRET', $secret);
T::eq(403, $intake($row, str_repeat('x', 48), time())->status, 'a wrong signature is refused');
T::eq(403, $intake($row, $secret, time() - 3600)->status, 'so is an old request');
$r = $intake($row, $secret, time());
T::ok($r->status === 200 && Db::val("SELECT status FROM lms_payments WHERE source = 'pay_page'") === 'submitted', 'a signed response is recorded, unverified');

// ---- web push
T::eq('', Push::publicKey(), 'push is off without keys');
$keys = Push::generateKeys();
Config::set('LMS_VAPID_PUBLIC_KEY', $keys['public']);
Config::set('LMS_VAPID_PRIVATE_KEY', $keys['private']);
T::eq($keys['public'], Push::publicKey(), 'generated keys are accepted');
$jwt = Push::jwt('https://fcm.googleapis.com', time());
[$h, $p, $sig] = explode('.', $jwt);
$raw = \Lms\Clerk::b64urlDecode($sig);
$int = static function (string $b): string {
    $b = ltrim($b, "\0");
    $b = ($b === '' || ord($b[0]) & 0x80) ? "\0$b" : $b;
    return "\x02" . chr(strlen($b)) . $b;
};
$seq = $int(substr($raw, 0, 32)) . $int(substr($raw, 32));
$point = \Lms\Clerk::b64urlDecode($keys['public']);
$pubPem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point), 64, "\n") . "-----END PUBLIC KEY-----\n";
T::ok(strlen($raw) === 64 && openssl_verify("$h.$p", "\x30" . chr(strlen($seq)) . $seq, $pubPem, OPENSSL_ALGO_SHA256) === 1, 'the push token verifies against the public key');
$sub = static fn(string $endpoint) => Push::subscribe($amy['user'], $endpoint, str_repeat('A', 80), str_repeat('B', 22));
T::throws(static fn() => $sub('https://169.254.169.254/latest'), \Lms\DomainError::class, 'only real push services are accepted');
T::throws(static fn() => $sub('http://fcm.googleapis.com/x'), \Lms\DomainError::class, 'and only over https');
$sub('https://fcm.googleapis.com/fcm/send/abc');
$sent = [];
Push::useTransport(static function (string $endpoint, array $headers) use (&$sent): int {
    $sent[] = [$endpoint, $headers];
    return count($sent) > 1 ? 410 : 201;
});
T::eq(0, Push::run()['sent'], 'nothing old is pushed to a new device');
\Lms\Notify::user($amy['user'], 'test', 'Hello', 'Body', '/dashboard', 'push-test-1', false);
T::eq(1, Push::run()['sent'], 'a new notification wakes the device');
T::eq(0, Push::run()['sent'], 'once');
\Lms\Notify::user($amy['user'], 'test', 'Hello again', 'Body', '/dashboard', 'push-test-2', false);
T::eq(1, Push::run()['removed'], 'a gone subscription is deleted');
Push::useTransport(null);
$ok($get('/settings', $amy['user']), 'settings offers browser notifications when keys exist', 'id="push-on"');

// ---- module switches
Config::set('LMS_CHAT_ENABLED', false);
T::eq(404, $get('/chat', $amy['user'])->status, 'a switched-off module is not reachable');
$r = $get('/dashboard', $amy['user']);
T::ok($r->status === 200 && !str_contains($r->body, 'href="/chat"'), 'and leaves the menu');
Config::set('LMS_CHAT_ENABLED', true);
