<?php
declare(strict_types=1);

use Lms\Db;
use Lms\DomainError;
use Lms\KaImport;
use Lms\ReleaseWeeks;
use Lms\Tests\Fixtures;
use Lms\Tests\T;

T::suite('Khan CSV import: parse, match, apply, score');

// ---------------------------------------------------------------- parsing (pure)
$csv = "\xEF\xBB\xBF" . implode("\n", [
    'Student name,Percent completed,"Unit Mission: Unit 1: Chemistry of life",Video: Intro to cells,"Exercise: Cells, a closer look",Unit Mission: Online data security',
    ',,Due 2027-02-14,Due 2027-02-14,Due 2027-02-14,Due 2027-02-14',
    "Abebe Kebede,62%,\t80,Completed,--,Completed",
    'Sara Tesfaye,10,Not started,Not started,35,0',
    'Class average,36,,,,',
]) . "\n";
$p = KaImport::parse($csv);
T::eq(4, count($p['columns']), 'four assignment columns are read');
T::eq('Unit Mission', $p['columns'][0]['type'], 'the assignment type is split from the title');
T::eq('Unit 1: Chemistry of life', $p['columns'][0]['title'], 'unit mission titles keep their unit number');
T::eq('Exercise: Cells, a closer look', $p['columns'][2]['raw'], 'a quoted comma does not split a title');
T::eq('2027-02-14', $p['columns'][1]['due'], 'due dates come from the second row');
T::eq(2, count($p['students']), 'the average row is not a student');
T::eq('80', $p['students'][0]['cells'][0], 'a leading tab is stripped from cells');
T::eq(62.0, $p['students'][0]['percent'], 'Percent completed is read');
T::eq(100.0, KaImport::credit('Completed'), 'Completed counts as 100');
T::eq(0.0, KaImport::credit('Not started'), 'Not started counts as 0');
T::eq(35.0, KaImport::credit('35'), 'a score counts as itself');
T::eq(null, KaImport::credit('--'), 'a dash means not assigned to this student');
T::eq(null, KaImport::credit(''), 'an empty cell means not assigned');
T::eq(null, KaImport::credit('wibble'), 'an unreadable cell is left out rather than guessed');
T::eq('score', KaImport::state('87%'), 'a percent sign is tolerated');
try {
    KaImport::parse("Name,Score\nA,1\n");
    T::ok(false, 'a file that is not a Khan report is refused');
} catch (DomainError $e) {
    T::eq('not_khan_csv', $e->reason, 'a file that is not a Khan report is refused');
}
try {
    KaImport::parse("Student name,Percent completed\n");
    T::ok(false, 'an empty report is refused');
} catch (DomainError $e) {
    T::eq('empty_csv', $e->reason, 'an empty report is refused');
}
T::eq(KaImport::norm("  Abebe   KEBEDE-Alemu "), 'abebe kebede alemu', 'names are compared without case, punctuation or extra spaces');

// ---------------------------------------------------------------- a real cohort
$v = Fixtures::database();
$cohort = Fixtures::cohort($v, ['medicine', 'software'], '2027-02-08', 'Ka Cohort');
$utc = new DateTimeZone('UTC');
ReleaseWeeks::run(new DateTimeImmutable('2027-02-23 08:00:00', $utc)); // Weeks 1 and 2 are open
$abebe = Fixtures::learner($cohort, 'medicine', 'abebe@example.org', 'abebe');
$sara = Fixtures::learner($cohort, 'medicine', 'sara@example.org', 'sara');
$hana = Fixtures::learner($cohort, 'medicine', 'hana@example.org', 'hana');
$dev = Fixtures::learner($cohort, 'software', 'dev@example.org', 'dev');
Db::exec("UPDATE lms_enrollments SET ka_display_name = 'Abebe Kebede' WHERE id = ?", [$abebe['enrolment']]);
Db::exec("UPDATE lms_enrollments SET ka_display_name = 'Sara T.' WHERE id = ?", [$sara['enrolment']]);
Db::exec("UPDATE lms_enrollments SET ka_display_name = 'Hana Girma' WHERE id = ?", [$hana['enrolment']]);
foreach ([$abebe, $sara, $hana, $dev] as $l) {
    Lms\Progress::ensureRows($l['enrolment']);
}
$staff = (int) Db::val("SELECT id FROM lms_users WHERE subject = 'staff-fixture'");
T::ok($staff > 0, 'fixture: a staff user exists');
$med = (int) Db::val("SELECT id FROM lms_tracks WHERE slug = 'medicine'");
$soft = (int) Db::val("SELECT id FROM lms_tracks WHERE slug = 'software'");
$item = static fn(string $title, int $track) => (int) Db::val('SELECT id FROM lms_curriculum_items WHERE version_id = ? AND track_id = ? AND title = ?', [$v, $track, $title]);
$prog = static fn(int $enrol, int $itemId) => Db::one('SELECT status, score_pct, source FROM lms_progress WHERE enrollment_id = ? AND item_id = ?', [$enrol, $itemId]);
$chem = $item('Chemistry of life', $med);
$cell = $item('Cell structure and function', $med);
$safety = $item('Online data security', $med);
T::ok($chem > 0 && $cell > 0 && $safety > 0 && $prog($abebe['enrolment'], $chem) !== null, 'fixture: the learners have progress rows for the open weeks');

// Week 1 due Sun 2027-02-14, Week 2 due Sun 2027-02-21 (EAT).
$report = static function (array $rows): string {
    $head = 'Student name,Percent completed,Unit Mission: Online data security,Unit Mission: Unit 1: Chemistry of life,"Unit Mission: Unit 2: Cell structure and function",Video: Welcome extra';
    $due = ',,Due 2027-02-14,Due 2027-02-21,Due 2027-02-21,Due 2027-02-14';
    return $head . "\n" . $due . "\n" . implode("\n", $rows) . "\n";
};
$file1 = $report([
    'Abebe Kebede,70,Completed,100,60,Completed',
    'Sara Tesfaye,20,Completed,35,Not started,--',      // "Sara T." in the LMS: a fuzzy suggestion
    'Hana Girma,5,Not started,Not started,Not started,Not started',
    'Someone From Another Cohort,50,Completed,Completed,Completed,Completed',
]);

// ---------------------------------------------------------------- preview
$id = KaImport::preview($cohort, $med, $file1, $staff);
$imp = Db::one('SELECT * FROM lms_ka_imports WHERE id = ?', [$id]);
$sum = json_decode((string) $imp['summary_json'], true);
T::eq('parsed', $imp['status'], 'a preview is stored but not applied');
T::eq(4, (int) $imp['students_total'], 'four students are in the file');
T::eq(2, (int) $imp['students_matched'], 'two match exactly on the Khan display name');
T::eq('suggested', $sum['students'][1]['match']['how'], 'a near name is offered as a suggestion, not applied');
T::eq($sara['enrolment'], $sum['students'][1]['match']['suggest'], 'the suggestion is the right learner');
T::eq('none', $sum['students'][3]['match']['how'], 'a stranger has no suggestion');
T::eq('item', $sum['columns'][0]['map']['kind'], 'a unit mission is matched to its curriculum item');
T::eq($safety, $sum['columns'][0]['map']['item_id'], 'Online data security matches Internet Safety');
T::eq($chem, $sum['columns'][1]['map']['item_id'], '"Unit 1: Chemistry of life" matches "Chemistry of life"');
T::eq('week', $sum['columns'][3]['map']['kind'], 'a non-mission column is placed in the week of its due date');
T::eq(1, $sum['columns'][3]['map']['week_no'], 'Sunday 14 Feb is Week 1');
T::eq(0, (int) Db::val('SELECT COUNT(*) FROM lms_ka_snapshots'), 'nothing is written before Apply');
T::eq('not_started', $prog($abebe['enrolment'], $chem)['status'], 'progress is untouched before Apply');
T::eq($id, KaImport::preview($cohort, $med, $file1, $staff), 'uploading the same file again reuses the waiting preview');

// ---------------------------------------------------------------- apply
$res = KaImport::apply($id, [1 => (string) $sara['enrolment'], 3 => 'ignore'], [], $staff);
T::eq(3, $res['learners_updated'], 'three learners are scored');
T::eq(0, $res['learners_missing'], 'nobody from the cohort is missing from the class');
T::eq('completed', $prog($abebe['enrolment'], $chem)['status'], 'a 100 on a unit mission completes the item');
T::eq('in_progress', $prog($abebe['enrolment'], $cell)['status'], 'a partial mission score is in progress');
T::eq(60.0, (float) $prog($abebe['enrolment'], $cell)['score_pct'], 'the mission score is stored');
T::eq('ka_import', $prog($abebe['enrolment'], $cell)['source'], 'the row remembers where the number came from');
T::eq('completed', $prog($sara['enrolment'], $safety)['status'], 'the confirmed suggestion received her progress');
T::eq('not_started', $prog($hana['enrolment'], $safety)['status'], 'Not started stays not started');
T::eq('Sara Tesfaye', Db::val('SELECT ka_display_name FROM lms_enrollments WHERE id = ?', [$sara['enrolment']]), 'the learner is matched exactly next time');
T::eq('applied', Db::val('SELECT status FROM lms_ka_imports WHERE id = ?', [$id]), 'the import is marked applied');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_audit_log WHERE action = 'ka_import.apply'"), 'the apply is in the audit log');

// Scores: Abebe = mean(Completed 100, 100, 60, week-1 video Completed 100) = 90; Sara = mean(100, 35, 0) = 45 ('--' video left out)
$st = KaImport::standings($cohort, $med);
T::eq(90.0, $st[$abebe['enrolment']]['score'], 'Khan score is the mean credit over assigned items');
T::eq(45.0, $st[$sara['enrolment']]['score'], 'unassigned items are left out of the mean');
T::eq(100.0, $st[$abebe['enrolment']]['relative'], 'the top scorer is 100% of the top');
T::eq(50.0, $st[$sara['enrolment']]['relative'], 'others are scored relative to the top scorer');
T::eq(3, $st[$abebe['enrolment']]['completed'], 'completed items are counted');
T::eq(4, $st[$abebe['enrolment']]['assigned'], 'assigned items are counted');
$mine = KaImport::forLearner($abebe['enrolment']);
T::ok($mine !== null && $mine['relative'] === 100.0 && $mine['updated_at'] !== '', 'a learner can read their own score and when it was updated');
T::eq(null, KaImport::forLearner($dev['enrolment']), 'a learner in another track has no score from this import');

try {
    KaImport::preview($cohort, $med, $file1, $staff);
    T::ok(false, 'the same file cannot be imported twice');
} catch (DomainError $e) {
    T::eq('same_file', $e->reason, 'the same file cannot be imported twice');
}
try {
    KaImport::apply($id, [], [], $staff);
    T::ok(false, 'an applied import cannot be applied again');
} catch (DomainError $e) {
    T::eq('already_done', $e->reason, 'an applied import cannot be applied again');
}

// ---------------------------------------------------------------- a later import: changes, staff overrides, missing learners
Db::exec("UPDATE lms_progress SET source = 'staff', status = 'completed' WHERE enrollment_id = ? AND item_id = ?", [$hana['enrolment'], $safety]);
$file2 = $report([
    'Abebe Kebede,80,Completed,Completed,Completed,Completed',
    'Sara Tesfaye,40,Completed,Completed,25,Completed',
]); // Hana has dropped out of the class
$id2 = KaImport::preview($cohort, $med, $file2, $staff);
$res2 = KaImport::apply($id2, [], [], $staff);
T::eq(2, $res2['learners_updated'], 'only the learners in the file are scored');
T::eq(1, $res2['learners_missing'], 'a learner missing from the Khan class is reported');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_staff_tasks WHERE kind = 'ka_missing' AND done_at IS NULL"), 'and becomes a task for the Program Lead');
T::eq('completed', $prog($abebe['enrolment'], $cell)['status'], 'later imports move progress forward');
T::eq('staff', $prog($hana['enrolment'], $safety)['source'], 'a staff override is never overwritten by an import');
$st = KaImport::standings($cohort, $med);
T::eq(100.0, $st[$abebe['enrolment']]['score'], 'standings come from the latest import');
T::ok(!isset($st[$hana['enrolment']]), 'a learner missing from the latest file has no new score');

// ---------------------------------------------------------------- unmapped columns are the Lead's decision, and remembered
$weird = 'Student name,Percent completed,Exercise: Surprise extra,Exercise: Another extra' . "\n"
    . ",,," . "\n"
    . "Abebe Kebede,50,100,40\nSara Tesfaye,50,0,--\n";
$id3 = KaImport::preview($cohort, $med, $weird, $staff);
$sum3 = json_decode((string) Db::val('SELECT summary_json FROM lms_ka_imports WHERE id = ?', [$id3]), true);
T::eq('unmapped', $sum3['columns'][0]['map']['kind'], 'a column with no due date and no matching item is unmapped');
$res3 = KaImport::apply($id3, [], [0 => 'w:3', 1 => 'ignore'], $staff);
T::eq(2, $res3['learners_updated'], 'chosen columns are scored');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_ka_column_map WHERE ignored = 1"), 'an ignore decision is remembered');
T::eq(3, (int) Db::val("SELECT week_no FROM lms_ka_column_map WHERE column_title = 'Exercise: Surprise extra'"), 'a week decision is remembered');
$id4 = KaImport::preview($cohort, $med, $weird . "Hana Girma,1,0,0\n", $staff);
$sum4 = json_decode((string) Db::val('SELECT summary_json FROM lms_ka_imports WHERE id = ?', [$id4]), true);
T::ok($sum4['columns'][0]['map']['kind'] === 'week' && ($sum4['columns'][0]['map']['remembered'] ?? false), 'the next import recognises the same column by itself');
T::eq('ignored', $sum4['columns'][1]['map']['kind'], 'and the ignored one');

// ---------------------------------------------------------------- guards
try {
    KaImport::apply($id4, [0 => '999999'], [], $staff);
    T::ok(false, 'a learner outside the cohort cannot be chosen');
} catch (DomainError $e) {
    T::eq('bad_match', $e->reason, 'a learner outside the cohort cannot be chosen');
}
try {
    KaImport::apply($id4, [0 => (string) $abebe['enrolment'], 1 => (string) $abebe['enrolment']], [], $staff);
    T::ok(false, 'two names cannot map to one learner');
} catch (DomainError $e) {
    T::eq('duplicate_match', $e->reason, 'two names cannot map to one learner');
}
try {
    KaImport::apply($id4, [], [0 => 'i:999999'], $staff);
    T::ok(false, 'a made-up item cannot be chosen');
} catch (DomainError $e) {
    T::eq('bad_column', $e->reason, 'a made-up item cannot be chosen');
}
KaImport::discard($id4, $staff);
T::eq('discarded', Db::val('SELECT status FROM lms_ka_imports WHERE id = ?', [$id4]), 'a preview can be discarded');
try {
    KaImport::preview($cohort, $soft + 99, $file1, $staff);
    T::ok(false, 'a track outside the cohort is refused');
} catch (DomainError $e) {
    T::eq('wrong_track', $e->reason, 'a track outside the cohort is refused');
}

// Individual-lesson items take the week's aggregate. Software Week 4: three Python items, assigned lesson by lesson.
$py = (int) Db::val("SELECT COUNT(*) FROM lms_curriculum_items WHERE version_id = ? AND track_id = ? AND week_no = 4 AND ka_assign_mode = 'items' AND tier = 'core'", [$v, $soft]);
T::eq(3, $py, 'fixture: Software Week 4 has three lesson-mode items');
ReleaseWeeks::run(new DateTimeImmutable('2027-03-02 08:00:00', $utc)); // Week 4 opens Mon 1 Mar
Lms\Progress::ensureRows($dev['enrolment']);
$week4Due = '2027-03-07';
$py_csv = "Student name,Percent completed,Video: Conditionals intro,Exercise: If statements\n,,Due $week4Due,Due $week4Due\n" . "Test dev,30,Completed,100\n";
Db::exec("UPDATE lms_enrollments SET ka_display_name = 'Test dev' WHERE id = ?", [$dev['enrolment']]);
$id5 = KaImport::preview($cohort, $soft, $py_csv, $staff);
KaImport::apply($id5, [], [], $staff);
$pyItem = $item('Designing algorithms with conditionals', $soft);
T::eq('completed', $prog($dev['enrolment'], $pyItem)['status'], 'lesson-mode items complete when every lesson column of their week is complete');
