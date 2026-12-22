<?php
declare(strict_types=1);

use Lms\App;
use Lms\Auth;
use Lms\Config;
use Lms\Db;
use Lms\DomainError;
use Lms\Quizzes;
use Lms\ReleaseWeeks;
use Lms\Request;
use Lms\Scores;
use Lms\Seeder;
use Lms\Tests\Fixtures;
use Lms\Tests\T;

T::suite('Expert sessions and quizzes');

$utc = new DateTimeZone('UTC');
$at = static fn(string $s) => new DateTimeImmutable($s, $utc);
Config::set('LMS_ENV', 'local');
$v = Fixtures::database();
$cohort = Fixtures::cohort($v);
$a = Fixtures::learner($cohort, 'medicine', 'q1@example.org', 'q1');
$b = Fixtures::learner($cohort, 'medicine', 'q2@example.org', 'q2');
ReleaseWeeks::run($at('2027-02-08 00:00:00'));
$lead = Fixtures::user('q-lead', 'qlead@example.org', 'staff');
Db::insert('lms_staff_roles', ['user_id' => $lead, 'role' => 'program_lead', 'granted_at' => Db::now()]);
$track = (int) Db::val("SELECT id FROM lms_tracks WHERE slug = 'medicine'");

T::eq('dQw4w9WgXcQ', Quizzes::youtubeId('https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=1'), 'watch link');
T::eq('dQw4w9WgXcQ', Quizzes::youtubeId('https://youtu.be/dQw4w9WgXcQ'), 'short link');
T::throws(static fn() => Quizzes::youtubeId('https://example.org/video'), DomainError::class, 'other sites are refused');

$sid = Quizzes::saveSession(null, ['title' => 'Life in clinical practice', 'expert_name' => 'Dr Example', 'youtube' => 'https://youtu.be/dQw4w9WgXcQ', 'duration_min' => 30, 'approx_mb' => 90], $lead);
T::throws(static fn() => Quizzes::importQuestions($sid, "question,type,a,b,answer\nQ?,single,x,y,c\n", $lead), DomainError::class, 'an answer that is not an option is refused', 'Line 2');
$csv = "question,type,a,b,c,answer,points\n\"One, with a comma?\",single,yes,no,,a,1\nPick two,multi,x,y,z,a c,2\nExplain,short,,,,,2\n";
T::eq(3, Quizzes::importQuestions($sid, $csv, $lead), 'three questions imported');
$quiz = (int) Db::val('SELECT id FROM lms_quizzes WHERE expert_session_id = ?', [$sid]);

$before = (int) Db::val('SELECT COUNT(*) FROM lms_progress WHERE enrollment_id = ?', [$a['enrolment']]);
Quizzes::place($sid, $v, $track, 1, $lead);
Quizzes::place($sid, $v, $track, 1, $lead);
T::eq($before + 2, (int) Db::val('SELECT COUNT(*) FROM lms_progress WHERE enrollment_id = ?', [$a['enrolment']]), 'watch and quiz items are added once to a week already open');
T::eq(1, count(Quizzes::library($a['enrolment'])), 'the session shows in the library');

$now = $at('2027-02-09 08:00:00');
T::eq('watch_first', Quizzes::state($a['enrolment'], $quiz, $now)['closed'], 'quiz is closed before watching');
T::eq(50, Quizzes::watched($a['enrolment'], $sid, 50), 'half watched');
T::eq(50, Quizzes::watched($a['enrolment'], $sid, 10), 'watched percentage never goes down');
Quizzes::watched($a['enrolment'], $sid, 85);
T::eq(null, Quizzes::state($a['enrolment'], $quiz, $now)['closed'], 'opens at 80%');
T::eq('completed', Db::val("SELECT p.status FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id WHERE p.enrollment_id = ? AND i.kind = 'expert_video'", [$a['enrolment']]), 'watching completes the video item');

$q = Quizzes::questions($quiz);
$res = Quizzes::submit($a['enrolment'], $quiz, [$q[0]['id'] => 'a', $q[1]['id'] => ['c', 'a'], $q[2]['id'] => 'Because.'], $now);
T::eq(60.0, $res['score'], 'choice questions are marked at once (3 of 5 points)');
T::ok($res['needs_review'], 'written answer waits for staff');
T::throws(static fn() => Quizzes::submit($a['enrolment'], $quiz, [], $now), DomainError::class, 'one attempt only', 'already answered');
T::throws(static fn() => Quizzes::importQuestions($sid, $csv, $lead), DomainError::class, 'questions are fixed once answered');
T::throws(static fn() => Quizzes::unplace($sid, $v, $track, 1, $lead), DomainError::class, 'a started session cannot be removed from the week');

$attempt = (int) Db::val('SELECT id FROM lms_quiz_attempts WHERE enrollment_id = ?', [$a['enrolment']]);
T::throws(static fn() => Quizzes::grade($attempt, 3, $lead), DomainError::class, 'cannot award more than the written points');
Quizzes::grade($attempt, 1, $lead);
T::eq(80.0, (float) Db::val("SELECT p.score_pct FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id WHERE p.enrollment_id = ? AND i.kind = 'quiz'", [$a['enrolment']]), 'marking raises the score');

$later = $at('2027-03-01 00:00:00');
T::eq('past_due', Quizzes::state($b['enrolment'], $quiz, $later)['closed'], 'closes at the due date');
T::eq(0.0, Quizzes::summary($b['enrolment'], $later)['pct'], 'a missed quiz counts zero');
T::eq(80.0, Quizzes::summary($a['enrolment'], $later)['pct'], 'answered quiz average');

Scores::compute($cohort, 'interim', $lead);
T::eq(80.0, (float) Db::val('SELECT quiz_pct FROM lms_score_rows WHERE enrollment_id = ? ORDER BY run_id DESC LIMIT 1', [$a['enrolment']]), 'the score sheet uses LMS quizzes');
Scores::setQuiz($a['enrolment'], 90, 9, $lead);
Scores::compute($cohort, 'interim', $lead);
T::eq(90.0, (float) Db::val('SELECT quiz_pct FROM lms_score_rows WHERE enrollment_id = ? ORDER BY run_id DESC LIMIT 1', [$a['enrolment']]), 'a score entered by staff wins');

// pages
$s = Auth::createSession($a['user'], '203.0.113.5', 't');
$get = static fn(string $p) => App::handle(new Request('GET', $p, [], [], ['lms_session' => $s['token']], [], '203.0.113.5'));
$page = $get("/experts/$sid");
T::eq(200, $page->status, 'video page loads');
T::ok(str_contains($page->headers['Content-Security-Policy'], 'youtube-nocookie.com'), 'only the video page allows YouTube');
T::ok(!str_contains($get('/experts')->headers['Content-Security-Policy'], 'youtube'), 'the library page does not');
T::eq(200, $get("/quiz/$quiz")->status, 'quiz page loads');
T::ok(str_contains($get('/week/1')->body, "/experts/$sid"), 'the week page links to the session');
$json = App::handle(new Request('POST', '/api/progress/video', [], [], ['lms_session' => $s['token']], ['content-type' => 'application/json', 'x-csrf-token' => $s['csrf']], '203.0.113.5', json_encode(['session' => $sid, 'pct' => 100])));
T::eq(200, $json->status, 'progress API accepts the player');
T::eq(403, App::handle(new Request('GET', '/lead/experts', [], [], ['lms_session' => $s['token']], [], '203.0.113.5'))->status, 'learners cannot manage sessions');
$ls = Auth::createSession($lead, '203.0.113.6', 't');
foreach (['/lead/experts', "/lead/experts/$sid"] as $p) {
    $res = App::handle(new Request('GET', $p, [], [], ['lms_session' => $ls['token']], [], '203.0.113.6'));
    T::ok($res->status === 200 && !str_contains($res->body, 'style="'), "$p loads without inline styles");
}
Config::reset();
