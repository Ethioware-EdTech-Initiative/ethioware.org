<?php
declare(strict_types=1);

namespace Lms;

/**
 * Khan Academy "Assignments report" CSV: parse, match columns and learners, preview, apply, score.
 * Khan has no API and the CSV has no email column, so learners are matched by display name (plan §6.5).
 *
 * Nothing is written to learner progress until apply(); preview() only stores the parsed file in lms_ka_imports.summary_json
 * (no file is kept on disk, so no learner data lands in the file system).
 */
final class KaImport
{
    public const MAX_BYTES = 5_000_000;
    private const TYPES = 'Course Challenge|Unit Mission|Unit Test|Video|Article|Exercise|Quiz|Project|Interactive|Challenge|Talk-through|Lesson';
    private const FUZZY_MIN = 0.85;

    /** @return array{columns:array<int,array<string,mixed>>,students:array<int,array<string,mixed>>,odd:int} */
    public static function parse(string $csv): array
    {
        if (strlen($csv) > self::MAX_BYTES) {
            throw new DomainError('csv_too_big', 'That file is larger than 5 MB. Download the report for one class and one date range at a time.');
        }
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $csv);
        rewind($fh);
        $rows = [];
        while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if ($r === [null] || $r === []) {
                continue;
            }
            $rows[] = array_map(static fn($c) => self::clean((string) $c), $r);
        }
        fclose($fh);
        if (!$rows || mb_strtolower($rows[0][0] ?? '') !== 'student name') {
            throw new DomainError('not_khan_csv', 'This does not look like a Khan Academy Assignments report. The first column should be "Student name".');
        }

        $header = $rows[0];
        $dueRow = null;
        $first = 1;
        if (isset($rows[1]) && ($rows[1][0] ?? '') === '' && preg_grep('/^Due\b/i', array_slice($rows[1], 2))) {
            $dueRow = $rows[1];
            $first = 2;
        }
        $columns = [];
        for ($i = 2, $n = count($header); $i < $n; $i++) {
            if ($header[$i] === '') {
                continue;
            }
            $type = '';
            $title = $header[$i];
            if (preg_match('/^(' . self::TYPES . ')\s*:\s*(.+)$/isu', $header[$i], $m)) {
                $type = self::canonicalType($m[1]);
                $title = trim($m[2]);
            }
            $columns[] = ['idx' => $i, 'raw' => $header[$i], 'type' => $type, 'title' => $title, 'due' => self::dueDate($dueRow[$i] ?? '')];
        }

        $students = [];
        $odd = 0;
        for ($r = $first, $rn = count($rows); $r < $rn; $r++) {
            $name = $rows[$r][0] ?? '';
            if ($name === '' || preg_match('/^(class\s+)?(average|total|mean)$/iu', $name)) {
                continue;
            }
            $cells = [];
            foreach ($columns as $c) {
                $v = $rows[$r][$c['idx']] ?? '';
                if (self::state($v) === 'odd') {
                    $odd++;
                }
                $cells[] = $v;
            }
            $students[] = ['name' => $name, 'percent' => self::percent($rows[$r][1] ?? ''), 'cells' => $cells];
        }
        if (!$columns || !$students) {
            throw new DomainError('empty_csv', 'The file has no assignments or no students in it.');
        }
        return ['columns' => $columns, 'students' => $students, 'odd' => $odd];
    }

    private static function clean(string $s): string
    {
        return trim($s, " \t\r\n\0\x0B\u{00A0}");
    }

    private static function canonicalType(string $t): string
    {
        foreach (explode('|', self::TYPES) as $known) {
            if (strcasecmp($known, $t) === 0) {
                return $known;
            }
        }
        return $t;
    }

    private static function dueDate(string $cell): ?string
    {
        if (preg_match('/^Due\s+(\d{4})-(\d{2})-(\d{2})$/i', $cell, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return "$m[1]-$m[2]-$m[3]";
        }
        if (preg_match('/^Due\s+(\d{1,2})\/(\d{1,2})\/(\d{4})$/i', $cell, $m) && checkdate((int) $m[1], (int) $m[2], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]);
        }
        return null;
    }

    private static function percent(string $cell): ?float
    {
        $v = rtrim($cell, '% ');
        return is_numeric($v) ? max(0.0, min(100.0, (float) $v)) : null;
    }

    /** 'unassigned' | 'not_started' | 'started' | 'completed' | 'score' | 'odd' */
    public static function state(string $cell): string
    {
        $c = mb_strtolower(trim($cell));
        if ($c === '' || $c === '--' || $c === '—' || $c === '–') {
            return 'unassigned';
        }
        if ($c === 'not started') {
            return 'not_started';
        }
        if ($c === 'completed') {
            return 'completed';
        }
        if (preg_match('/^(in progress|started|attempted)$/', $c)) {
            return 'started';
        }
        return is_numeric(rtrim($c, '%')) ? 'score' : 'odd';
    }

    /** Item credit 0..100, or null when the item was not assigned to this student (or the cell is unreadable). */
    public static function credit(string $cell): ?float
    {
        return match (self::state($cell)) {
            'completed' => 100.0,
            'not_started', 'started' => 0.0,
            'score' => max(0.0, min(100.0, (float) rtrim(trim($cell), '% '))),
            default => null,
        };
    }

    public static function norm(string $s): string
    {
        $s = mb_strtolower($s);
        $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? $s;
        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    private static function missionKey(string $s): string
    {
        return trim(preg_replace('/^unit \d+ /', '', self::norm($s)) ?? '');
    }

    /** True when every word of the shorter name starts a different word of the longer one (needs 2+ words each, so a lone first name never qualifies). */
    private static function abbreviates(string $a, string $b): bool
    {
        $x = explode(' ', $a);
        $y = explode(' ', $b);
        if (count($x) < 2 || count($y) < 2) {
            return false;
        }
        if (strlen($a) > strlen($b)) {
            [$x, $y] = [$y, $x]; // $x is the shorter name: each of its words must begin a word of the longer one
        }
        foreach ($x as $tok) {
            $hit = null;
            foreach ($y as $k => $cand) {
                if ($tok !== '' && str_starts_with($cand, $tok)) {
                    $hit = $k;
                    break;
                }
            }
            if ($hit === null) {
                return false;
            }
            unset($y[$hit]);
        }
        return true;
    }

    private static function sortedTokens(string $name): string
    {
        $t = explode(' ', self::norm($name));
        sort($t);
        return implode(' ', $t);
    }

    // ------------------------------------------------------------------ preview

    /** @return int import id (an identical file already waiting for review is reused) */
    public static function preview(int $cohortId, int $trackId, string $csv, int $userId): int
    {
        $cohort = Db::one('SELECT id, version_id, status FROM lms_cohorts WHERE id = ?', [$cohortId]);
        if ($cohort === null || !in_array($cohort['status'], ['running', 'graduation'], true)) {
            throw new DomainError('cohort_not_running', 'Khan imports are for cohorts that are running.');
        }
        if (Db::val('SELECT 1 FROM lms_cohort_tracks WHERE cohort_id = ? AND track_id = ?', [$cohortId, $trackId]) === null) {
            throw new DomainError('wrong_track', 'That track is not part of this cohort.');
        }
        $parsed = self::parse($csv);
        $sha = hash('sha256', $csv);
        $existing = Db::one('SELECT id, status, applied_at FROM lms_ka_imports WHERE cohort_id = ? AND track_id = ? AND file_sha256 = ?', [$cohortId, $trackId, $sha]);
        if ($existing !== null && $existing['status'] === 'applied') {
            throw new DomainError('same_file', 'This exact file was already imported on ' . Time::day((string) $existing['applied_at']) . '. Download a fresh report from Khan.');
        }

        $columns = self::mapColumns((int) $cohort['version_id'], $trackId, $cohortId, $parsed['columns']);
        $learners = self::learners($cohortId, $trackId);
        $matches = self::matchStudents($parsed['students'], $learners);
        $matched = count(array_filter($matches, static fn($m) => $m['enrolment'] !== null));
        $mappedCols = count(array_filter($columns, static fn($c) => in_array($c['map']['kind'], ['item', 'week', 'ignored'], true)));

        $summary = [
            'columns' => $columns,
            'students' => array_map(static fn($s, $m) => $s + ['match' => $m], $parsed['students'], $matches),
            'odd_cells' => $parsed['odd'],
        ];
        $row = [
            'columns_total' => count($columns), 'columns_matched' => $mappedCols,
            'students_total' => count($parsed['students']), 'students_matched' => $matched,
            'status' => 'parsed', 'summary_json' => json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        if ($existing !== null) {
            Db::exec('UPDATE lms_ka_imports SET columns_total = ?, columns_matched = ?, students_total = ?, students_matched = ?, status = ?, summary_json = ?, uploaded_by = ? WHERE id = ?',
                [$row['columns_total'], $row['columns_matched'], $row['students_total'], $row['students_matched'], 'parsed', $row['summary_json'], $userId, $existing['id']]);
            return (int) $existing['id'];
        }
        return Db::insert('lms_ka_imports', $row + ['cohort_id' => $cohortId, 'track_id' => $trackId, 'file_sha256' => $sha, 'uploaded_by' => $userId, 'created_at' => Db::now()]);
    }

    /**
     * Decides what each CSV column is. kind: item (a Unit Mission matched to a curriculum item), week (counts toward a week),
     * ignored (a remembered decision), ambiguous (several items fit), unmapped (nothing fits; the Lead decides).
     * @param array<int,array<string,mixed>> $cols @return array<int,array<string,mixed>>
     */
    public static function mapColumns(int $versionId, int $trackId, int $cohortId, array $cols): array
    {
        $remembered = [];
        foreach (Db::all('SELECT column_title, week_no, item_id, ignored FROM lms_ka_column_map WHERE version_id = ? AND track_id = ?', [$versionId, $trackId]) as $r) {
            $remembered[(string) $r['column_title']] = $r;
        }
        $missions = Db::all("SELECT id, title, subject, week_no, tier FROM lms_curriculum_items WHERE version_id = ? AND track_id = ? AND ka_assign_mode = 'unit_mission'", [$versionId, $trackId]);
        $weeks = [];
        foreach (Db::all('SELECT week_no, opens_at, due_at FROM lms_cohort_weeks WHERE cohort_id = ? ORDER BY week_no', [$cohortId]) as $w) {
            $weeks[(int) $w['week_no']] = [
                Calendar::fromDb((string) $w['opens_at'])->setTimezone(Calendar::eat())->format('Y-m-d'),
                Calendar::fromDb((string) $w['due_at'])->setTimezone(Calendar::eat())->format('Y-m-d'),
            ];
        }
        $out = [];
        foreach ($cols as $c) {
            $map = ['kind' => 'unmapped'];
            if (isset($remembered[$c['raw']])) {
                $m = $remembered[$c['raw']];
                if ((int) $m['ignored'] === 1) {
                    $map = ['kind' => 'ignored', 'remembered' => true];
                } elseif ($m['item_id'] !== null) {
                    $map = ['kind' => 'item', 'item_id' => (int) $m['item_id'], 'remembered' => true];
                } elseif ($m['week_no'] !== null) {
                    $map = ['kind' => 'week', 'week_no' => (int) $m['week_no'], 'remembered' => true];
                }
            }
            if ($map['kind'] === 'unmapped' && $c['type'] === 'Unit Mission') {
                $key = self::missionKey($c['title']);
                $hits = array_values(array_filter($missions, static fn($it) => $key !== '' && self::missionKey((string) $it['title']) === $key));
                if (!$hits) {
                    $hits = array_values(array_filter($missions, static function ($it) use ($key) {
                        $k = self::missionKey((string) $it['title']);
                        return strlen($k) >= 6 && strlen($key) >= 6 && (str_contains($key, $k) || str_contains($k, $key));
                    }));
                }
                if (count($hits) === 1) {
                    $map = ['kind' => 'item', 'item_id' => (int) $hits[0]['id']];
                } elseif (count($hits) > 1) {
                    $map = ['kind' => 'ambiguous', 'candidates' => array_map(static fn($h) => (int) $h['id'], $hits)];
                }
            }
            if (in_array($map['kind'], ['unmapped'], true) && $c['due'] !== null) {
                foreach ($weeks as $wn => [$from, $to]) {
                    if ($c['due'] >= $from && $c['due'] <= $to) {
                        $map = ['kind' => 'week', 'week_no' => $wn];
                        break;
                    }
                }
            }
            $out[] = $c + ['map' => $map];
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> the cohort-track's seats that can receive Khan progress */
    public static function learners(int $cohortId, int $trackId): array
    {
        return Db::all(
            "SELECT e.id, e.ka_display_name, e.invite_email, u.full_name FROM lms_enrollments e LEFT JOIN lms_users u ON u.id = e.user_id
             WHERE e.cohort_id = ? AND e.track_id = ? AND e.status = 'active' ORDER BY e.id",
            [$cohortId, $trackId]
        );
    }

    /**
     * Exact normalised match on the Khan display name first; otherwise a suggestion for the Lead to confirm.
     * @param array<int,array<string,mixed>> $students @param array<int,array<string,mixed>> $learners
     * @return array<int,array{enrolment:?int,how:string,suggest:?int,score:?float}>
     */
    public static function matchStudents(array $students, array $learners): array
    {
        $byName = [];
        foreach ($learners as $l) {
            $n = self::norm((string) $l['ka_display_name']);
            if ($n !== '') {
                $byName[$n][] = (int) $l['id'];
            }
        }
        $taken = [];
        $result = [];
        foreach ($students as $i => $s) {
            $n = self::norm((string) $s['name']);
            $ids = $byName[$n] ?? [];
            if (count($ids) === 1 && !isset($taken[$ids[0]])) {
                $taken[$ids[0]] = true;
                $result[$i] = ['enrolment' => $ids[0], 'how' => 'exact', 'suggest' => null, 'score' => null];
            } else {
                $result[$i] = ['enrolment' => null, 'how' => count($ids) > 1 ? 'ambiguous' : 'none', 'suggest' => null, 'score' => null];
            }
        }
        foreach ($students as $i => $s) {
            if ($result[$i]['enrolment'] !== null || $result[$i]['how'] === 'ambiguous') {
                continue;
            }
            $a = self::sortedTokens((string) $s['name']);
            $best = null;
            $bestScore = 0.0;
            foreach ($learners as $l) {
                if (isset($taken[(int) $l['id']])) {
                    continue;
                }
                foreach ([(string) $l['ka_display_name'], (string) $l['full_name']] as $cand) {
                    if (self::norm($cand) === '') {
                        continue;
                    }
                    similar_text($a, self::sortedTokens($cand), $pct);
                    $score = $pct / 100;
                    if (self::abbreviates($a, self::sortedTokens($cand))) {
                        $score = max($score, 0.9); // "Sara T." for "Sara Tesfaye"
                    }
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $best = (int) $l['id'];
                    }
                }
            }
            if ($best !== null && $bestScore >= self::FUZZY_MIN) {
                $result[$i]['suggest'] = $best;
                $result[$i]['score'] = round($bestScore, 2);
                $result[$i]['how'] = 'suggested';
            }
        }
        return $result;
    }

    // ------------------------------------------------------------------ apply

    /**
     * Writes progress, snapshots and learned column mappings in one transaction.
     * @param array<int|string,string> $studentChoice CSV student index => enrolment id | 'ignore' (only where the Lead decided)
     * @param array<int|string,string> $columnChoice CSV column position => 'ignore' | 'w:N' | 'i:ITEMID'
     * @return array<string,mixed> summary
     */
    public static function apply(int $importId, array $studentChoice, array $columnChoice, int $userId): array
    {
        $imp = Db::one('SELECT * FROM lms_ka_imports WHERE id = ?', [$importId]);
        if ($imp === null) {
            throw new DomainError('no_import', 'That import does not exist.');
        }
        if (!in_array($imp['status'], ['parsed', 'needs_matching'], true)) {
            throw new DomainError('already_done', 'This import was already ' . $imp['status'] . '.');
        }
        $cohortId = (int) $imp['cohort_id'];
        $trackId = (int) $imp['track_id'];
        $cohort = Db::one('SELECT version_id FROM lms_cohorts WHERE id = ?', [$cohortId]);
        $versionId = (int) $cohort['version_id'];
        $data = json_decode((string) $imp['summary_json'], true);
        $cols = $data['columns'];
        $students = $data['students'];
        $learners = self::learners($cohortId, $trackId);
        $learnerIds = array_map(static fn($l) => (int) $l['id'], $learners);

        // 1. Who is who
        $who = [];
        $renamed = [];
        foreach ($students as $i => $s) {
            $enrol = $s['match']['enrolment'];
            if (isset($studentChoice[$i])) {
                $c = (string) $studentChoice[$i];
                if ($c === 'ignore' || $c === '') {
                    $enrol = null;
                } elseif (ctype_digit($c) && in_array((int) $c, $learnerIds, true)) {
                    $enrol = (int) $c;
                    if ($enrol !== $s['match']['enrolment']) {
                        $renamed[$enrol] = (string) $s['name'];
                    }
                } else {
                    throw new DomainError('bad_match', 'One of the learner choices is not part of this cohort.');
                }
            }
            if ($enrol !== null) {
                if (isset($who[$enrol])) {
                    throw new DomainError('duplicate_match', 'Two Khan names were matched to the same learner. Fix the matching and try again.');
                }
                $who[$enrol] = $i;
            }
        }

        // 2. What is what
        $items = [];
        foreach (Db::all('SELECT id, week_no, tier, ka_assign_mode, kind FROM lms_curriculum_items WHERE version_id = ? AND track_id = ?', [$versionId, $trackId]) as $it) {
            $items[(int) $it['id']] = $it;
        }
        $final = [];
        $remember = [];
        foreach ($cols as $pos => $c) {
            $m = $c['map'];
            if (isset($columnChoice[$pos]) && $columnChoice[$pos] !== '') {
                $ch = (string) $columnChoice[$pos];
                if ($ch === 'ignore') {
                    $m = ['kind' => 'ignored'];
                } elseif (preg_match('/^w:([1-8])$/', $ch, $mm)) {
                    $m = ['kind' => 'week', 'week_no' => (int) $mm[1]];
                } elseif (preg_match('/^i:(\d+)$/', $ch, $mm) && isset($items[(int) $mm[1]])) {
                    $m = ['kind' => 'item', 'item_id' => (int) $mm[1]];
                } else {
                    throw new DomainError('bad_column', 'One of the column choices is not valid.');
                }
                $remember[$pos] = $m;
            }
            $final[$pos] = $m;
        }

        return Db::tx(function () use ($imp, $importId, $cohortId, $trackId, $versionId, $cols, $students, $who, $final, $remember, $renamed, $items, $learners, $data, $userId): array {
            $now = Db::now();
            foreach ($remember as $pos => $m) {
                Db::upsert('lms_ka_column_map', [
                    'version_id' => $versionId, 'track_id' => $trackId, 'column_title' => mb_substr((string) $cols[$pos]['raw'], 0, 400),
                    'week_no' => $m['kind'] === 'week' ? $m['week_no'] : null,
                    'item_id' => $m['kind'] === 'item' ? $m['item_id'] : null,
                    'ignored' => $m['kind'] === 'ignored' ? 1 : 0,
                ], ['version_id', 'track_id', 'column_title']);
            }
            foreach ($renamed as $enrol => $name) { // next import matches this learner exactly
                Db::exec('UPDATE lms_enrollments SET ka_display_name = ? WHERE id = ?', [mb_substr($name, 0, 150), $enrol]);
            }

            $progressUpdated = 0;
            $snapshots = 0;
            foreach ($who as $enrol => $si) {
                $s = $students[$si];
                $existing = [];
                foreach (Db::all('SELECT item_id, status, score_pct, completed_at, source FROM lms_progress WHERE enrollment_id = ?', [$enrol]) as $p) {
                    $existing[(int) $p['item_id']] = $p;
                }
                $scored = [];
                $weekCredits = [];
                $itemCredit = [];
                foreach ($cols as $pos => $c) {
                    $m = $final[$pos];
                    $credit = self::credit((string) ($s['cells'][$pos] ?? ''));
                    if ($credit === null || !in_array($m['kind'], ['item', 'week'], true)) {
                        continue;
                    }
                    $started = in_array(self::state((string) $s['cells'][$pos]), ['started'], true);
                    if ($m['kind'] === 'item') {
                        $itemCredit[$m['item_id']] = [$credit, $started];
                        if (($items[$m['item_id']]['tier'] ?? 'core') === 'core') {
                            $scored[] = $credit;
                        }
                    } else {
                        $weekCredits[$m['week_no']][] = [$credit, $started];
                        $scored[] = $credit;
                    }
                }
                // item-mode (individual lessons) core items take the aggregate of their week's non-mission columns
                foreach ($weekCredits as $wn => $list) {
                    foreach ($items as $iid => $it) {
                        if ((int) $it['week_no'] === $wn && $it['tier'] === 'core' && $it['ka_assign_mode'] === 'items') {
                            $vals = array_column($list, 0);
                            $anyStarted = (bool) array_filter($list, static fn($x) => $x[1]);
                            $itemCredit[$iid] = [array_sum($vals) / count($vals), $anyStarted, min($vals) >= 100.0];
                        }
                    }
                }
                foreach ($itemCredit as $iid => $v) {
                    if (!isset($existing[$iid]) || $existing[$iid]['source'] === 'staff') {
                        continue;
                    }
                    [$credit, $started] = $v;
                    $complete = $v[2] ?? ($credit >= 100.0);
                    $status = $complete ? 'completed' : (($credit > 0 || $started) ? 'in_progress' : 'not_started');
                    $score = round($credit, 2);
                    $old = $existing[$iid];
                    if ($old['status'] === $status && $old['score_pct'] !== null && abs((float) $old['score_pct'] - $score) < 0.005 && $old['source'] === 'ka_import') {
                        continue;
                    }
                    Db::exec(
                        'UPDATE lms_progress SET status = ?, score_pct = ?, source = ?, completed_at = ? WHERE enrollment_id = ? AND item_id = ?',
                        [$status, $score, 'ka_import', $status === 'completed' ? ($old['completed_at'] ?? $now) : null, $enrol, $iid]
                    );
                    $progressUpdated++;
                }
                if ($scored) {
                    Db::upsert('lms_ka_snapshots', [
                        'import_id' => $importId, 'enrollment_id' => $enrol, 'ka_percent_completed' => $s['percent'],
                        'ka_score' => round(array_sum($scored) / count($scored), 2),
                        'items_completed' => count(array_filter($scored, static fn($x) => $x >= 100.0)), 'items_assigned' => count($scored),
                    ], ['import_id', 'enrollment_id']);
                    $snapshots++;
                }
            }

            $missing = array_values(array_filter($learners, static fn($l) => !isset($who[(int) $l['id']])));
            if ($missing) {
                $names = implode(', ', array_map(static fn($l) => $l['ka_display_name'] !== '' ? $l['ka_display_name'] : ($l['full_name'] ?: $l['invite_email']), array_slice($missing, 0, 8)));
                Db::insertIgnore('lms_staff_tasks', [
                    'cohort_id' => $cohortId, 'role' => 'program_lead', 'kind' => 'ka_missing',
                    'title' => mb_substr(count($missing) . ' learner' . (count($missing) === 1 ? ' is' : 's are') . ' not in the Khan class: ' . $names, 0, 200),
                    'url' => '/lead/cohorts/' . $cohortId, 'due_at' => null, 'dedupe_key' => 'ka-missing-' . $importId, 'created_at' => $now,
                ]);
            }
            $unmapped = count(array_filter($final, static fn($m) => in_array($m['kind'], ['unmapped', 'ambiguous'], true)));
            $summary = [
                'learners_updated' => $snapshots, 'progress_rows_changed' => $progressUpdated,
                'learners_missing' => count($missing), 'columns_left_out' => $unmapped,
                'students_not_matched' => count($students) - count($who),
            ];
            $data['applied'] = $summary;
            Db::exec('UPDATE lms_ka_imports SET status = ?, applied_at = ?, summary_json = ?, students_matched = ? WHERE id = ?',
                ['applied', $now, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), count($who), $importId]);
            Audit::log($userId, 'ka_import.apply', 'ka_import', $importId, $summary);
            return $summary;
        });
    }

    public static function discard(int $importId, int $userId): void
    {
        $n = Db::exec("UPDATE lms_ka_imports SET status = 'discarded' WHERE id = ? AND status IN ('parsed','needs_matching')", [$importId]);
        if ($n > 0) {
            Audit::log($userId, 'ka_import.discard', 'ka_import', $importId);
        }
    }

    // ------------------------------------------------------------------ reading scores

    /**
     * Khan score and score relative to the cohort-track's top scorer (SOP §9.3), from the latest applied import.
     * @return array<int,array{score:float,relative:float,completed:int,assigned:int,percent:?float}> keyed by enrolment id
     */
    public static function standings(int $cohortId, int $trackId): array
    {
        $id = Db::val("SELECT MAX(id) FROM lms_ka_imports WHERE cohort_id = ? AND track_id = ? AND status = 'applied'", [$cohortId, $trackId]);
        if ($id === null) {
            return [];
        }
        $rows = Db::all('SELECT enrollment_id, ka_score, ka_percent_completed, items_completed, items_assigned FROM lms_ka_snapshots WHERE import_id = ?', [$id]);
        $top = 0.0;
        foreach ($rows as $r) {
            $top = max($top, (float) $r['ka_score']);
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['enrollment_id']] = [
                'score' => (float) $r['ka_score'], 'relative' => $top > 0 ? round(100 * (float) $r['ka_score'] / $top, 1) : 0.0,
                'completed' => (int) $r['items_completed'], 'assigned' => (int) $r['items_assigned'],
                'percent' => $r['ka_percent_completed'] !== null ? (float) $r['ka_percent_completed'] : null,
            ];
        }
        return $out;
    }

    /** @return ?array{score:float,relative:float,completed:int,assigned:int,percent:?float,updated_at:string} */
    public static function forLearner(int $enrolmentId): ?array
    {
        $e = Db::one('SELECT cohort_id, track_id FROM lms_enrollments WHERE id = ?', [$enrolmentId]);
        if ($e === null) {
            return null;
        }
        $st = self::standings((int) $e['cohort_id'], (int) $e['track_id']);
        if (!isset($st[$enrolmentId])) {
            return null;
        }
        $at = (string) Db::val("SELECT applied_at FROM lms_ka_imports WHERE cohort_id = ? AND track_id = ? AND status = 'applied' ORDER BY id DESC LIMIT 1", [$e['cohort_id'], $e['track_id']]);
        return $st[$enrolmentId] + ['updated_at' => $at];
    }

    /** When Khan progress was last imported for a cohort-track (UTC string) or null. */
    public static function lastImportAt(int $cohortId, int $trackId): ?string
    {
        $v = Db::val("SELECT applied_at FROM lms_ka_imports WHERE cohort_id = ? AND track_id = ? AND status = 'applied' ORDER BY id DESC LIMIT 1", [$cohortId, $trackId]);
        return $v === null ? null : (string) $v;
    }
}
