<?php
declare(strict_types=1);

use Lms\Calendar;
use Lms\Cohorts;
use Lms\Db;
use Lms\DomainError;
use Lms\Extensions;
use Lms\Progress;
use Lms\ReleaseWeeks;
use Lms\StaffTasks;
use Lms\Tests\Fixtures;
use Lms\Tests\T;

T::suite('Extensions: one self-service per learner, then requests');

$v = Fixtures::database();
$cohort = Fixtures::cohort($v, ['medicine']);
$utc = new DateTimeZone('UTC');
$at = static fn(string $t) => new DateTimeImmutable($t, $utc);
$a = Fixtures::learner($cohort, 'medicine', 'a@example.org', 'a');
$b = Fixtures::learner($cohort, 'medicine', 'b@example.org', 'b');
$staff = (int) Db::val("SELECT id FROM lms_users WHERE subject = 'staff-fixture'");

ReleaseWeeks::run($at('2027-02-22 00:00:00')); // Weeks 1-3 are open
$dueW2 = static fn(int $enrol) => Db::val('SELECT MIN(p.due_at) FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id WHERE p.enrollment_id = ? AND i.week_no = 2', [$enrol]);
T::eq('2027-02-21 20:59:00', $dueW2($a['enrolment']), 'Week 2 originally due Sunday 21 Feb 23:59 EAT');

// not yet released / not covered
T::throws(static fn() => Extensions::selfService($a['enrolment'], 4, $at('2027-02-23 08:00:00')), DomainError::class, 'a week that has not opened cannot be extended', 'week_not_released');
T::throws(static fn() => Extensions::selfService($a['enrolment'], 1, $at('2027-02-23 08:00:00')), DomainError::class, 'Week 1 is a settling-in week: the button starts after it', 'week_not_covered');
T::throws(static fn() => Extensions::selfService($a['enrolment'], 7, $at('2027-02-23 08:00:00')), DomainError::class, 'the capstone week is not covered by the button', 'week_not_covered');
T::throws(static fn() => Extensions::request($a['enrolment'], 2, 3, 'busy'), DomainError::class, 'a request is refused while the one-tap extension is unused', 'use_button_first');

// happy path: overdue learner still gets the full period
$res = Extensions::selfService($a['enrolment'], 2, $at('2027-02-22 09:00:00'), $a['user']);
T::eq('2027-02-26 09:00:00', $res['new_due_at'], 'already overdue: now + 4 days (the cohort default)');
T::eq(3, $res['items'], 'the three unfinished Week 2 items moved');
T::eq('2027-02-26 09:00:00', $dueW2($a['enrolment']), 'learner due dates were written');
T::ok(Db::val('SELECT self_extension_used_at FROM lms_enrollments WHERE id = ?', [$a['enrolment']]) !== null, 'enrolment records the use');
T::eq('approved', Db::val("SELECT status FROM lms_extension_requests WHERE id = ?", [$res['request_id']]), 'recorded as an approved self-service request');
T::eq(null, Db::val('SELECT decided_by FROM lms_extension_requests WHERE id = ?', [$res['request_id']]), 'no staff decision involved');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_notifications WHERE user_id = ? AND kind = 'extension_decided'", [$a['user']]), 'learner is told the new date');
T::eq('2027-02-21 20:59:00', $dueW2($b['enrolment']), 'another learner is untouched');

// one only
T::throws(static fn() => Extensions::selfService($a['enrolment'], 3, $at('2027-02-22 10:00:00')), DomainError::class, 'the second use is refused (friendly check)', 'already_used');

// the database is the real guard: even if the friendly check is bypassed (two tabs, two phones) the second insert fails
Db::exec('UPDATE lms_enrollments SET self_extension_used_at = NULL WHERE id = ?', [$a['enrolment']]);
$due3before = Db::val('SELECT MIN(p.due_at) FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id WHERE p.enrollment_id = ? AND i.week_no = 3', [$a['enrolment']]);
T::throws(static fn() => Extensions::selfService($a['enrolment'], 3, $at('2027-02-22 10:00:00')), DomainError::class, 'a race for the second use is stopped by the unique key', 'already_used');
T::eq($due3before, Db::val('SELECT MIN(p.due_at) FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id WHERE p.enrollment_id = ? AND i.week_no = 3', [$a['enrolment']]), 'and nothing moved (the transaction rolled back)');
Db::exec('UPDATE lms_enrollments SET self_extension_used_at = ? WHERE id = ?', ['2027-02-22 09:00:00', $a['enrolment']]);

// after the one-tap extension a normal request is allowed, validated, and decided by staff
T::throws(static fn() => Extensions::request($a['enrolment'], 3, 0, 'x'), DomainError::class, 'days must be 1 to 14', 'bad_days');
T::throws(static fn() => Extensions::request($a['enrolment'], 3, 3, '  '), DomainError::class, 'a reason is required', 'reason_required');
$req = Extensions::request($a['enrolment'], 3, 3, 'Exams this week');
T::eq('pending', Db::val('SELECT status FROM lms_extension_requests WHERE id = ?', [$req]), 'request waits for the Program Lead');
Extensions::decide($req, true, $staff, 4, $at('2027-02-23 08:00:00'));
T::eq('approved', Db::val('SELECT status FROM lms_extension_requests WHERE id = ?', [$req]), 'approved');
T::eq('2027-03-04 20:59:00', Db::val('SELECT MIN(p.due_at) FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id WHERE p.enrollment_id = ? AND i.week_no = 3', [$a['enrolment']]), 'Week 3 moved by the days the Program Lead chose (28 Feb 20:59 + 4 days)');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_staff_tasks WHERE kind = 'ka_due_date'"), 'optional Khan task queued');
T::throws(static fn() => Extensions::decide($req, false, $staff), DomainError::class, 'a request is decided once', 'not_pending');
$req2 = Extensions::request($a['enrolment'], 2, 2, 'Still behind');
Extensions::decide($req2, false, $staff);
T::eq('declined', Db::val('SELECT status FROM lms_extension_requests WHERE id = ?', [$req2]), 'declined');

// the capstone cap: an extension never runs past Sunday 23:59 EAT of Week 7
$late = Fixtures::learner($cohort, 'medicine', 'c@example.org', 'c');
ReleaseWeeks::run($at('2027-03-15 00:00:00'));
ReleaseWeeks::run($at('2027-03-22 00:00:00')); // Week 6 opens (8 Feb + 35 days = 15 Mar is Week 6)
$cap = Db::val('SELECT due_at FROM lms_cohort_weeks WHERE cohort_id = ? AND week_no = 7', [$cohort]);
T::eq('2027-03-28 20:59:00', $cap, 'Week 7 deadline is Sunday 28 Mar 23:59 EAT');
Db::exec("UPDATE lms_progress SET due_at = '2027-03-27 12:00:00' WHERE enrollment_id = ? AND status <> 'completed'", [$late['enrolment']]);
$res = Extensions::selfService($late['enrolment'], 2, $at('2027-03-26 08:00:00'));
T::eq($cap, $res['new_due_at'], 'clamped to the capstone deadline');

// cap reached: no room left -> friendly refusal that points to the request flow
$d = Fixtures::learner($cohort, 'medicine', 'd@example.org', 'd');
Db::exec("UPDATE lms_progress SET due_at = '2027-03-28 20:30:00' WHERE enrollment_id = ?", [$d['enrolment']]);
T::throws(static fn() => Extensions::selfService($d['enrolment'], 2, $at('2027-03-27 08:00:00')), DomainError::class, 'no room before the capstone deadline = refused with guidance', 'cap_reached');
T::eq(null, Db::val('SELECT self_extension_used_at FROM lms_enrollments WHERE id = ?', [$d['enrolment']]), 'a refusal does not burn the learner\'s one extension');

// finished work cannot be extended
$e = Fixtures::learner($cohort, 'medicine', 'e@example.org', 'e');
Db::exec("UPDATE lms_progress SET status = 'completed' WHERE enrollment_id = ?", [$e['enrolment']]);
T::throws(static fn() => Extensions::selfService($e['enrolment'], 2, $at('2027-03-22 08:00:00')), DomainError::class, 'nothing to extend when the week is finished', 'nothing_to_extend');

// staff can grant another; history is kept
$before = (int) Db::val('SELECT COUNT(*) FROM lms_extension_requests WHERE enrollment_id = ? AND source = ?', [$a['enrolment'], 'self_service']);
Extensions::grantAnother($a['enrolment'], $staff);
T::eq(null, Db::val('SELECT self_extension_used_at FROM lms_enrollments WHERE id = ?', [$a['enrolment']]), 'staff can reset the slot');
$res = Extensions::selfService($a['enrolment'], 3, $at('2027-03-01 08:00:00'));
T::eq($before + 1, (int) Db::val('SELECT COUNT(*) FROM lms_extension_requests WHERE enrollment_id = ? AND source = ?', [$a['enrolment'], 'self_service']), 'the old self-service row stays on record');

// clusters: three learners using their extension on the same week flags it
$cohort2 = Fixtures::cohort($v, ['law'], '2027-05-03', 'May 2027 Cohort');
$ls = [];
foreach (['x', 'y', 'z'] as $s) {
    $ls[$s] = Fixtures::learner($cohort2, 'law', "$s@example.org", "l$s");
}
ReleaseWeeks::run($at('2027-05-11 00:00:00'));
foreach ($ls as $l) {
    Extensions::selfService($l['enrolment'], 2, $at('2027-05-11 09:00:00'));
}
$cl = Extensions::clusteredWeeks($cohort2);
T::eq(1, count($cl), 'three learners on Week 2 form a cluster');
T::eq(3, (int) $cl[0]['learners'], 'with three learners');
StaffTasks::generate($at('2027-05-12 06:00:00'));
T::ok((int) Db::val("SELECT COUNT(*) FROM lms_staff_tasks WHERE kind = 'extension_queue' AND cohort_id = ?", [$cohort2]) === 1, 'Program Lead is nudged towards a cohort-wide extension');
T::ok((int) Db::val("SELECT COUNT(*) FROM lms_staff_tasks WHERE kind = 'ka_due_date_batch' AND cohort_id = ?", [$cohort2]) === 1, 'one batched optional Khan task, not one per learner');
$n = Extensions::cohortWide($cohort2, null, 2, '2027-05-25 20:59:00', $staff, 'Week 2 was heavy');
T::eq(3, $n, 'cohort-wide extension reaches all three learners');
T::eq('2027-05-25 20:59:00', Db::val('SELECT MAX(p.due_at) FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id WHERE p.enrollment_id = ? AND i.week_no = 2', [$ls['x']['enrolment']]), 'their Week 2 due date moved to the cohort-wide date');

// a cohort-wide date earlier than someone's own (self-extended) due date never shortens it
$n = Extensions::cohortWide($cohort2, null, 2, '2027-05-18 20:59:00', $staff, 'earlier date');
T::eq(0, $n, 'a cohort-wide date earlier than personal due dates changes nobody');
T::eq('2027-05-25 20:59:00', Db::val('SELECT MAX(p.due_at) FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id WHERE p.enrollment_id = ? AND i.week_no = 2', [$ls['x']['enrolment']]), 'and no personal due date was shortened');
