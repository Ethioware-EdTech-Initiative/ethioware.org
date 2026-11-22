<?php
declare(strict_types=1);

use Lms\App;
use Lms\Auth;
use Lms\Chat;
use Lms\Config;
use Lms\Db;
use Lms\Request;
use Lms\Response;
use Lms\Tests\Fixtures;
use Lms\Tests\T;

T::suite('Chat over HTTP: pages, forms, JSON API, permissions');

Config::set('LMS_ENV', 'local');
Config::set('LMS_BASE_URL', 'http://localhost:8080');
$v = Fixtures::database();
$cohort = Fixtures::cohort($v, ['medicine'], '2027-02-08', 'Web Chat Cohort');
$lena = Fixtures::learner($cohort, 'medicine', 'lena@example.org', 'lena');
$omar = Fixtures::learner($cohort, 'medicine', 'omar@example.org', 'omar');
$outsider = Fixtures::learner(Fixtures::cohort($v, ['medicine'], '2027-04-05', 'Web Other Cohort'), 'medicine', 'out@example.org', 'out');
Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', ['Lena Tesfaye', $lena['user']]);
Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', ['Omar Hassan', $omar['user']]);
$lead = Fixtures::user('web-lead', 'lead@example.org', 'staff');
Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', ['Rediet M', $lead]);
Db::insert('lms_staff_roles', ['user_id' => $lead, 'role' => 'program_lead', 'granted_at' => Db::now()]);
$ops = Fixtures::user('web-ops', 'ops@example.org', 'staff');
Db::insert('lms_staff_roles', ['user_id' => $ops, 'role' => 'operations', 'granted_at' => Db::now()]);

$session = static function (int $userId): array {
    $s = Auth::createSession($userId, '203.0.113.9', 'test');
    return [$s['token'], $s['csrf']];
};
$get = static function (string $path, string $token, array $query = [], bool $json = false): Response {
    return App::handle(new Request('GET', $path, $query, [], ['lms_session' => $token], $json ? ['accept' => 'application/json'] : [], '203.0.113.9'));
};
$post = static function (string $path, array $form, string $token, string $csrf): Response {
    return App::handle(new Request('POST', $path, [], $form + ['_csrf' => $csrf], ['lms_session' => $token], [], '203.0.113.9'));
};
$api = static function (string $path, array $data, string $token, string $csrf): Response {
    return App::handle(new Request('POST', $path, [], [], ['lms_session' => $token],
        ['content-type' => 'application/json', 'accept' => 'application/json', 'x-csrf-token' => $csrf], '203.0.113.9', (string) json_encode($data)));
};
$flashOf = static function (Response $r): bool {
    foreach ($r->cookies as $c) {
        if (str_starts_with($c, 'lms_flash=') && !str_contains($c, 'Max-Age=0')) {
            return true;
        }
    }
    return false;
};
$id = static fn(string $kind): int => (int) Db::val('SELECT id FROM lms_channels WHERE cohort_id = ? AND kind = ?', [$cohort, $kind]);
[$lt, $lc] = $session($lena['user']);
[$ot, $oc] = $session($omar['user']);
[$xt, $xc] = $session($outsider['user']);
[$st, $sc] = $session($lead);
[$pt, $pc] = $session($ops);
$general = $id('general');
$ann = $id('announcements');
$help = $id('help');
$staffCh = $id('staff');

// ---- entry points
$r = $get('/chat', $lt);
T::ok($r->status === 303 && $r->headers['Location'] === "/chat/$general", 'a learner opening Chat lands in #general');
$r = $get('/chat', $st);
T::ok($r->status === 200 && str_contains($r->body, 'Web Chat Cohort') && str_contains($r->body, '#staff') && str_contains($r->body, 'reported messages'), 'staff see the channel index with the moderation counters');
T::eq(303, App::handle(new Request('GET', '/chat', [], [], [], [], '203.0.113.9'))->status, 'signed-out visitors are sent to sign in');

// ---- reading and the page
$r = $get("/chat/$general", $lt);
T::ok($r->status === 200 && str_contains($r->body, '#general') && str_contains($r->body, 'id="compose"') && str_contains($r->body, 'chat.js'), 'the channel page renders with a compose box and the polling script');
T::ok(str_contains($r->body, 'data-chat-badge'), 'and the header carries the unread badge');
T::ok(!str_contains($r->body, '#staff'), 'learners do not see the staff channel in the list');
T::eq(404, $get("/chat/$staffCh", $lt)->status, 'a learner opening #staff gets "not found", not "forbidden"');
T::eq(404, $get("/chat/$general", $xt)->status, 'a learner from another cohort cannot open this cohort\'s chat');
T::eq(404, $get('/chat/999999', $lt)->status, 'unknown channels are not found');
$r = $get("/chat/$ann", $lt);
T::ok($r->status === 200 && str_contains($r->body, 'Only the Ethioware team posts here') && !str_contains($r->body, 'id="compose"'), '#announcements shows learners an explanation instead of a compose box');
T::eq(404, $get("/chat/$ann", $pt)->status, 'a staff member with no chat role (operations) cannot read chat');

// ---- sending by form
$r = $post("/chat/$general/send", ['body' => 'Hello from the form <script>alert(1)</script>'], $lt, $lc);
T::ok($r->status === 303 && str_starts_with($r->headers['Location'], "/chat/$general#m"), 'sending a message redirects back to it');
$page = $get("/chat/$general", $ot)->body;
T::ok(str_contains($page, 'Hello from the form') && str_contains($page, '&lt;script&gt;') && !str_contains($page, '<script>alert'), 'other learners see it, escaped');
T::ok(str_contains($page, 'Lena T.'), 'learners appear with first name and initial');
$r = $post("/chat/$general/send", ['body' => '   '], $lt, $lc);
T::ok($r->status === 303 && $flashOf($r), 'an empty message is explained, not stored');
$r = $post("/chat/$ann/send", ['body' => 'let me in'], $lt, $lc);
T::ok($flashOf($r) && (int) Db::val('SELECT COUNT(*) FROM lms_messages WHERE channel_id = ?', [$ann]) === 0, 'a learner cannot post an announcement');
T::eq(419, $post("/chat/$general/send", ['body' => 'no token'], $lt, 'wrong')->status, 'a wrong CSRF token is refused');
$r = $post("/chat/$staffCh/send", ['body' => 'sneaky'], $lt, $lc);
T::ok((int) Db::val('SELECT COUNT(*) FROM lms_messages WHERE channel_id = ?', [$staffCh]) === 0, 'posting to #staff as a learner stores nothing');

// ---- announcements, pins
$r = $post("/chat/$ann/send", ['body' => 'Welcome to Week 1!'], $st, $sc);
$annMsg = (int) Db::val('SELECT MAX(id) FROM lms_messages WHERE channel_id = ?', [$ann]);
T::ok($annMsg > 0 && (int) Db::val("SELECT COUNT(*) FROM lms_email_outbox WHERE dedupe_key LIKE 'chat-ann-$annMsg-%'") === 2, 'staff post an announcement and both cohort learners are emailed');
T::eq(403, $post("/chat/messages/$annMsg/pin", [], $lt, $lc)->status, 'learners cannot pin');
$r = $post("/chat/messages/$annMsg/pin", ['return' => "/chat/$ann"], $st, $sc);
T::ok($r->status === 303 && (int) Db::val('SELECT is_pinned FROM lms_messages WHERE id = ?', [$annMsg]) === 1, 'staff can pin');
T::ok(str_contains($get("/chat/$ann", $lt)->body, 'Pinned'), 'and learners see the pinned strip');

// ---- unread badge
$post("/chat/$ann/send", ['body' => 'Catch-up session on Saturday'], $st, $sc);
T::eq(1, Chat::unreadTotal($lena['user']), 'a new announcement is unread for Lena');
$r = $get('/api/chat/unread', $lt, [], true);
T::ok($r->status === 200 && json_decode($r->body, true)['unread'] === 1, 'the unread endpoint reports it');
T::ok(str_contains($get('/chat', $st)->body, 'data-chat-badge'), 'staff pages carry the badge too');
$get("/chat/$ann", $lt);
T::eq(0, json_decode($get('/api/chat/unread', $lt, [], true)->body, true)['unread'], 'opening the channel clears the count');

// ---- dashboard and Today integration
Db::exec('UPDATE lms_enrollments SET onboarding_done_at = ? WHERE id = ?', [Db::now(), $lena['enrolment']]);
$dash = $get('/dashboard', $lt)->body;
T::ok(str_contains($dash, 'Welcome to Week 1!'), 'the pinned announcement appears on the learner dashboard');
Chat::post($lead, $general, 'Remember to sign in to Khan');
T::ok(str_contains($get('/dashboard', $lt)->body, '1 unread chat message'), 'and unread chat is mentioned there');
$today = $get('/lead', $st)->body;
T::ok(str_contains($today, 'direct messages waiting') && str_contains($today, 'reported chat messages'), 'Today shows chat work for the Program Lead');
T::ok(!str_contains($get('/lead', $pt)->body, 'reported chat messages'), 'but not for staff without a chat role');

// ---- JSON API
$r = $api('/api/chat/send', ['channel' => $general, 'body' => 'via the API', 'reply_to' => ''], $ot, $oc);
$j = json_decode($r->body, true);
T::ok($r->status === 200 && $j['ok'] && $j['id'] > 0, 'the API sends a message');
$r = $api('/api/chat/send', ['channel' => $general, 'body' => ''], $ot, $oc);
T::ok($r->status === 422 && json_decode($r->body, true)['reason'] === 'empty', 'API errors are JSON with a reason and a plain message');
$r = $api('/api/chat/send', ['channel' => $staffCh, 'body' => 'x'], $ot, $oc);
T::eq(422, $r->status, 'the API enforces the same channel rules');
T::eq(419, $api('/api/chat/send', ['channel' => $general, 'body' => 'x'], $ot, 'bad')->status, 'and CSRF');
$base = (int) Db::val('SELECT MAX(id) FROM lms_messages WHERE channel_id = ? AND id < ?', [$general, $j['id']]);
$r = $get('/api/chat/poll', $lt, ['channel' => $general, 'after' => $base, 'since' => Db::now()], true);
$p = json_decode($r->body, true);
T::ok($p['ok'] && count($p['messages']) === 1 && str_contains($p['messages'][0]['html'], 'via the API') && str_contains($p['messages'][0]['html'], 'id="m' . $j['id'] . '"'), 'the poll returns new messages as ready-made HTML');
T::ok(str_contains($p['messages'][0]['html'], 'Report') && !str_contains($p['messages'][0]['html'], 'Remove'), 'with the actions that learner may use (report, not remove)');
$p2 = json_decode($get('/api/chat/poll', $lt, ['channel' => $general, 'after' => $j['id'], 'since' => $p['now']], true)->body, true);
T::ok($p2['ok'] && $p2['messages'] === [] && $p2['changed'] === [], 'polling again returns nothing new');
T::eq(404, $get('/api/chat/poll', $lt, ['channel' => $staffCh, 'after' => 0], true)->status, 'polling a channel you cannot see is refused');
T::eq(404, $get('/api/chat/poll', $xt, ['channel' => $general, 'after' => 0], true)->status, 'also across cohorts');
$sp = json_decode($get('/api/chat/poll', $st, ['channel' => $general, 'after' => $base, 'since' => Db::now()], true)->body, true);
T::ok(str_contains($sp['messages'][0]['html'], 'Remove') && str_contains($sp['messages'][0]['html'], 'Pin'), 'staff get moderation actions in the same fragment');

// ---- edit, delete, report
$mine = (int) Db::val('SELECT MAX(id) FROM lms_messages WHERE user_id = ?', [$omar['user']]);
$r = $get("/chat/$general", $ot, ['edit' => $mine]);
T::ok(str_contains($r->body, 'Editing your message') && str_contains($r->body, 'via the API'), 'the edit link opens the message in the compose box');
$r = $post("/chat/messages/$mine/edit", ['body' => 'via the API (edited)', 'return' => "/chat/$general"], $ot, $oc);
T::ok($r->status === 303 && str_contains((string) Db::val('SELECT body FROM lms_messages WHERE id = ?', [$mine]), '(edited)'), 'authors save an edit');
$r = $post("/chat/messages/$mine/edit", ['body' => 'hijack', 'return' => "/chat/$general"], $lt, $lc);
T::ok($flashOf($r) && !str_contains((string) Db::val('SELECT body FROM lms_messages WHERE id = ?', [$mine]), 'hijack'), 'others cannot edit it');
$r = $get("/chat/$general", $lt, ['reply' => $mine]);
T::ok(str_contains($r->body, 'Replying to Omar H.'), 'the reply link shows who you are replying to');
$r = $post("/chat/$general/send", ['body' => 'Good point', 'reply_to' => $mine], $lt, $lc);
T::eq($mine, (int) Db::val('SELECT reply_to_id FROM lms_messages WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$lena['user']]), 'a reply keeps its link');
$r = $post("/chat/messages/$mine/report", ['reason' => 'spam', 'return' => "/chat/$general"], $lt, $lc);
T::ok($r->status === 303 && $flashOf($r), 'a learner reports a message');
$r = $get('/lead/chat/reports', $st);
T::ok($r->status === 200 && str_contains($r->body, 'via the API (edited)') && str_contains($r->body, 'spam'), 'the report appears in the moderation queue');
T::eq(403, $get('/lead/chat/reports', $lt)->status, 'learners cannot open the queue');
T::eq(403, $get('/lead/chat/reports', $pt)->status, 'nor staff without a chat role');
$r = $post("/chat/messages/$mine/delete", ['reason' => '', 'return' => '/lead/chat/reports'], $st, $sc);
T::ok($flashOf($r) && Db::val('SELECT deleted_at FROM lms_messages WHERE id = ?', [$mine]) === null, 'staff cannot remove someone\'s message without a reason');
$r = $post("/chat/messages/$mine/delete", ['reason' => 'Spam link', 'return' => '/lead/chat/reports'], $st, $sc);
T::ok(Db::val('SELECT deleted_at FROM lms_messages WHERE id = ?', [$mine]) !== null && str_contains($get("/chat/$general", $lt)->body, 'Message removed.'), 'with a reason it is removed and shown as removed');
T::ok(str_contains($get('/lead/chat/reports', $st)->body, 'Nothing reported'), 'removing it closes the report');

// ---- mute through the console
$bad = Chat::post($omar['user'], $general, 'another rude one');
Chat::report($lena['user'], $bad, 'rude');
$r = $post('/lead/chat/mute', ['user_id' => $omar['user'], 'cohort_id' => $cohort, 'hours' => 24], $st, $sc);
T::ok($r->status === 303 && Chat::mutedUntil($omar['user'], $cohort) !== null, 'staff mute a learner from the queue');
T::ok(str_contains($get("/chat/$general", $ot)->body, 'cannot post in the group channels') && !str_contains($get("/chat/$general", $ot)->body, 'id="compose"'), 'the muted learner is told why instead of seeing a compose box');
T::eq(403, $post('/lead/chat/mute', ['user_id' => $lena['user'], 'cohort_id' => $cohort, 'hours' => 24], $lt, $lc)->status, 'learners cannot mute');

// ---- direct messages
$r = $post('/chat/direct', [], $lt, $lc);
$dm = (int) Db::val("SELECT id FROM lms_channels WHERE kind = 'direct'");
T::ok($r->status === 303 && $r->headers['Location'] === "/chat/$dm", 'a learner opens a private channel with the team');
$post("/chat/$dm/send", ['body' => 'I need to talk about my deadline'], $lt, $lc);
T::eq(404, $get("/chat/$dm", $ot)->status, 'other learners cannot open it');
$r = $get('/chat/inbox', $st);
T::ok($r->status === 200 && str_contains($r->body, 'waiting for a reply') && str_contains($r->body, 'I need to talk about my deadline'), 'staff see it in the inbox as waiting');
T::eq(403, $get('/chat/inbox', $pt)->status, 'operations cannot read the inbox');
T::eq(403, $get('/chat/inbox', $lt)->status, 'neither can learners');
$post("/chat/$dm/send", ['body' => 'Let us find a solution.'], $st, $sc);
T::ok(str_contains($get('/chat/inbox', $st)->body, 'Let us find a solution') && !str_contains($get('/chat/inbox', $st)->body, 'waiting for a reply'), 'after a reply the conversation is no longer waiting');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_email_outbox WHERE dedupe_key LIKE 'chat-dm-%'"), 'and the learner is emailed');
$r = $post('/chat/direct', [], $st, $sc);
T::ok($r->status === 303 && $r->headers['Location'] === '/lead', 'staff are not offered a private learner channel');

// ---- read-only after the cohort closes
Db::exec("UPDATE lms_cohorts SET status = 'closed' WHERE id = ?", [$cohort]);
$r = $get("/chat/$general", $lt);
T::ok($r->status === 200 && str_contains($r->body, 'read-only') && !str_contains($r->body, 'id="compose"'), 'a closed cohort\'s chat shows as read-only');
$r = $api('/api/chat/send', ['channel' => $general, 'body' => 'late'], $lt, $lc);
T::eq(422, $r->status, 'and the API refuses new messages');

Config::reset();
