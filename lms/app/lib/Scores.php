<?php
declare(strict_types=1);

namespace Lms;

/**
 * Score runs (SOP §9): Final = (Quiz % + Khan % relative to the top scorer) / 2, ranked inside each track, ties sharing a rank.
 * Interim runs can be published to learners (own row only). The final run needs the Education Lead's approval and is immutable after it.
 */
final class Scores
{
    /** The columns of the SOP score sheet, in order. */
    public const CSV_HEADER = ['Name', 'Email', 'Track', 'Quiz score', 'Quiz %', 'Khan score', 'Khan % of top', 'Average', 'Rank', 'Recommendation letter', 'Extensions used', 'Notes'];

    // ------------------------------------------------------------------ quiz scores

    public static function setQuiz(int $enrolmentId, ?float $pct, ?float $score, int $userId): void
    {
        if ($pct === null) {
            Db::exec('DELETE FROM lms_quiz_scores WHERE enrollment_id = ?', [$enrolmentId]);
            return;
        }
        if ($pct < 0 || $pct > 100) {
            throw new DomainError('quiz_range', 'A quiz percentage must be between 0 and 100.');
        }
        Db::upsert('lms_quiz_scores', ['enrollment_id' => $enrolmentId, 'quiz_score' => $score, 'quiz_pct' => round($pct, 2), 'updated_by' => $userId, 'updated_at' => Db::now()], ['enrollment_id']);
    }

    /**
     * CSV with a header row containing an email column and a "quiz %" (or "percent") column, optionally "quiz score".
     * @return array{updated:int,unmatched:string[]}
     */
    public static function importQuizCsv(int $cohortId, string $csv, int $userId): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $rows = array_map(
            static fn(string $line): array => str_getcsv($line, escape: '\\'),
            preg_split('/\r\n|\n|\r/', trim($csv)) ?: [],
        );
        $head = array_map(static fn($h) => strtolower(trim((string) $h)), array_shift($rows) ?: []);
        $iEmail = array_search('email', $head, true);
        $iPct = false;
        foreach (['quiz %', 'quiz pct', 'percent', 'percentage', '%'] as $k) {
            if (($iPct = array_search($k, $head, true)) !== false) {
                break;
            }
        }
        $iScore = array_search('quiz score', $head, true);
        if ($iEmail === false || $iPct === false) {
            throw new DomainError('quiz_columns', 'The file needs a header row with "email" and "quiz %" columns.');
        }
        $updated = 0;
        $unmatched = [];
        foreach ($rows as $r) {
            $email = strtolower(trim((string) ($r[$iEmail] ?? '')));
            if ($email === '') {
                continue;
            }
            $pct = trim(str_replace('%', '', (string) ($r[$iPct] ?? '')));
            $eid = Db::val("SELECT id FROM lms_enrollments WHERE cohort_id = ? AND LOWER(invite_email) = ? AND status IN ('active','completed')", [$cohortId, $email]);
            if ($eid === null || !is_numeric($pct)) {
                $unmatched[] = $email;
                continue;
            }
            $score = $iScore !== false && is_numeric($r[$iScore] ?? null) ? (float) $r[$iScore] : null;
            self::setQuiz((int) $eid, (float) $pct, $score, $userId);
            $updated++;
        }
        return ['updated' => $updated, 'unmatched' => $unmatched];
    }

    // ------------------------------------------------------------------ runs

    /**
     * Compute a new run from the latest applied Khan imports and the entered quiz scores. Never overwrites an earlier run.
     * @return int run id
     */
    public static function compute(int $cohortId, string $kind, int $userId): int
    {
        if (!in_array($kind, ['interim', 'final'], true)) {
            throw new DomainError('bad_kind', 'A run is interim or final.');
        }
        $tracks = Db::all('SELECT DISTINCT track_id FROM lms_enrollments WHERE cohort_id = ?', [$cohortId]);
        $importIds = [];
        $rows = [];
        foreach ($tracks as $t) {
            $tid = (int) $t['track_id'];
            $iid = Db::val("SELECT MAX(id) FROM lms_ka_imports WHERE cohort_id = ? AND track_id = ? AND status = 'applied'", [$cohortId, $tid]);
            if ($iid !== null) {
                $importIds[] = (int) $iid;
            }
            $ka = KaImport::standings($cohortId, $tid);
            $seats = Db::all(
                "SELECT e.id, e.invite_email, e.status, COALESCE(NULLIF(u.full_name, ''), e.invite_email) AS name FROM lms_enrollments e LEFT JOIN lms_users u ON u.id = e.user_id
                 WHERE e.cohort_id = ? AND e.track_id = ? AND e.status IN ('active','completed')",
                [$cohortId, $tid]
            );
            $scored = [];
            foreach ($seats as $s) {
                $eid = (int) $s['id'];
                // A score typed or imported by staff wins; otherwise the quizzes taken in the LMS are used.
                $q = Db::one('SELECT quiz_score, quiz_pct FROM lms_quiz_scores WHERE enrollment_id = ?', [$eid]);
                $native = $q === null ? Quizzes::summary($eid) : null;
                if ($native !== null) {
                    $q = ['quiz_score' => $native['score'], 'quiz_pct' => $native['pct']];
                }
                $k = $ka[$eid] ?? null;
                $notes = [];
                if ($native !== null && $native['pending']) {
                    $notes[] = 'Written quiz answers not yet marked';
                }
                $parts = [];
                if ($q !== null) {
                    $parts[] = (float) $q['quiz_pct'];
                } else {
                    $notes[] = 'No quiz score';
                }
                if ($k !== null) {
                    $parts[] = (float) $k['relative'];
                } else {
                    $notes[] = 'No Khan score';
                }
                $avg = $parts ? round(array_sum($parts) / count($parts), 2) : null;
                $ext = (int) Db::val("SELECT COUNT(*) FROM lms_extension_requests WHERE enrollment_id = ? AND status = 'approved'", [$eid]);
                $letter = (int) Db::val("SELECT COUNT(*) FROM lms_recommendation_requests WHERE enrollment_id = ? AND status = 'approved'", [$eid]) > 0 ? 1 : 0;
                $scored[] = [
                    'enrollment_id' => $eid, 'name' => (string) $s['name'], 'quiz_score' => $q['quiz_score'] ?? null, 'quiz_pct' => $q['quiz_pct'] ?? null,
                    'ka_score' => $k['score'] ?? null, 'ka_rel_pct' => $k['relative'] ?? null, 'final_avg' => $avg,
                    'rec_letter' => $letter, 'extensions_count' => $ext, 'notes' => implode('; ', $notes),
                ];
            }
            usort($scored, static fn($a, $b) => ($b['final_avg'] ?? -1) <=> ($a['final_avg'] ?? -1) ?: strcasecmp($a['name'], $b['name']));
            $rank = 0;
            $prev = null;
            foreach ($scored as $i => $r) {
                if ($r['final_avg'] === null) {
                    $scored[$i]['rank_no'] = null;
                    continue;
                }
                if ($prev === null || abs($r['final_avg'] - $prev) > 0.0001) {
                    $rank = $i + 1;
                    $prev = $r['final_avg'];
                }
                $scored[$i]['rank_no'] = $rank;
            }
            $rows = array_merge($rows, $scored);
        }
        return Db::tx(static function () use ($cohortId, $kind, $userId, $importIds, $rows): int {
            $run = Db::insert('lms_score_runs', ['cohort_id' => $cohortId, 'kind' => $kind, 'ka_import_ids' => implode(',', $importIds), 'computed_by' => $userId, 'computed_at' => Db::now()]);
            foreach ($rows as $r) {
                Db::insert('lms_score_rows', [
                    'run_id' => $run, 'enrollment_id' => $r['enrollment_id'], 'quiz_score' => $r['quiz_score'], 'quiz_pct' => $r['quiz_pct'],
                    'ka_score' => $r['ka_score'], 'ka_rel_pct' => $r['ka_rel_pct'], 'final_avg' => $r['final_avg'], 'rank_no' => $r['rank_no'],
                    'rec_letter' => $r['rec_letter'], 'extensions_count' => $r['extensions_count'], 'notes' => $r['notes'],
                ]);
            }
            Audit::log($userId, 'scores.compute', 'cohort', $cohortId, ['run' => $run, 'kind' => $kind, 'rows' => count($rows)]);
            return $run;
        });
    }

    /** Education Lead (or admin) only. Approved runs never change. */
    public static function approve(int $runId, int $userId): void
    {
        $run = Db::one('SELECT id, kind, approved_at FROM lms_score_runs WHERE id = ?', [$runId]);
        if ($run === null) {
            throw new DomainError('no_run', 'That score run does not exist.');
        }
        if (!self::isApprover($userId)) {
            throw new DomainError('approver_only', 'Only the Education Lead approves score runs.');
        }
        if ($run['approved_at'] !== null) {
            throw new DomainError('already_approved', 'That run is already approved.');
        }
        Db::exec('UPDATE lms_score_runs SET approved_by = ?, approved_at = ? WHERE id = ?', [$userId, Db::now(), $runId]);
        Audit::log($userId, 'scores.approve', 'score_run', $runId);
    }

    /** Make an interim run visible to learners (own row and rank only). Final runs become visible once approved. */
    public static function publish(int $runId, int $userId): void
    {
        $run = Db::one('SELECT id, kind, approved_at, published_at FROM lms_score_runs WHERE id = ?', [$runId]);
        if ($run === null) {
            throw new DomainError('no_run', 'That score run does not exist.');
        }
        if ($run['kind'] === 'final' && $run['approved_at'] === null) {
            throw new DomainError('not_approved', 'A final run is published only after the Education Lead approves it.');
        }
        if ($run['published_at'] !== null) {
            return;
        }
        Db::exec('UPDATE lms_score_runs SET published_at = ? WHERE id = ?', [Db::now(), $runId]);
        $cohortId = (int) Db::val('SELECT cohort_id FROM lms_score_runs WHERE id = ?', [$runId]);
        foreach (Db::all("SELECT user_id FROM lms_enrollments WHERE cohort_id = ? AND status IN ('active','completed') AND user_id IS NOT NULL", [$cohortId]) as $u) {
            Notify::user((int) $u['user_id'], 'standings', $run['kind'] === 'final' ? 'Your final result is ready' : 'New standings are ready', 'Open My progress to see where you stand.', '/progress', "standings-$runId-" . $u['user_id']);
        }
        Audit::log($userId, 'scores.publish', 'score_run', $runId);
    }

    public static function isApprover(int $userId): bool
    {
        return (int) Db::val("SELECT COUNT(*) FROM lms_staff_roles WHERE user_id = ? AND role IN ('education_lead','admin')", [$userId]) > 0;
    }

    /** @return ?array<string,mixed> the newest approved final run of a cohort */
    public static function approvedFinal(int $cohortId): ?array
    {
        return Db::one("SELECT * FROM lms_score_runs WHERE cohort_id = ? AND kind = 'final' AND approved_at IS NOT NULL ORDER BY id DESC LIMIT 1", [$cohortId]);
    }

    /** @return array<int,array<string,mixed>> rows with name, email and track, best rank first */
    public static function rows(int $runId): array
    {
        return Db::all(
            "SELECT r.*, e.invite_email, t.title AS track_title, COALESCE(NULLIF(u.full_name, ''), e.invite_email) AS name,
                    (SELECT COUNT(*) FROM lms_score_rows r2 JOIN lms_enrollments e2 ON e2.id = r2.enrollment_id WHERE r2.run_id = r.run_id AND e2.track_id = e.track_id AND r2.rank_no IS NOT NULL) AS ranked_in_track
             FROM lms_score_rows r JOIN lms_enrollments e ON e.id = r.enrollment_id JOIN lms_tracks t ON t.id = e.track_id LEFT JOIN lms_users u ON u.id = e.user_id
             WHERE r.run_id = ? ORDER BY t.sort_order, COALESCE(r.rank_no, 9999), name",
            [$runId]
        );
    }

    /** What a learner may see: their own row from the newest published run (own rank among the people ranked in their track). */
    public static function forLearner(int $enrolmentId): ?array
    {
        $cohort = Db::val('SELECT cohort_id FROM lms_enrollments WHERE id = ?', [$enrolmentId]);
        if ($cohort === null) {
            return null;
        }
        $run = Db::one('SELECT id, kind, approved_at, published_at FROM lms_score_runs WHERE cohort_id = ? AND published_at IS NOT NULL ORDER BY id DESC LIMIT 1', [$cohort]);
        if ($run === null) {
            return null;
        }
        $row = Db::one(
            "SELECT r.quiz_pct, r.ka_rel_pct, r.final_avg, r.rank_no, r.extensions_count,
                    (SELECT COUNT(*) FROM lms_score_rows r2 JOIN lms_enrollments e2 ON e2.id = r2.enrollment_id WHERE r2.run_id = r.run_id AND e2.track_id = e.track_id AND r2.rank_no IS NOT NULL) AS ranked_in_track
             FROM lms_score_rows r JOIN lms_enrollments e ON e.id = r.enrollment_id WHERE r.run_id = ? AND r.enrollment_id = ?",
            [$run['id'], $enrolmentId]
        );
        return $row === null ? null : $row + ['kind' => $run['kind'], 'published_at' => $run['published_at']];
    }

    /** The score sheet as CSV (SOP §9.2 order), UTF-8 with a BOM so spreadsheets open it correctly. */
    public static function csv(int $runId): string
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, self::CSV_HEADER, escape: '\\');
        foreach (self::rows($runId) as $r) {
            $name = (string) $r['name'];
            fputcsv($out, [
                self::safe($name), self::safe((string) $r['invite_email']), $r['track_title'], $r['quiz_score'], $r['quiz_pct'], $r['ka_score'], $r['ka_rel_pct'],
                $r['final_avg'], $r['rank_no'], $r['rec_letter'] ? 'yes' : 'no', $r['extensions_count'], self::safe((string) $r['notes']),
            ], escape: '\\');
        }
        rewind($out);
        return "\xEF\xBB\xBF" . stream_get_contents($out);
    }

    /** Stops a spreadsheet from treating a cell as a formula. */
    private static function safe(string $v): string
    {
        return $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false ? "'" . $v : $v;
    }
}
