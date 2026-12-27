<?php
declare(strict_types=1);

use Lms\Calendar;
use Lms\Catchups;
use Lms\Chat;
use Lms\Config;
use Lms\Db;
use Lms\DomainError;
use Lms\StaffTasks;
use Lms\Tests\Fixtures;
use Lms\Tests\T;

T::suite('Catch-ups: availability, poll, schedule, calendar file, reminders, attendance');

Config::set('LMS_BASE_URL', 'https://lms.ethioware.org');
$v = Fixtures::database();
// Cohort starts Monday 8 Feb 2027: Week 2 ends Saturday 20 Feb, Week 4 Saturday 6 Mar, Week 6 Saturday 20 Mar.
$cohort = Fixtures::cohort($v, ['medicine', 'software'], '2027-02-08', 'Catchup Cohort');
$lena = Fixtures::learner($cohort, 'medicine', 'lena@example.org', 'lena');
$omar = Fixtures::learner($cohort, 'medicine', 'omar@example.org', 'omar');
$dev = Fixtures::learner($cohort, 'software', 'dev@example.org', 'dev');
$out = Fixtures::learner(Fixtures::cohort($v, ['medicine'], '2027-04-05', 'Catchup Other'), 'medicine', 'out@example.org', 'out');
$edu = Fixtures::user('edu', 'edu@example.org', 'staff');
Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', ['Anteneh', $edu]);
Db::insert('lms_staff_roles', ['user_id' => $edu, 'role' => 'education_lead', 'granted_at' => Db::now()]);
$lead = Fixtures::user('lead', 'lead@example.org', 'staff');
Db::insert('lms_staff_roles', ['user_id' => $lead, 'role' => 'program_lead', 'granted_at' => Db::now()]);
$reason = static function (callable $fn): string {
    try {
        $fn();
        return 'no error';
    } catch (DomainError $e) {
        return $e->reason;
    }
};
$utc = new DateTimeZone('UTC');
$eat = static fn(string $s): DateTimeImmutable => Catchups::parseEat($s);
$now = new DateTimeImmutable('2027-02-15 08:00:00', $utc); // Monday of Week 2
$plan = Db::all('SELECT id, title, target_week, status FROM lms_catchups WHERE cohort_id = ? ORDER BY target_week', [$cohort]);

// ---- plan
T::eq([2, 4, 6], array_map('intval', array_column($plan, 'target_week')), 'a new cohort plans catch-ups for the end of Weeks 2, 4 and 6');
T::eq('Catch-up session 1', $plan[0]['title'], 'with numbered titles');
$k1 = (int) $plan[0]['id'];

// ---- time parsing
T::eq('2027-02-20 12:00:00', $eat('2027-02-20T15:00')->setTimezone($utc)->format('Y-m-d H:i:s'), 'times typed in Addis Ababa time are stored as UTC (3 hours earlier)');
T::eq('bad_time', $reason(fn() => $eat('20/02/2027 3pm')), 'other formats are refused with a hint');
T::eq('bad_time', $reason(fn() => $eat('2027-02-30T10:00')), 'impossible dates are refused');
T::eq('bad_time', $reason(fn() => $eat('2027-02-20T25:00')), 'and impossible hours');

// ---- availability
T::eq('not_host', $reason(fn() => Catchups::addWindow($lead, 6, null, '14:00', '18:00')), 'only the Education Lead sets availability');
T::eq('bad_window', $reason(fn() => Catchups::addWindow($edu, null, null, '14:00', '18:00')), 'a window needs a weekday or a date');
T::eq('bad_window', $reason(fn() => Catchups::addWindow($edu, 6, '2027-02-20', '14:00', '18:00')), 'but not both');
T::eq('bad_window', $reason(fn() => Catchups::addWindow($edu, 6, null, '18:00', '14:00')), 'the end must be after the start');
T::eq('bad_time', $reason(fn() => Catchups::addWindow($edu, 6, null, '2pm', '18:00')), 'times must look like 14:00');
$sat = Catchups::addWindow($edu, 6, null, '14:00', '18:00');        // Saturdays 14:00-18:00
Catchups::addWindow($edu, 5, null, '17:00', '19:00');               // Fridays 17:00-19:00
$blk = Catchups::addWindow($edu, null, '2027-02-20', '16:00', '17:00', true); // blocked on the 20th
T::ok(Catchups::isAvailable($edu, $eat('2027-02-20T14:00')->setTimezone($utc), 60), 'inside a weekly window is available');
T::ok(!Catchups::isAvailable($edu, $eat('2027-02-20T16:30')->setTimezone($utc), 60), 'a block removes that time');
T::ok(!Catchups::isAvailable($edu, $eat('2027-02-20T13:30')->setTimezone($utc), 60), 'starting before the window is not available');
T::ok(!Catchups::isAvailable($edu, $eat('2027-02-20T17:30')->setTimezone($utc), 60), 'running past the end of the window is not available');
T::ok(!Catchups::isAvailable($edu, $eat('2027-02-21T15:00')->setTimezone($utc), 60), 'a day with no window is not available');
T::ok(Catchups::isAvailable($edu, $eat('2027-02-27T14:00')->setTimezone($utc), 60), 'the next Saturday is available again (the block was one date only)');
T::ok(!Catchups::isAvailable($edu, $eat('2027-02-20T23:30')->setTimezone($utc), 60), 'a session crossing midnight is never available');
T::eq('not_yours', $reason(fn() => Catchups::removeWindow($lead, $sat)), 'only the owner (or an admin) removes a window');
Catchups::removeWindow($edu, $blk);
T::ok(Catchups::isAvailable($edu, $eat('2027-02-20T16:30')->setTimezone($utc), 60), 'removing the block frees the time');
Catchups::addWindow($edu, null, '2027-02-20', '16:00', '17:00', true);

// ---- suggestions
$sug = Catchups::suggest($edu, $k1, $now, 5);
$fmt = static fn(DateTimeImmutable $t): string => $t->setTimezone(Calendar::eat())->format('D H:i');
T::eq(['Sat 14:00', 'Sat 15:00', 'Sat 17:00', 'Fri 17:00', 'Fri 18:00'], array_map($fmt, $sug), 'suggestions start on the planned Saturday, skip the blocked hour, then use Friday');
T::eq([], Catchups::suggest($edu, $k1, new DateTimeImmutable('2027-03-01 00:00:00', $utc)), 'nothing is suggested once the week has passed');

// ---- poll
$slots = [$eat('2027-02-20T14:00'), $eat('2027-02-20T15:00'), $eat('2027-02-19T17:00')];
T::eq('slot_count', $reason(fn() => Catchups::openPoll($k1, array_slice($slots, 0, 2), $edu, $lead, $now)), 'a poll needs at least 3 times');
T::eq('host_busy', $reason(fn() => Catchups::openPoll($k1, [$eat('2027-02-20T14:00'), $eat('2027-02-20T15:00'), $eat('2027-02-20T20:00')], $edu, $lead, $now)), 'every time must be inside the Education Lead\'s availability');
T::eq('slot_past', $reason(fn() => Catchups::openPoll($k1, $slots, $edu, $lead, new DateTimeImmutable('2027-02-20 10:00:00', $utc))), 'times in the next two hours are refused');
T::eq('slot_duplicate', $reason(fn() => Catchups::openPoll($k1, [$eat('2027-02-20T14:00'), $eat('2027-02-20T14:00'), $eat('2027-02-20T15:00')], $edu, $lead, $now)), 'a time cannot be offered twice');
T::eq('not_host', $reason(fn() => Catchups::openPoll($k1, $slots, $lead, $lead, $now)), 'the host must be the Education Lead');
Catchups::openPoll($k1, $slots, $edu, $lead, $now);
$c = Catchups::get($k1);
T::eq('polling', $c['status'], 'the session is now polling');
T::eq('2027-02-17 08:00:00', $c['poll_closes_at'], 'voting closes 48 hours later');
T::eq(3, (int) Db::val('SELECT COUNT(*) FROM lms_catchup_slots WHERE catchup_id = ?', [$k1]), 'three times are stored');
T::ok((int) Db::val("SELECT COUNT(*) FROM lms_messages m JOIN lms_channels ch ON ch.id = m.channel_id WHERE ch.kind = 'announcements' AND ch.cohort_id = ? AND m.body LIKE '%Vote for a time%'", [$cohort]) === 1, 'an announcement tells the cohort to vote');
T::ok(str_contains((string) Db::val("SELECT m.body FROM lms_messages m JOIN lms_channels ch ON ch.id = m.channel_id WHERE ch.kind = 'announcements' AND ch.cohort_id = ?", [$cohort]), 'https://lms.ethioware.org/catchups/' . $k1), 'with a link to the session page');
T::eq(3, (int) Db::val("SELECT COUNT(*) FROM lms_notifications WHERE kind = 'announcement'"), 'and the three learners are notified');
[$s1, $s2, $s3] = array_map('intval', array_column(Db::all('SELECT id FROM lms_catchup_slots WHERE catchup_id = ? ORDER BY starts_at', [$k1]), 'id'));
// order by starts_at: Fri 19th 17:00, Sat 14:00, Sat 15:00
Catchups::vote($lena['user'], $s2, 'yes', $now);
Catchups::vote($lena['user'], $s3, 'maybe', $now);
Catchups::vote($lena['user'], $s2, 'yes', $now);
T::eq(2, (int) Db::val('SELECT COUNT(*) FROM lms_catchup_votes WHERE user_id = ?', [$lena['user']]), 'voting twice for a time keeps one vote');
Catchups::vote($lena['user'], $s2, 'no', $now);
T::eq('no', Db::val('SELECT answer FROM lms_catchup_votes WHERE user_id = ? AND slot_id = ?', [$lena['user'], $s2]), 'a vote can be changed');
Catchups::vote($lena['user'], $s2, 'yes', $now);
Catchups::vote($omar['user'], $s2, 'yes', $now);
Catchups::vote($omar['user'], $s1, 'no', $now);
Catchups::vote($dev['user'], $s2, 'maybe', $now);
Catchups::vote($dev['user'], $s3, 'yes', $now);
T::eq('bad_answer', $reason(fn() => Catchups::vote($dev['user'], $s1, 'perhaps', $now)), 'only yes, maybe or no are accepted');
T::eq('not_invited', $reason(fn() => Catchups::vote($out['user'], $s1, 'yes', $now)), 'learners of another cohort cannot vote');
T::eq('poll_closed', $reason(fn() => Catchups::vote($dev['user'], $s1, 'yes', new DateTimeImmutable('2027-02-17 08:00:01', $utc))), 'voting stops when the poll closes');
$t = Catchups::tally($k1);
T::eq($s2, $t[0]['id'], 'the best time (most "yes") is listed first');
T::eq([2, 1, 0], [$t[0]['yes'], $t[0]['maybe'], $t[0]['no']], 'with its counts');
T::eq(0, $t[0]['no_reply'], 'and nobody left to hear from');
$med = array_values(array_filter($t[0]['tracks'], fn($x) => str_starts_with($x['title'], 'Medicine')))[0];
T::eq([2, 0, 2], [$med['yes'], $med['maybe'], $med['total']], 'coverage is shown per track: both Medicine learners can come');
$soft = array_values(array_filter($t[0]['tracks'], fn($x) => !str_starts_with($x['title'], 'Medicine')))[0];
T::eq([0, 1, 1], [$soft['yes'], $soft['maybe'], $soft['total']], 'and the Software learner is only a "maybe"');

// ---- scheduling
$k2 = (int) $plan[1]['id'];
T::eq('bad_url', $reason(fn() => Catchups::schedule($k2, $eat('2027-03-06T14:00'), $edu, 'meet.google.com/abc', 60, $lead, '', false, $now)), 'the meeting link must be a full https link');
T::eq('bad_url', $reason(fn() => Catchups::schedule($k2, $eat('2027-03-06T14:00'), $edu, 'javascript:alert(1)', 60, $lead, '', false, $now)), 'including never a javascript: link');
T::eq('in_past', $reason(fn() => Catchups::schedule($k2, $eat('2027-02-01T14:00'), $edu, 'https://meet.google.com/x', 60, $lead, '', false, $now)), 'a time in the past is refused');
T::eq('host_busy', $reason(fn() => Catchups::schedule($k2, $eat('2027-03-06T10:00'), $edu, 'https://meet.google.com/x', 60, $lead, '', false, $now)), 'a time outside availability is refused');
T::eq('bad_duration', $reason(fn() => Catchups::schedule($k2, $eat('2027-03-06T14:00'), $edu, 'https://meet.google.com/x', 5, $lead, '', false, $now)), 'a 5-minute session is refused');
Catchups::schedule($k2, $eat('2027-03-06T10:00'), $edu, 'https://meet.google.com/x-y-z', 60, $lead, 'Bring your questions', true, $now);
$c2 = Catchups::get($k2);
T::eq('2027-03-06 07:00:00', $c2['starts_at'], 'the Program Lead can schedule outside availability after confirming with the Education Lead (10:00 Addis Ababa is 07:00Z)');
T::eq('scheduled', $c2['status'], 'status is scheduled');
T::eq('already_scheduled', $reason(fn() => Catchups::openPoll($k2, $slots, $edu, $lead, $now)), 'a scheduled session cannot be polled again');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_notifications WHERE user_id = ? AND kind = 'catchup_host'", [$edu]), 'the Education Lead is notified they are hosting');
T::eq(0, (int) Db::val('SELECT ics_sequence FROM lms_catchups WHERE id = ?', [$k2]), 'the first version of the calendar entry is SEQUENCE 0');
Catchups::schedule($k2, $eat('2027-03-06T14:00'), $edu, 'https://meet.google.com/x-y-z', 60, $lead, '', false, $now);
T::eq(1, (int) Db::val('SELECT ics_sequence FROM lms_catchups WHERE id = ?', [$k2]), 'moving it raises the SEQUENCE so calendars update the same event');
T::ok(str_contains((string) Db::val("SELECT body FROM lms_messages ORDER BY id DESC LIMIT 1"), 'has changed'), 'and the cohort is told it changed');
// schedule from the poll
Catchups::schedule($k1, $eat('2027-02-20T14:00'), $edu, 'https://meet.google.com/abc-defg-hij', 60, $lead, '', false, $now);
T::ok(Catchups::get($k1)['status'] === 'scheduled' && Catchups::get($k1)['poll_closes_at'] === null, 'choosing the winning time schedules the session and ends the poll');

// ---- calendar file
$ics = Catchups::ics($k1);
T::ok(str_starts_with($ics, "BEGIN:VCALENDAR\r\n") && str_ends_with($ics, "END:VCALENDAR\r\n"), 'the calendar file is a VCALENDAR with CRLF line endings');
T::ok(str_contains($ics, "DTSTART:20270220T110000Z\r\n") && str_contains($ics, "DTEND:20270220T120000Z\r\n"), 'times are in UTC: 14:00 Addis Ababa is 11:00Z');
T::ok(str_contains($ics, 'SUMMARY:Catch-up session 1') && str_contains($ics, 'LOCATION:https://meet.google.com/abc-defg-hij') && str_contains($ics, 'STATUS:CONFIRMED'), 'with title, meeting link and status');
T::ok(preg_match('/^UID:catchup-\d+-[a-f0-9]{8}@lms\.ethioware\.org\r$/m', $ics) === 1, 'and a stable unique id');
foreach (explode("\r\n", $ics) as $line) {
    if (strlen($line) > 75) {
        T::ok(false, 'no calendar line is longer than 75 octets');
        break;
    }
}
Db::exec("UPDATE lms_catchups SET title = ? WHERE id = ?", ['Catch-up, with; special\\chars እንኳን ደህና መጡ ' . str_repeat('x', 90), $k1]);
$ics2 = Catchups::ics($k1);
T::ok(str_contains($ics2, 'SUMMARY:Catch-up\, with\; special\\\\chars'), 'commas, semicolons and backslashes are escaped');
T::eq(1, preg_match('//u', $ics2), 'long lines with Amharic text fold without breaking a character');
$unfolded = str_replace("\r\n ", '', $ics2);
T::ok(str_contains($unfolded, 'እንኳን ደህና መጡ'), 'and unfold back to the original text');
Db::exec("UPDATE lms_catchups SET title = 'Catch-up session 1' WHERE id = ?", [$k1]);
T::eq('not_scheduled', $reason(fn() => Catchups::ics((int) $plan[2]['id'])), 'a session without a time has no calendar file');

// ---- questions and RSVP
$q1 = Catchups::ask($lena['user'], $k1, "  How do I   join the Khan class?  ");
$q2 = Catchups::ask($omar['user'], $k1, 'What counts as a late submission?');
T::eq('How do I join the Khan class?', Db::val('SELECT body FROM lms_catchup_questions WHERE id = ?', [$q1]), 'questions are tidied');
T::eq('empty', $reason(fn() => Catchups::ask($lena['user'], $k1, '  ')), 'an empty question is refused');
T::eq('too_long', $reason(fn() => Catchups::ask($lena['user'], $k1, str_repeat('a', Catchups::MAX_QUESTION + 1))), 'a very long one too');
T::eq('not_invited', $reason(fn() => Catchups::ask($out['user'], $k1, 'hello?')), 'other cohorts cannot ask');
Catchups::upvote($omar['user'], $q1);
Catchups::upvote($omar['user'], $q1);
Catchups::upvote($dev['user'], $q1);
T::eq(2, (int) Db::val('SELECT upvotes FROM lms_catchup_questions WHERE id = ?', [$q1]), 'each person can upvote a question once');
T::eq('own_question', $reason(fn() => Catchups::upvote($lena['user'], $q1)), 'but not their own');
$qs = Catchups::questions($k1, $omar['user']);
T::eq([$q1, $q2], array_column($qs, 'id'), 'the agenda lists the most upvoted question first');
T::ok($qs[0]['voted'] && !$qs[1]['voted'] && $qs[1]['mine'], 'and tells the viewer what they voted for and asked');
T::eq('Test L.', $qs[0]['author'], 'authors are shown as first name and last initial');
Catchups::markQuestion($edu, $q1, true);
T::eq([$q2, $q1], array_column(Catchups::questions($k1), 'id'), 'answered questions move down the list');
T::eq('staff_only', $reason(fn() => Catchups::markQuestion($lena['user'], $q2, true)), 'learners cannot mark questions answered');
T::eq('not_scheduled', $reason(fn() => Catchups::rsvp($lena['user'], (int) $plan[2]['id'], 'going')), 'RSVP opens once the time is fixed');
Catchups::rsvp($lena['user'], $k1, 'going');
Catchups::rsvp($lena['user'], $k1, 'not_going');
Catchups::rsvp($omar['user'], $k1, 'going');
T::eq([$lena['enrolment'] => 'not_going', $omar['enrolment'] => 'going'], Catchups::rsvps($k1), 'an RSVP can be changed');
T::eq('not_invited', $reason(fn() => Catchups::rsvp($out['user'], $k1, 'going')), 'outsiders cannot RSVP');

// ---- cron: tasks and reminders
$tick = Catchups::cronTick(new DateTimeImmutable('2027-02-18 10:00:00', $utc)); // 49 h before the Saturday session
T::eq(0, $tick['reminders'], 'no reminder more than 24 hours ahead');
T::eq(0, (int) Db::val("SELECT COUNT(*) FROM lms_staff_tasks WHERE kind = 'catchup_schedule'"), 'no scheduling task yet: the only session without a time is more than two weeks away');
$tick = Catchups::cronTick(new DateTimeImmutable('2027-02-19 12:00:00', $utc)); // 23 h before 11:00Z on the 20th
T::eq(4, $tick['reminders'], 'at 24 hours the three learners and the host are reminded');
$tick = Catchups::cronTick(new DateTimeImmutable('2027-02-19 12:05:00', $utc));
T::eq(0, $tick['reminders'], 'the cron run five minutes later sends nothing again');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_email_outbox WHERE dedupe_key = ?", ["catchup_rem24-$k1-0-{$lena['user']}"]), 'one email per person');
$tick = Catchups::cronTick(new DateTimeImmutable('2027-02-20 10:15:00', $utc));
T::eq(4, $tick['reminders'], 'and again one hour before');
T::eq(0, Catchups::cronTick(new DateTimeImmutable('2027-02-20 10:20:00', $utc))['reminders'], 'once only');
Db::exec('UPDATE lms_catchups SET ics_sequence = 3 WHERE id = ?', [$k1]);
T::eq(4, Catchups::cronTick(new DateTimeImmutable('2027-02-20 10:30:00', $utc))['reminders'], 'a rescheduled session is reminded again for its new time');

// poll-close task
$k3 = (int) $plan[2]['id'];
Catchups::openPoll($k3, [$eat('2027-03-20T14:00'), $eat('2027-03-20T15:00'), $eat('2027-03-20T16:00')], $edu, $lead, new DateTimeImmutable('2027-03-10 08:00:00', $utc));
$tick = Catchups::cronTick(new DateTimeImmutable('2027-03-12 09:00:00', $utc));
T::ok($tick['polls_closed'] === 1 && (int) Db::val("SELECT COUNT(*) FROM lms_staff_tasks WHERE kind = 'catchup_poll_closed'") === 1, 'when a poll closes the Program Lead gets a task');
Catchups::cronTick(new DateTimeImmutable('2027-03-12 09:05:00', $utc));
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_staff_tasks WHERE kind = 'catchup_poll_closed'"), 'and only one');
T::ok((int) Db::val("SELECT COUNT(*) FROM lms_staff_tasks WHERE kind = 'catchup_schedule' AND dedupe_key = ?", ["catchup-sched-$k3"]) === 1, 'the unscheduled Week 6 session appears on Today once it is two weeks away');

// ---- after the session
T::eq('not_started', $reason(fn() => Catchups::finish($k1, $lead, [$lena['enrolment']], '', '', new DateTimeImmutable('2027-02-20 10:00:00', $utc))), 'a session cannot be marked held before it starts');
$after = new DateTimeImmutable('2027-02-20 13:00:00', $utc);
Catchups::cronTick($after);
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_staff_tasks WHERE dedupe_key = ? AND done_at IS NULL", ["catchup-after-$k1"]), 'after it ends there is a task to mark attendance');
T::eq('bad_url', $reason(fn() => Catchups::finish($k1, $lead, [], 'ftp://x', '', $after)), 'recording links must be https');
Catchups::finish($k1, $lead, [$lena['enrolment'], $omar['enrolment'], 99999], 'https://youtu.be/abc', 'We covered extensions.', $after);
T::eq('held', Catchups::get($k1)['status'], 'the session is held');
T::eq([1, 1, 0], array_map(fn($r) => (int) $r['attended'], Db::all('SELECT attended FROM lms_catchup_attendance WHERE catchup_id = ? ORDER BY enrollment_id', [$k1])), 'attendance records who came (and ignores ids that are not invited)');
T::eq('not_going', Db::val('SELECT rsvp FROM lms_catchup_attendance WHERE catchup_id = ? AND enrollment_id = ?', [$k1, $lena['enrolment']]), 'RSVPs are kept alongside attendance');
T::eq(0, (int) Db::val("SELECT COUNT(*) FROM lms_staff_tasks WHERE dedupe_key = ? AND done_at IS NULL", ["catchup-after-$k1"]), 'the follow-up task is done');
Catchups::finish($k1, $lead, [$lena['enrolment']], 'https://youtu.be/abc2', '', $after);
T::eq('https://youtu.be/abc2', Catchups::get($k1)['recording_url'], 'the recording link can be corrected later');
T::eq('catchup_closed', $reason(fn() => Catchups::cancel($k1, $lead)), 'a held session cannot be cancelled');
T::eq('catchup_closed', $reason(fn() => Catchups::ask($lena['user'], $k1, 'too late?')), 'or take new questions');

// ---- cancel
$extra = Catchups::create($cohort, 'Extra Medicine session', 7, (int) Db::val("SELECT id FROM lms_tracks WHERE slug = 'medicine'"), $lead);
T::eq('wrong_track', $reason(fn() => Catchups::create($cohort, 'Law session', 7, (int) Db::val("SELECT id FROM lms_tracks WHERE slug = 'law'"), $lead)), 'a session for a track the cohort does not run is refused');
T::eq(2, count(Catchups::learners(Catchups::get($extra))), 'a track session invites only that track');
T::eq(false, Catchups::isInvited($dev['user'], Catchups::get($extra)), 'not the other track');
Catchups::schedule($extra, $eat('2027-03-27T14:00'), $edu, 'https://meet.google.com/q-r-s', 60, $lead, '', false, $now);
Catchups::cancel($extra, $lead, 'Host unwell');
T::eq('cancelled', Catchups::get($extra)['status'], 'a scheduled session can be cancelled');
T::ok(str_contains(Catchups::ics($extra), 'STATUS:CANCELLED') && str_contains(Catchups::ics($extra), 'SEQUENCE:1'), 'its calendar file now says cancelled with a higher SEQUENCE');
T::ok(str_contains((string) Db::val('SELECT body FROM lms_messages ORDER BY id DESC LIMIT 1'), 'has been cancelled. Host unwell'), 'and the cohort is told why');

// ---- replanning
Db::exec("UPDATE lms_cohorts SET catchup_interval_days = 7 WHERE id = ?", [$cohort]);
Lms\Cohorts::planCatchups($cohort);
T::ok((int) Db::val("SELECT COUNT(*) FROM lms_catchups WHERE cohort_id = ? AND status = 'planned'", [$cohort]) >= 1, 'replanning only touches sessions that are not scheduled yet');
T::eq('held', Db::val('SELECT status FROM lms_catchups WHERE id = ?', [$k1]), 'a held session is untouched by replanning');
Config::reset();
