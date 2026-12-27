<?php
declare(strict_types=1);

use Lms\Calendar;
use Lms\Tests\T;

T::suite('Calendar');

// Feb 2027 cohort starts Monday 8 Feb 2027. Monday 00:00 EAT = Sunday 21:00 UTC.
$w = Calendar::cohortWeeks('2027-02-08');
T::eq('2027-02-07 21:00:00', $w[1]['opens_at'], 'Week 1 opens Monday 00:00 EAT (Sunday 21:00 UTC)');
T::eq('2027-02-14 20:59:00', $w[1]['due_at'], 'Week 1 due Sunday 23:59 EAT (20:59 UTC)');
T::eq('2027-02-14 21:00:00', $w[2]['opens_at'], 'Week 2 opens exactly when Week 1 ends');
T::eq(8, count($w), 'a cohort has 8 weeks');
T::eq('2027-04-04 20:59:00', $w[8]['due_at'], 'Week 8 due Sunday 4 Apr 2027 (Week 8 Monday is 29 Mar; crosses a month end)');
T::ok(Calendar::isMonday('2027-02-08') && !Calendar::isMonday('2027-02-09'), 'Monday check');

// cross-year cohort (Dec start)
$cy = Calendar::cohortWeeks('2026-12-14');
T::eq('2026-12-20 20:59:00', $cy[1]['due_at'], 'cross-year: week 1 due');
T::eq('2027-01-03 20:59:00', $cy[3]['due_at'], 'cross-year: week 3 due is in the new year');

// weekAt
$start = '2027-02-08';
$at = fn(string $t) => Calendar::weekAt($start, new DateTimeImmutable($t, new DateTimeZone('UTC')));
T::eq(0, $at('2027-02-07 20:59:59'), 'one second before Week 1 = 0');
T::eq(1, $at('2027-02-07 21:00:00'), 'Week 1 starts at 21:00 UTC Sunday');
T::eq(1, $at('2027-02-14 20:59:59'), 'last second of Week 1');
T::eq(2, $at('2027-02-14 21:00:00'), 'Week 2 begins');
T::eq(9, $at('2027-06-01 00:00:00'), 'after Week 8 = 9');

// fortnightly catch-ups: end (Saturday) of Weeks 2, 4, 6
$plan = Calendar::catchupPlan($start);
T::eq(3, count($plan), 'default plan has 3 fortnightly sessions');
T::eq(['2027-02-20', '2027-03-06', '2027-03-20'], array_column($plan, 'date'), 'Saturdays at the end of Weeks 2, 4 and 6 (Feb 20, Mar 6, Mar 20)');
T::eq([2, 4, 6], array_column($plan, 'target_week'), 'target weeks 2, 4, 6');
T::eq(1, count(Calendar::catchupPlan($start, 2, 3, 14)), 'last week 3 limits the plan');
T::eq(5, count(Calendar::catchupPlan($start, 2, 6, 7)), 'weekly interval gives 5 sessions in weeks 2-6');
T::eq(5, count(Calendar::catchupPlan($start, 2, 6, 1)), 'an interval below 7 days is clamped to weekly');

// self-service extension date
$utc = new DateTimeZone('UTC');
$d = fn(string $s) => new DateTimeImmutable($s, $utc);
$cap = $d('2027-03-28 20:59:00'); // Sunday 23:59 EAT of Week 7
$r = Calendar::selfExtensionDue($d('2027-02-14 20:59:00'), $d('2027-02-12 10:00:00'), 5, $cap);
T::eq('2027-02-19 20:59:00', $r?->format('Y-m-d H:i:s'), 'before the due date: current due + 5 days');
$r = Calendar::selfExtensionDue($d('2027-02-14 20:59:00'), $d('2027-02-20 08:00:00'), 5, $cap);
T::eq('2027-02-25 08:00:00', $r?->format('Y-m-d H:i:s'), 'already overdue: now + 5 days (the full period)');
$r = Calendar::selfExtensionDue($d('2027-03-26 20:59:00'), $d('2027-03-25 08:00:00'), 5, $cap);
T::eq('2027-03-28 20:59:00', $r?->format('Y-m-d H:i:s'), 'clamped to the Week 7 deadline');
T::eq(null, Calendar::selfExtensionDue($d('2027-03-28 20:00:00'), $d('2027-03-27 08:00:00'), 5, $cap)?->format('c'), 'less than a day of gain at the cap = null');
T::eq(null, Calendar::selfExtensionDue($d('2027-03-29 08:00:00'), $d('2027-03-27 08:00:00'), 5, $cap)?->format('c'), 'already past the cap = null');

// training weeks printed on certificates (never typed by hand)
T::eq(7, Calendar::trainingWeeks('2026-06-22', '2026-08-08'), 'Jun 22 to Aug 08 2026 = 7 weeks');
T::eq(7, Calendar::trainingWeeks('2027-02-08', '2027-03-27'), 'Saturday of Week 7 = 7 weeks');
T::eq(8, Calendar::trainingWeeks('2027-02-08', '2027-04-03'), 'extended to Saturday of Week 8 = 8 weeks');

// core hours
T::eq(5.5, Calendar::coreHours([
    ['est_minutes' => 90, 'tier' => 'core'], ['est_minutes' => 120, 'tier' => 'core'], ['est_minutes' => 120, 'tier' => 'core'],
    ['est_minutes' => 600, 'tier' => 'stretch'],
]), 'stretch items are not counted in core hours');
