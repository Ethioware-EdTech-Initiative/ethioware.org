<?php
declare(strict_types=1);

use Lms\Calendar;
use Lms\Cohorts;
use Lms\Db;
use Lms\DomainError;
use Lms\Progress;
use Lms\ReleaseWeeks;
use Lms\StaffTasks;
use Lms\Tests\Fixtures;
use Lms\Tests\T;

T::suite('Cohorts, enrolment and weekly release');

$v = Fixtures::database();
T::throws(static fn() => Cohorts::create('Bad', $v, '2027-02-09', ['law']), DomainError::class, 'a cohort must start on a Monday', 'not_monday');
T::throws(static fn() => Cohorts::create('Bad', $v, '2027-02-08', ['astrology']), DomainError::class, 'unknown track refused', 'no_track');

$cohort = Cohorts::create('Feb 2027 Cohort', $v, '2027-02-08', ['medicine', 'law']);
T::eq(8, (int) Db::val('SELECT COUNT(*) FROM lms_cohort_weeks WHERE cohort_id = ?', [$cohort]), 'eight calendar weeks created');
T::eq(3, (int) Db::val("SELECT COUNT(*) FROM lms_catchups WHERE cohort_id = ? AND status = 'planned'", [$cohort]), 'three fortnightly catch-ups planned');
T::eq([2, 4, 6], array_map('intval', array_column(Db::all('SELECT target_week FROM lms_catchups WHERE cohort_id = ? ORDER BY id', [$cohort]), 'target_week')), 'catch-ups target Weeks 2, 4, 6');
T::throws(static fn() => Cohorts::create('Feb 2027 Cohort', $v, '2027-02-08', ['law']), DomainError::class, 'duplicate cohort name refused', 'duplicate_name');

// re-planning keeps the number sensible when the interval changes
Db::exec('UPDATE lms_cohorts SET catchup_interval_days = 7 WHERE id = ?', [$cohort]);
T::eq(5, Cohorts::planCatchups($cohort), 'weekly interval re-plans five sessions');
Db::exec('UPDATE lms_cohorts SET catchup_interval_days = 14 WHERE id = ?', [$cohort]);
T::eq(3, Cohorts::planCatchups($cohort), 'back to every 2 weeks: three sessions');

// status rules
Db::exec('UPDATE lms_curriculum_versions SET approved_at = NULL WHERE id = ?', [$v]);
T::throws(static fn() => Cohorts::setStatus($cohort, 'enrolling'), DomainError::class, 'a cohort cannot open on an unapproved curriculum', 'curriculum_not_approved');
Db::exec('UPDATE lms_curriculum_versions SET approved_at = ? WHERE id = ?', [Db::now(), $v]);
Cohorts::setStatus($cohort, 'enrolling');
T::throws(static fn() => Cohorts::setStatus($cohort, 'draft'), DomainError::class, 'status cannot go backwards', 'backwards');

// THE hard rule: no enrolment before a verified payment
$staff = Fixtures::user('staff1', 'pl@example.org', 'staff');
$pay = Cohorts::recordPayment('Abel Test', 'abel@example.org', ['medicine']);
T::throws(static fn() => Cohorts::enrol($cohort, 'medicine', $pay), DomainError::class, 'cannot enrol on an unverified payment', 'payment_not_verified');
Cohorts::verifyPayment($pay, $staff);
T::throws(static fn() => Cohorts::enrol($cohort, 'law', $pay), DomainError::class, 'payment must cover the track', 'track_not_paid');
$enrol = Cohorts::enrol($cohort, 'medicine', $pay, $staff);
T::ok($enrol > 0, 'enrolled after verification');
T::throws(static fn() => Cohorts::enrol($cohort, 'medicine', $pay), DomainError::class, 'one seat per email per track', 'already_enrolled');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_email_outbox WHERE dedupe_key = ?", ["invite-$enrol"]), 'invitation email queued once');
T::throws(static fn() => Cohorts::verifyPayment($pay, $staff), DomainError::class, 'a payment cannot be verified twice', 'cannot_verify');

// signing in links the seat; no rows before the cohort runs
$abel = Fixtures::user('abel', 'abel@example.org');
T::eq(1, Cohorts::claimInvitations($abel, 'Abel@Example.org'), 'a verified email (any case) claims the invitation');
T::eq('active', Db::val('SELECT status FROM lms_enrollments WHERE id = ?', [$enrol]), 'seat becomes active on sign-in');
T::eq(0, Cohorts::claimInvitations($abel, 'abel@example.org'), 'claiming twice does nothing');
T::eq(0, (int) Db::val('SELECT COUNT(*) FROM lms_progress'), 'no progress rows before the cohort runs');
T::eq(0, Cohorts::claimInvitations(Fixtures::user('stranger', 'x@example.org'), 'x@example.org'), 'a stranger claims nothing');

// start the cohort and release weeks
Cohorts::setStatus($cohort, 'running');
$utc = new DateTimeZone('UTC');
$at = static fn(string $t) => new DateTimeImmutable($t, $utc);

$r = ReleaseWeeks::run($at('2027-02-07 20:00:00')); // Sunday 23:00 EAT, one hour before Week 1
T::eq(0, $r['released'], 'nothing released before Monday 00:00 EAT');

$r = ReleaseWeeks::run($at('2027-02-07 21:00:00')); // Monday 00:00 EAT
T::eq(1, $r['released'], 'Week 1 released at Monday 00:00 EAT');
$w1 = Progress::weekItems($enrol, 1);
T::eq(1, count($w1), 'Week 1 is the Internet Safety unit');
T::eq('2027-02-14 20:59:00', Db::val('SELECT due_at FROM lms_progress WHERE enrollment_id = ?', [$enrol]), 'due Sunday 23:59 EAT');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_notifications WHERE user_id = ? AND kind = 'week_released'", [$abel]), 'learner notified');

$again = ReleaseWeeks::run($at('2027-02-07 21:05:00'));
T::eq(0, $again['released'], 're-running the job releases nothing twice');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_notifications WHERE user_id = ? AND kind = 'week_released'", [$abel]), 'no duplicate notification');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_email_outbox WHERE dedupe_key LIKE 'week-%'"), 'one Monday email queued');

// missed cron runs catch up: three weeks pass at once
$r = ReleaseWeeks::run($at('2027-02-22 00:00:00'));
T::eq(2, $r['released'], 'Weeks 2 and 3 released after a missed run');
$med2 = Progress::weekItems($enrol, 2);
T::eq(3, count($med2), 'Medicine Week 2 has its three biology units');
T::eq(0, (int) Db::val('SELECT COUNT(*) FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id WHERE i.week_no > 3'), 'future weeks have no rows yet');

// a learner who joins late gets every released week at once, already overdue where applicable
$pay2 = Cohorts::recordPayment('Late Joiner', 'late@example.org', ['medicine']);
Cohorts::verifyPayment($pay2, $staff);
$lateEnrol = Cohorts::enrol($cohort, 'medicine', $pay2);
$late = Fixtures::user('late', 'late@example.org');
Cohorts::claimInvitations($late, 'late@example.org');
T::eq(1 + 3 + 3, (int) Db::val('SELECT COUNT(*) FROM lms_progress WHERE enrollment_id = ?', [$lateEnrol]), 'late joiner gets Weeks 1-3 rows immediately');
$overdue = Progress::overdue($lateEnrol, '2027-02-22 00:00:00');
T::eq(4, count($overdue), 'overdue = the Week 1 unit and the three Week 2 units');
T::eq(1, (int) $overdue[0]['week_no'], 'oldest overdue first');

// cohort-wide extension is honoured by rows created later
$ext = \Lms\Extensions::cohortWide($cohort, null, 4, '2027-03-09 20:59:00', $staff, 'test');
$r = ReleaseWeeks::run($at('2027-03-01 00:00:00')); // Week 4 opens
T::eq('2027-03-09 20:59:00', Db::val('SELECT p.due_at FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id WHERE p.enrollment_id = ? AND i.week_no = 4 LIMIT 1', [$enrol]), 'a cohort-wide extension applies to a week released afterwards');

// staff tasks: generated once per key
$n1 = StaffTasks::generate($at('2027-02-24 06:00:00'));
$n2 = StaffTasks::generate($at('2027-02-24 07:00:00'));
T::ok($n1 > 0, 'staff tasks are generated');
T::eq(0, $n2, 'running the generator again creates no duplicates');
T::ok((int) Db::val("SELECT COUNT(*) FROM lms_staff_tasks WHERE kind = 'ka_brief'") === 2, 'a Khan setup task per track until ticked off');
