<?php
declare(strict_types=1);

use Lms\Capstone;
use Lms\Db;
use Lms\DomainError;
use Lms\ReleaseWeeks;
use Lms\Scores;
use Lms\Tests\Fixtures;
use Lms\Tests\T;

T::suite('Capstone, graduation attendance and score runs');

$v = Fixtures::database();
$cohort = Fixtures::cohort($v, ['medicine', 'software'], '2027-02-08', 'Score Cohort');
$at = static fn(string $s) => new DateTimeImmutable($s, new DateTimeZone('UTC'));
$edu = Fixtures::user('edu-s', 'edu-s@example.org', 'staff');
$lead = Fixtures::user('lead-s', 'lead-s@example.org', 'staff');
Db::insert('lms_staff_roles', ['user_id' => $edu, 'role' => 'education_lead', 'granted_at' => Db::now()]);
Db::insert('lms_staff_roles', ['user_id' => $lead, 'role' => 'program_lead', 'granted_at' => Db::now()]);
$names = [['medicine', 'amy', 'Amy Alem'], ['medicine', 'ben', 'Ben Bekele'], ['medicine', 'cara', 'Cara Chane'], ['medicine', 'dawit', 'Dawit Dagne'], ['software', 'eden', 'Eden Eshetu']];
$L = [];
foreach ($names as [$track, $key, $full]) {
    $L[$key] = Fixtures::learner($cohort, $track, "$key@example.org", $key);
    Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', [$full, $L[$key]['user']]);
}
ReleaseWeeks::run($at('2027-02-08 00:00:00'));

// ---------------------------------------------------------------- capstone
T::throws(static fn() => Capstone::submit($L['amy']['enrolment'], $L['amy']['user'], 'Title', 'Summary', 'https://example.org/s', true, $at('2027-02-10 09:00:00')), DomainError::class, 'the capstone is closed until Week 7 opens', 'not_released');
ReleaseWeeks::run($at('2027-03-15 00:00:00')); // weeks 1-6
ReleaseWeeks::run($at('2027-03-22 00:00:00')); // Week 7
$sub = static fn(string $k, string $title = 'Malaria in Ethiopia', string $url = 'https://docs.google.com/presentation/d/abc', bool $en = true) => Capstone::submit($L[$k]['enrolment'], $L[$k]['user'], $title, 'A short summary of what I studied.', $url, $en, $at('2027-03-24 10:00:00'));
T::throws(static fn() => $sub('amy', ''), DomainError::class, 'a title is required', 'title');
T::throws(static fn() => $sub('amy', 'T', 'http://insecure.example'), DomainError::class, 'slides must be an https link', 'slides_url');
T::throws(static fn() => $sub('amy', 'T', 'javascript:alert(1)'), DomainError::class, 'a script link is refused', 'slides_url');
T::throws(static fn() => $sub('amy', 'T', 'https://x.example/a', false), DomainError::class, 'the English confirmation is required', 'english');
T::throws(static fn() => Capstone::submit($L['amy']['enrolment'], $L['ben']['user'], 'T', 'S', 'https://x.example', true, $at('2027-03-24 10:00:00')), DomainError::class, 'nobody submits for another learner', 'not_yours');
$sub('amy');
$c = Capstone::get($L['amy']['enrolment']);
T::ok($c !== null && $c['title'] === 'Malaria in Ethiopia' && $c['submitted_at'] === '2027-03-24 10:00:00', 'the capstone is saved with its submission time');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_staff_tasks WHERE kind = 'capstone_review'"), 'the Program Lead gets one review task');
$sub('ben');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_staff_tasks WHERE kind = 'capstone_review'"), 'more submissions do not add more tasks');
$sub('amy', 'Malaria and climate');
T::eq('Malaria and climate', Capstone::get($L['amy']['enrolment'])['title'], 'a learner can edit before the cohort closes');
T::eq('2027-03-24 10:00:00', Capstone::get($L['amy']['enrolment'])['submitted_at'], 'and the first submission time is kept');
T::throws(static fn() => Capstone::review($L['cara']['enrolment'], $lead, 'Good'), DomainError::class, 'no feedback without a submission', 'no_capstone');
Capstone::review($L['amy']['enrolment'], $lead, 'Clear and well sourced.');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_notifications WHERE user_id = ? AND kind = 'capstone_feedback'", [$L['amy']['user']]), 'the learner is told about feedback');

// ---------------------------------------------------------------- attendance
$n = Capstone::markAttendance($cohort, [$L['amy']['enrolment'] => true, $L['ben']['enrolment'] => false, 999999 => true], $lead);
T::eq(2, $n, 'attendance is recorded for seats of this cohort only');
T::eq(1, (int) Db::val('SELECT graduation_attended FROM lms_enrollments WHERE id = ?', [$L['amy']['enrolment']]), 'present');
T::eq(0, (int) Db::val('SELECT graduation_attended FROM lms_enrollments WHERE id = ?', [$L['ben']['enrolment']]), 'absent');
$other = Fixtures::cohort($v, ['law'], '2027-06-07', 'Other Score Cohort');
T::eq(0, Capstone::markAttendance($other, [$L['amy']['enrolment'] => true], $lead), 'a seat of another cohort cannot be marked through this one');
$roster = Capstone::roster($cohort);
T::eq(5, count($roster), 'the graduation roster lists every active seat');
T::eq('Malaria and climate', $roster[0]['capstone_title'], 'with the capstone title beside the name');

// ---------------------------------------------------------------- quiz scores
Scores::setQuiz($L['amy']['enrolment'], 90, 18, $lead);
Scores::setQuiz($L['ben']['enrolment'], 80, null, $lead);
Scores::setQuiz($L['cara']['enrolment'], 90, null, $lead);
Scores::setQuiz($L['eden']['enrolment'], 70, null, $lead);
T::throws(static fn() => Scores::setQuiz($L['amy']['enrolment'], 120, null, $lead), DomainError::class, 'a percentage above 100 is refused', 'quiz_range');
$r = Scores::importQuizCsv($cohort, "Email,Quiz %,Quiz score\nDAWIT@example.org,60%,12\nnobody@example.org,50,10\nben@example.org,85,17\n", $lead);
T::eq(2, $r['updated'], 'the quiz CSV updates matched seats (case-insensitive email, % sign allowed)');
T::eq(['nobody@example.org'], $r['unmatched'], 'unknown emails are listed, not silently dropped');
T::eq(85.0, (float) Db::val('SELECT quiz_pct FROM lms_quiz_scores WHERE enrollment_id = ?', [$L['ben']['enrolment']]), 'a later value replaces an earlier one');
T::throws(static fn() => Scores::importQuizCsv($cohort, "Name,Score\nA,1\n", $lead), DomainError::class, 'a file without the needed columns is explained', 'quiz_columns');

// ---------------------------------------------------------------- Khan standings (as an applied import would leave them)
$imp = static function (int $trackId, array $scores) use ($cohort, $lead): void {
    $id = Db::insert('lms_ka_imports', ['cohort_id' => $cohort, 'track_id' => $trackId, 'file_sha256' => bin2hex(random_bytes(32)), 'uploaded_by' => $lead, 'columns_total' => 1, 'columns_matched' => 1, 'students_total' => count($scores), 'students_matched' => count($scores), 'status' => 'applied', 'applied_at' => Db::now()]);
    foreach ($scores as $eid => $s) {
        Db::insert('lms_ka_snapshots', ['import_id' => $id, 'enrollment_id' => $eid, 'ka_score' => $s, 'items_completed' => 3, 'items_assigned' => 4]);
    }
};
$med = (int) Db::val("SELECT id FROM lms_tracks WHERE slug = 'medicine'");
$sw = (int) Db::val("SELECT id FROM lms_tracks WHERE slug = 'software'");
$imp($med, [$L['amy']['enrolment'] => 80, $L['ben']['enrolment'] => 100, $L['cara']['enrolment'] => 80]); // Dawit has no Khan row
$imp($sw, [$L['eden']['enrolment'] => 50]);

// ---------------------------------------------------------------- compute
$run = Scores::compute($cohort, 'final', $lead);
$rows = [];
foreach (Scores::rows($run) as $row) {
    $rows[$row['invite_email']] = $row;
}
T::eq(5, count($rows), 'every active seat gets a row');
T::eq(80.0, (float) $rows['amy@example.org']['ka_rel_pct'], 'Khan % is relative to the top scorer of the same track (80/100)');
T::eq(85.0, (float) $rows['amy@example.org']['final_avg'], 'average = (quiz 90 + Khan 80) / 2');
T::eq(92.5, (float) $rows['ben@example.org']['final_avg'], 'Ben: (85 + 100) / 2');
T::eq(1, (int) $rows['ben@example.org']['rank_no'], 'the best average ranks first');
T::eq(2, (int) $rows['amy@example.org']['rank_no'], 'ties share a rank...');
T::eq(2, (int) $rows['cara@example.org']['rank_no'], '...(Amy and Cara both 85)');
T::eq(60.0, (float) $rows['dawit@example.org']['final_avg'], 'a missing Khan score uses the quiz alone...');
T::eq(4, (int) $rows['dawit@example.org']['rank_no'], '...the next rank after a tie skips (1, 2, 2, 4)');
T::ok(str_contains($rows['dawit@example.org']['notes'], 'No Khan score'), '...and the row says so');
T::eq(1, (int) $rows['eden@example.org']['rank_no'], 'ranks are per track: Eden is first in Software');
T::eq(100.0, (float) $rows['eden@example.org']['ka_rel_pct'], 'a track of one is its own top scorer');
T::eq(null, Scores::approvedFinal($cohort), 'nothing is approved yet');
T::throws(static fn() => Scores::approve($run, $lead), DomainError::class, 'the Program Lead cannot approve a final run', 'approver_only');
T::throws(static fn() => Scores::publish($run, $edu), DomainError::class, 'a final run cannot be published before approval', 'not_approved');
Scores::approve($run, $edu);
T::eq($run, (int) Scores::approvedFinal($cohort)['id'], 'the Education Lead approves');
T::throws(static fn() => Scores::approve($run, $edu), DomainError::class, 'approval happens once', 'already_approved');
Scores::publish($run, $edu);
T::eq(5, (int) Db::val("SELECT COUNT(*) FROM lms_notifications WHERE kind = 'standings'"), 'every learner is told once it is published');
Scores::publish($run, $edu);
T::eq(5, (int) Db::val("SELECT COUNT(*) FROM lms_notifications WHERE kind = 'standings'"), 'publishing twice does not notify twice');

// what a learner sees: own row and rank only
$mine = Scores::forLearner($L['amy']['enrolment']);
T::ok($mine !== null && (int) $mine['rank_no'] === 2 && (int) $mine['ranked_in_track'] === 4 && $mine['kind'] === 'final', 'a learner sees their own rank among the ranked in their track');
T::eq(null, Scores::forLearner(999999), 'an unknown seat has no result');

// an interim run is not visible until published, and a later run replaces the earlier for display
Scores::setQuiz($L['dawit']['enrolment'], 100, null, $lead);
$run2 = Scores::compute($cohort, 'interim', $lead);
T::eq('final', Scores::forLearner($L['amy']['enrolment'])['kind'], 'an unpublished interim run does not replace what learners see');
$oldAvg = (float) Db::val('SELECT final_avg FROM lms_score_rows WHERE run_id = ? AND enrollment_id = ?', [$run, $L['dawit']['enrolment']]);
T::eq(60.0, $oldAvg, 'the approved run did not change when the data did');
T::ok((float) Db::val('SELECT final_avg FROM lms_score_rows WHERE run_id = ? AND enrollment_id = ?', [$run2, $L['dawit']['enrolment']]) === 100.0, 'a new run uses the new data');

// export
$csv = Scores::csv($run);
T::ok(str_starts_with($csv, "\xEF\xBB\xBF"), 'the CSV starts with a byte-order mark so spreadsheets read the names correctly');
T::eq(Scores::CSV_HEADER, str_getcsv(substr(strtok($csv, "\n"), 3), escape: '\\'), 'and its columns follow the SOP score sheet');
Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', ['=HYPERLINK("http://evil.example","x")', $L['cara']['user']]);
T::ok(str_contains(Scores::csv($run), "'=HYPERLINK"), 'a name that looks like a formula is neutralised in the export');
T::throws(static fn() => Scores::compute($cohort, 'weekly', $lead), DomainError::class, 'only interim and final runs exist', 'bad_kind');
