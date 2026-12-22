<?php
declare(strict_types=1);

use Lms\App;
use Lms\Auth;
use Lms\Catchups;
use Lms\Config;
use Lms\Db;
use Lms\Request;
use Lms\Response;
use Lms\Tests\Fixtures;
use Lms\Tests\T;

T::suite('Catch-up pages over HTTP: learner, Program Lead, Education Lead');

Config::set('LMS_ENV', 'local');
Config::set('LMS_BASE_URL', 'http://localhost:8080');
$v = Fixtures::database();
$monday = (new DateTimeImmutable('monday this week', new DateTimeZone('UTC')))->modify('-7 days')->format('Y-m-d'); // Weeks 1-2 are open
$cohort = Fixtures::cohort($v, ['medicine', 'software'], $monday, 'Web Catchup Cohort');
$lena = Fixtures::learner($cohort, 'medicine', 'lena@example.org', 'lena');
$dev = Fixtures::learner($cohort, 'software', 'dev@example.org', 'dev');
$out = Fixtures::learner(Fixtures::cohort($v, ['medicine'], '2027-06-07', 'Web Catchup Other'), 'medicine', 'out@example.org', 'out');
$edu = Fixtures::user('web-edu', 'edu@example.org', 'staff');
$lead = Fixtures::user('web-pl', 'pl@example.org', 'staff');
$ops = Fixtures::user('web-ops2', 'ops@example.org', 'staff');
foreach ([[$edu, 'education_lead'], [$lead, 'program_lead'], [$ops, 'operations']] as [$u, $role]) {
    Db::insert('lms_staff_roles', ['user_id' => $u, 'role' => $role, 'granted_at' => Db::now()]);
}
$session = static function (int $userId): array {
    $s = Auth::createSession($userId, '203.0.113.9', 'test');
    return [$s['token'], $s['csrf']];
};
$get = static fn(string $path, string $token, array $q = []): Response => App::handle(new Request('GET', $path, $q, [], ['lms_session' => $token], [], '203.0.113.9'));
$post = static fn(string $path, array $form, string $token, string $csrf): Response => App::handle(new Request('POST', $path, [], $form + ['_csrf' => $csrf], ['lms_session' => $token], [], '203.0.113.9'));
$flashOf = static function (Response $r): bool {
    foreach ($r->cookies as $c) {
        if (str_starts_with($c, 'lms_flash=') && !str_contains($c, 'Max-Age=0')) {
            return true;
        }
    }
    return false;
};
[$lt, $lc] = $session($lena['user']);
[$dt, $dc] = $session($dev['user']);
[$xt, $xc] = $session($out['user']);
[$et, $ec] = $session($edu);
[$pt, $pc] = $session($lead);
[$ot, $oc] = $session($ops);
$k1 = (int) Db::val('SELECT id FROM lms_catchups WHERE cohort_id = ? ORDER BY target_week LIMIT 1', [$cohort]);
Db::exec('UPDATE lms_enrollments SET onboarding_done_at = ? WHERE cohort_id = ?', [Db::now(), $cohort]);
// "Saturday of Week 2" for this cohort, 14:00-17:00 EAT, at least a few days ahead of now
$future = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+6 days');
$day = static fn(int $n): string => $future->modify("+$n days")->setTimezone(Lms\Calendar::eat())->format('Y-m-d');

// ---- guards
T::eq(303, App::handle(new Request('GET', '/catchups', [], [], [], [], '203.0.113.9'))->status, 'signed-out visitors are sent to sign in');
T::eq(404, $get("/catchups/$k1", $xt)->status, 'a learner of another cohort gets "not found"');
T::eq(403, $get('/lead/catchups', $lt)->status, 'learners cannot open the staff console');
T::eq(403, $get('/lead/catchups', $ot)->status, 'nor can staff without a scheduling role');
T::eq(403, $post("/lead/catchups/$k1/cancel", [], $lt, $lc)->status, 'learners cannot cancel sessions');

// ---- availability screen
$r = $get('/lead/availability', $pt);
T::ok($r->status === 200 && str_contains($r->body, 'Education Lead availability') && !str_contains($r->body, 'Add</button>'), 'the Program Lead can read availability but not edit it');
T::eq(403, $post('/lead/availability', ['kind' => 'weekly', 'weekday' => 6, 'start' => '14:00', 'end' => '18:00'], $pt, $pc)->status, 'and cannot change it');
$r = $get('/lead/availability', $et);
T::ok(str_contains($r->body, 'Add</button>') && str_contains($r->body, 'Nothing set yet'), 'the Education Lead sees the editor');
$r = $post('/lead/availability', ['kind' => 'weekly', 'weekday' => 6, 'start' => '14:00', 'end' => '18:00'], $et, $ec);
T::ok($r->status === 303 && (int) Db::val('SELECT COUNT(*) FROM lms_host_availability WHERE user_id = ?', [$edu]) === 1, 'a weekly window is saved');
$r = $post('/lead/availability', ['kind' => 'weekly', 'weekday' => 6, 'start' => '18:00', 'end' => '14:00'], $et, $ec);
T::ok($flashOf($r) && (int) Db::val('SELECT COUNT(*) FROM lms_host_availability WHERE user_id = ?', [$edu]) === 1, 'a backwards window is explained, not saved');
$r = $post('/lead/availability', ['kind' => 'block', 'date' => $day(0), 'start' => '09:00', 'end' => '10:00'], $et, $ec);
T::eq(2, (int) Db::val('SELECT COUNT(*) FROM lms_host_availability WHERE user_id = ?', [$edu]), 'a time to avoid is saved');
$wid = (int) Db::val('SELECT id FROM lms_host_availability WHERE is_blocked = 1');
T::eq(403, $post("/lead/availability/$wid/delete", [], $pt, $pc)->status, 'the Program Lead cannot remove it');
$post("/lead/availability/$wid/delete", [], $et, $ec);
T::eq(1, (int) Db::val('SELECT COUNT(*) FROM lms_host_availability WHERE user_id = ?', [$edu]), 'the Education Lead can');

// ---- staff overview and the session page
$r = $get('/lead/catchups', $pt);
T::ok($r->status === 200 && str_contains($r->body, 'Catch-up session 1') && str_contains($r->body, 'needs a time'), 'the console lists planned sessions that need a time');
$r = $get("/lead/catchups/$k1", $pt);
T::ok($r->status === 200 && str_contains($r->body, 'Let learners vote on a time') && str_contains($r->body, 'Or set the time yourself'), 'the session page offers a poll or a direct time');
T::eq(404, $get('/lead/catchups/999999', $pt)->status, 'unknown sessions are not found');

// ---- open a poll
$sat = Lms\Time::eat(Lms\Calendar::toDb($future))->format('N') === '6' ? $day(0) : null;
$slots = [];
for ($i = 0; $i < 10 && count($slots) < 3; $i++) { // the next three Saturdays-in-window starts
    $d = $future->modify("+$i days")->setTimezone(Lms\Calendar::eat());
    if ($d->format('N') === '6') {
        $slots[] = $d->format('Y-m-d') . 'T14:00';
        $slots[] = $d->format('Y-m-d') . 'T15:00';
        $slots[] = $d->format('Y-m-d') . 'T16:00';
        break;
    }
}
$r = $post("/lead/catchups/$k1/poll", ['host_id' => $edu, 'slot' => array_slice($slots, 0, 2)], $pt, $pc);
T::ok($flashOf($r) && Db::val('SELECT status FROM lms_catchups WHERE id = ?', [$k1]) === 'planned', 'a poll with two times is refused with an explanation');
$r = $post("/lead/catchups/$k1/poll", ['host_id' => $edu, 'slot' => [$slots[0], $slots[1], $day(0) . 'T03:00']], $pt, $pc);
T::ok($flashOf($r) && Db::val('SELECT status FROM lms_catchups WHERE id = ?', [$k1]) === 'planned', 'a time outside availability is refused');
$r = $post("/lead/catchups/$k1/poll", ['host_id' => $edu, 'slot' => $slots], $pt, $pc);
T::ok($r->status === 303 && Db::val('SELECT status FROM lms_catchups WHERE id = ?', [$k1]) === 'polling', 'with three valid times the poll opens');

// ---- learner votes
$r = $get('/catchups', $lt);
T::ok($r->status === 200 && str_contains($r->body, 'Catch-up session 1') && str_contains($r->body, 'Vote for a time'), 'the learner list shows the poll');
$r = $get("/catchups/$k1", $lt);
T::ok($r->status === 200 && str_contains($r->body, 'Which times work for you?') && substr_count($r->body, 'type="radio"') === 9, 'the learner sees three times with yes, maybe and no');
$slotIds = array_map('intval', array_column(Db::all('SELECT id FROM lms_catchup_slots WHERE catchup_id = ? ORDER BY starts_at', [$k1]), 'id'));
$r = $post("/catchups/$k1/vote", ['vote' => [$slotIds[0] => 'yes', $slotIds[1] => 'maybe', $slotIds[2] => 'no']], $lt, $lc);
T::ok($r->status === 303 && (int) Db::val('SELECT COUNT(*) FROM lms_catchup_votes WHERE user_id = ?', [$lena['user']]) === 3, 'votes are saved');
T::ok(str_contains($get("/catchups/$k1", $lt)->body, 'value="yes" checked'), 'and shown again when the learner returns');
$post("/catchups/$k1/vote", ['vote' => [$slotIds[0] => 'yes', $slotIds[1] => 'yes', $slotIds[2] => 'yes']], $dt, $dc);
$r = $post("/catchups/$k1/vote", ['vote' => [$slotIds[0] => 'yes']], $xt, $xc);
T::ok($flashOf($r) && (int) Db::val('SELECT COUNT(*) FROM lms_catchup_votes WHERE user_id = ?', [$out['user']]) === 0, 'an outsider cannot vote');
$r = $post("/catchups/$k1/vote", ['vote' => [999999 => 'yes', $slotIds[0] => 'bogus']], $lt, $lc);
T::ok($flashOf($r) || $r->status === 303, 'forged slot ids and answers are ignored or refused');
T::eq('yes', Db::val('SELECT answer FROM lms_catchup_votes WHERE user_id = ? AND slot_id = ?', [$lena['user'], $slotIds[0]]), 'without damaging her saved vote');

// ---- the poll result for the Program Lead
$r = $get("/lead/catchups/$k1", $pt);
T::ok(str_contains($r->body, 'Votes so far') && str_contains($r->body, 'Use this time') && str_contains($r->body, 'Medicine Basics: 1 yes'), 'the lead sees the votes with coverage by track');

// ---- schedule from the poll
$r = $post("/lead/catchups/$k1/schedule", ['starts_at' => $slots[0], 'host_id' => $edu, 'meeting_url' => 'not a link', 'duration' => 60], $pt, $pc);
T::ok($flashOf($r) && Db::val('SELECT status FROM lms_catchups WHERE id = ?', [$k1]) === 'polling', 'a bad meeting link is explained and nothing changes');
$r = $post("/lead/catchups/$k1/schedule", ['starts_at' => $slots[0], 'host_id' => $edu, 'meeting_url' => 'https://meet.google.com/abc-defg-hij', 'duration' => 60, 'agenda' => 'Extensions and Khan'], $pt, $pc);
T::ok($r->status === 303 && Db::val('SELECT status FROM lms_catchups WHERE id = ?', [$k1]) === 'scheduled', 'the session is scheduled');
$r = $get("/catchups/$k1", $lt);
T::ok(str_contains($r->body, 'Join the session') && str_contains($r->body, 'Add to my calendar') && str_contains($r->body, 'Extensions and Khan') && str_contains($r->body, 'https://meet.google.com/abc-defg-hij'), 'learners see the time, the meeting link, the calendar link and the agenda');
$r = $get("/catchups/$k1/ics", $lt);
T::ok($r->status === 200 && str_starts_with($r->headers['Content-Type'], 'text/calendar') && str_contains($r->headers['Content-Disposition'], 'catchup-' . $k1 . '.ics') && str_contains($r->body, 'BEGIN:VEVENT'), 'the calendar file downloads');
T::eq(404, $get("/catchups/$k1/ics", $xt)->status, 'but not for outsiders');
T::eq(200, $get("/catchups/$k1/ics", $pt)->status, 'it is available to the team');
T::ok(str_contains($get('/dashboard', $lt)->body, 'Addis Ababa time') && str_contains($get('/dashboard', $lt)->body, 'Catch-up session 1'), 'the dashboard shows the next session with its time');
T::ok(str_contains($get('/dashboard', $lt)->body, 'href="/catchups/' . $k1 . '"'), 'and links to it');
$r = $post("/catchups/$k1/rsvp", ['answer' => 'going'], $lt, $lc);
T::ok($r->status === 303 && Db::val('SELECT rsvp FROM lms_catchup_attendance WHERE catchup_id = ? AND enrollment_id = ?', [$k1, $lena['enrolment']]) === 'going', 'a learner says she is coming');

// ---- questions
$r = $post("/catchups/$k1/ask", ['question' => 'How is the final score computed?'], $lt, $lc);
T::ok($r->status === 303 && (int) Db::val('SELECT COUNT(*) FROM lms_catchup_questions WHERE catchup_id = ?', [$k1]) === 1, 'a learner adds a question');
$r = $post("/catchups/$k1/ask", ['question' => ''], $lt, $lc);
T::ok($flashOf($r), 'an empty question is explained');
$qid = (int) Db::val('SELECT id FROM lms_catchup_questions');
T::ok(str_contains($get("/catchups/$k1", $dt)->body, 'Me too (+1)') && !str_contains($get("/catchups/$k1", $lt)->body, 'Me too (+1)'), 'others can upvote, the author cannot');
$post("/catchups/questions/$qid/upvote", [], $dt, $dc);
T::eq(1, (int) Db::val('SELECT upvotes FROM lms_catchup_questions WHERE id = ?', [$qid]), 'an upvote is counted');
$r = $post("/catchups/questions/$qid/upvote", [], $xt, $xc);
T::ok($flashOf($r) && (int) Db::val('SELECT upvotes FROM lms_catchup_questions WHERE id = ?', [$qid]) === 1, 'an outsider cannot upvote');
$r = $get("/lead/catchups/$k1", $et);
T::ok(str_contains($r->body, 'How is the final score computed?') && str_contains($r->body, 'Mark answered'), 'the Education Lead sees the agenda');
$post("/lead/catchups/questions/$qid/answered", ['return' => "/lead/catchups/$k1"], $et, $ec);
T::eq(1, (int) Db::val('SELECT answered FROM lms_catchup_questions WHERE id = ?', [$qid]), 'questions can be marked answered');

// ---- reschedule bumps the calendar version
$r = $post("/lead/catchups/$k1/schedule", ['starts_at' => $slots[1], 'host_id' => $edu, 'meeting_url' => 'https://meet.google.com/abc-defg-hij', 'duration' => 60], $pt, $pc);
T::eq(1, (int) Db::val('SELECT ics_sequence FROM lms_catchups WHERE id = ?', [$k1]), 'moving the session raises its calendar SEQUENCE');

// ---- the learner of the other track
$k3 = (int) Db::val('SELECT id FROM lms_catchups WHERE cohort_id = ? ORDER BY target_week DESC LIMIT 1', [$cohort]);
$extra = Catchups::create($cohort, 'Extra Medicine session', 7, (int) Db::val("SELECT id FROM lms_tracks WHERE slug = 'medicine'"), $lead);
T::eq(404, $get("/catchups/$extra", $dt)->status, 'a Software learner cannot open a Medicine-only session');
T::ok(!str_contains($get('/catchups', $dt)->body, 'Extra Medicine session') && str_contains($get('/catchups', $lt)->body, 'Extra Medicine session'), 'nor see it listed, while the Medicine learner does');

// ---- after the session, and cancellation
Db::exec("UPDATE lms_catchups SET starts_at = ? WHERE id = ?", [gmdate('Y-m-d H:i:s', time() - 3 * 3600), $k1]);
$r = $get("/lead/catchups/$k1", $pt);
T::ok(str_contains($r->body, 'Mark as held') && str_contains($r->body, 'name="attended[' . $lena['enrolment'] . ']"'), 'after the start time the attendance form appears');
$r = $post("/lead/catchups/$k1/finish", ['attended' => [$lena['enrolment'] => '1'], 'recording_url' => 'https://youtu.be/xyz', 'notes' => 'We covered extensions.'], $pt, $pc);
T::ok($r->status === 303 && Db::val('SELECT status FROM lms_catchups WHERE id = ?', [$k1]) === 'held', 'the session is marked held');
$r = $get("/catchups/$k1", $lt);
T::ok(str_contains($r->body, 'Watch the recording') && str_contains($r->body, 'We covered extensions.') && str_contains($r->body, 'https://youtu.be/xyz'), 'learners see the recording and notes');
T::ok(!str_contains($r->body, 'Add my question'), 'and can no longer add questions');
Db::exec("UPDATE lms_catchups SET status = 'planned' WHERE id = ?", [$extra]);
$r = $post("/lead/catchups/$extra/cancel", ['reason' => 'Not needed'], $pt, $pc);
T::eq('cancelled', Db::val('SELECT status FROM lms_catchups WHERE id = ?', [$extra]), 'a planned session can be cancelled');
T::ok(!str_contains($get('/catchups', $lt)->body, 'Extra Medicine session'), 'and disappears from the learner list');

// ---- extra session created from the console
$r = $post('/lead/catchups', ['cohort_id' => $cohort, 'title' => 'Week 8 prep', 'target_week' => 8, 'track_id' => 0], $pt, $pc);
T::ok($r->status === 303 && str_contains($r->headers['Location'], '/lead/catchups/'), 'a new session can be added');
$r = $post('/lead/catchups', ['cohort_id' => $cohort, 'title' => '', 'target_week' => 8, 'track_id' => 0], $pt, $pc);
T::ok($flashOf($r), 'a session needs a title');
Config::reset();
