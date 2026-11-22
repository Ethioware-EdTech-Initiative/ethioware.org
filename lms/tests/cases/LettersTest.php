<?php
declare(strict_types=1);

use Lms\Capstone;
use Lms\Config;
use Lms\Db;
use Lms\DomainError;
use Lms\Letters;
use Lms\ReleaseWeeks;
use Lms\Scores;
use Lms\Tests\Fixtures;
use Lms\Tests\T;

T::suite('Recommendation letters: draft, approve, download');

$tmp = sys_get_temp_dir() . '/lms-letters-test-' . bin2hex(random_bytes(4));
mkdir("$tmp/store", 0777, true);
Config::set('LMS_STORAGE', "$tmp/store");
register_shutdown_function(static fn() => Fixtures::removeDir($tmp));
$v = Fixtures::database();
$cohort = Fixtures::cohort($v, ['medicine'], '2027-02-08', 'Letter Cohort');
$at = static fn(string $s) => new DateTimeImmutable($s, new DateTimeZone('UTC'));
$edu = Fixtures::user('edu-l', 'edu-l@example.org', 'staff');
$lead = Fixtures::user('lead-l', 'lead-l@example.org', 'staff');
Db::insert('lms_staff_roles', ['user_id' => $edu, 'role' => 'education_lead', 'granted_at' => Db::now()]);
Db::insert('lms_staff_roles', ['user_id' => $lead, 'role' => 'program_lead', 'granted_at' => Db::now()]);
Db::exec("UPDATE lms_users SET full_name = 'Dr. Loza Mekonnen' WHERE id = ?", [$edu]);
$amy = Fixtures::learner($cohort, 'medicine', 'amy@example.org', 'amy');
$ben = Fixtures::learner($cohort, 'medicine', 'ben@example.org', 'ben');
Db::exec("UPDATE lms_users SET full_name = 'Amy Alem' WHERE id = ?", [$amy['user']]);
Db::exec("UPDATE lms_users SET full_name = 'Ben Bekele' WHERE id = ?", [$ben['user']]);
Db::exec("UPDATE lms_enrollments SET certificate_name = 'Amy Alem' WHERE id = ?", [$amy['enrolment']]);
Db::exec("UPDATE lms_enrollments SET certificate_name = 'Ben Bekele' WHERE id = ?", [$ben['enrolment']]);
ReleaseWeeks::run($at('2027-03-22 00:00:00'));

$id = Letters::request($amy['enrolment'], $amy['user'], 'BSc Medicine, Addis Ababa University', 'Admissions Committee', null, '');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_staff_tasks WHERE kind = 'rec_letter'"), 'the Education Lead has a task for the request');

// before results exist, a draft has no rank
$f = Letters::facts($id);
T::ok($f['rank'] === null && $f['capstone'] === null, 'with no approved final run there is no rank or capstone to quote');
Letters::startDraft($id, $lead);
$q = Letters::get($id);
T::eq('drafting', $q['status'], 'the request moves to drafting');
T::ok(str_contains($q['draft_md'], 'Dear Admissions Committee,') && str_contains($q['draft_md'], 'Amy Alem') && str_contains($q['draft_md'], 'BSc Medicine, Addis Ababa University'), 'the template uses the learner, addressee and purpose');
T::ok(!str_contains($q['draft_md'], 'ranked'), 'no rank is mentioned before the final run is approved');
T::ok(str_contains($q['draft_md'], 'Dr. Loza Mekonnen'), 'the signature uses the Education Lead\'s name');
T::throws(static fn() => Letters::approve($id, $edu), DomainError::class, 'the prompt for a personal paragraph must be replaced before approval', 'placeholder');
T::throws(static fn() => Letters::approve($id, $lead), DomainError::class, 'the Program Lead cannot approve', 'approver_only');
T::throws(static fn() => Letters::decline($id, 'No', $lead), DomainError::class, 'nor decline', 'approver_only');

// results arrive
Capstone::submit($amy['enrolment'], $amy['user'], 'Malaria and climate', 'Summary.', 'https://example.org/s', true, $at('2027-03-24 10:00:00'));
Capstone::markAttendance($cohort, [$amy['enrolment'] => true, $ben['enrolment'] => true], $lead);
Scores::setQuiz($amy['enrolment'], 90, null, $lead);
Scores::setQuiz($ben['enrolment'], 70, null, $lead);
$run = Scores::compute($cohort, 'final', $lead);
$f = Letters::facts($id);
T::ok($f['rank'] === null, 'an unapproved run is never quoted');
Scores::approve($run, $edu);
$f = Letters::facts($id);
T::eq([1, 2, 'Malaria and climate'], [$f['rank'], $f['ranked'], $f['capstone']], 'once the final run is approved the facts include rank and capstone');
$q = Letters::get($id);
$text = Letters::template($q, $f, 'Dr. Loza Mekonnen');
T::ok(str_contains($text, 'ranked 1 of 2 learners') && str_contains($text, 'Malaria and climate') && str_contains($text, 'presented it at our graduation session'), 'the regenerated template quotes the approved rank and the capstone');

// editing and approving
T::throws(static fn() => Letters::saveDraft($id, '   ', $lead), DomainError::class, 'an empty letter is refused', 'draft');
$mine = "Dear Admissions Committee,\n\nAmy Alem was among the most reliable learners in our programme. She asked for help early and helped others.\n\nThis letter supports BSc Medicine.\n\nSincerely,\nDr. Loza Mekonnen\nEducation Lead";
Letters::saveDraft($id, $mine, $lead);
Letters::approve($id, $edu, $at('2027-04-10 09:00:00'));
T::eq('approved', Letters::get($id)['status'], 'the Education Lead approves');
$pdf = Letters::pdfFor($id, $amy['enrolment']);
T::ok($pdf !== null && str_starts_with($pdf, '%PDF-1.4') && str_contains($pdf, 'Helvetica') && str_contains($pdf, 'Amy Alem'), 'a PDF is stored for the learner');
T::eq(null, Letters::pdfFor($id, $ben['enrolment']), 'nobody else can fetch it');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_notifications WHERE user_id = ? AND kind = 'letter'", [$amy['user']]), 'the learner is told');
T::throws(static fn() => Letters::saveDraft($id, 'changed', $lead), DomainError::class, 'an approved letter cannot be edited', 'closed');
T::throws(static fn() => Letters::decline($id, 'Too late', $edu), DomainError::class, 'nor declined', 'closed');

// declining
$id2 = Letters::request($ben['enrolment'], $ben['user'], 'Scholarship', '', null, '');
T::throws(static fn() => Letters::decline($id2, '', $edu), DomainError::class, 'a decline needs a reason', 'reason');
Letters::decline($id2, 'We need to know you better first. Please join a catch-up session and ask again.', $edu);
T::eq('declined', Letters::get($id2)['status'], 'declined');
T::eq(null, Letters::pdfFor($id2, $ben['enrolment']), 'a declined request has no PDF');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_notifications WHERE user_id = ? AND body LIKE '%catch-up session%'", [$ben['user']]), 'the learner reads the reason in plain words');

// non-Latin names do not break the PDF
$id3 = Letters::request($ben['enrolment'], $ben['user'], 'Études', '', null, '');
Letters::saveDraft($id3, "Sincerely,\nÉmile Zéraï ሀና\nEducation Lead", $edu);
Letters::approve($id3, $edu);
T::ok(str_starts_with((string) Letters::pdfFor($id3, $ben['enrolment']), '%PDF'), 'accents and Ethiopic characters are handled without breaking the file');
