<?php
declare(strict_types=1);

namespace Lms;

/** Score runs: compute, enter quiz results, approve (Education Lead), publish, export. */
final class ScoreController
{
    private static function uid(): int
    {
        return (int) Auth::user()['id'];
    }

    public static function cohort(Request $r, array $p): Response
    {
        $c = Db::one('SELECT id, name, status FROM lms_cohorts WHERE id = ?', [(int) $p[0]]);
        if ($c === null) {
            return Response::notFound();
        }
        $runs = Db::all(
            "SELECT s.id, s.kind, s.computed_at, s.approved_at, s.published_at, u.full_name AS computed_by_name, (SELECT COUNT(*) FROM lms_score_rows w WHERE w.run_id = s.id) AS rows_count
             FROM lms_score_runs s LEFT JOIN lms_users u ON u.id = s.computed_by WHERE s.cohort_id = ? ORDER BY s.id DESC",
            [$c['id']]
        );
        $seats = Db::all(
            "SELECT e.id, e.invite_email, t.title AS track_title, COALESCE(NULLIF(u.full_name, ''), e.invite_email) AS name, q.quiz_pct, q.quiz_score
             FROM lms_enrollments e JOIN lms_tracks t ON t.id = e.track_id LEFT JOIN lms_users u ON u.id = e.user_id LEFT JOIN lms_quiz_scores q ON q.enrollment_id = e.id
             WHERE e.cohort_id = ? AND e.status IN ('active','completed') ORDER BY t.sort_order, name",
            [$c['id']]
        );
        return Response::html(View::page('lead/scores', ['c' => $c, 'runs' => $runs, 'seats' => $seats], 'Scores · ' . $c['name'], 'cohorts'));
    }

    public static function compute(Request $r, array $p): Response
    {
        $kind = $r->str('kind') === 'final' ? 'final' : 'interim';
        $run = Scores::compute((int) $p[0], $kind, self::uid());
        Flash::add('ok', 'The ' . $kind . ' run is ready to check.');
        return Response::redirect('/lead/scores/' . $run);
    }

    public static function quizSave(Request $r, array $p): Response
    {
        $cohort = (int) $p[0];
        $n = 0;
        foreach ($r->map('pct') as $eid => $val) {
            $val = trim((string) $val);
            $own = (int) Db::val('SELECT COUNT(*) FROM lms_enrollments WHERE id = ? AND cohort_id = ?', [(int) $eid, $cohort]);
            if (!$own) {
                continue;
            }
            if ($val === '') {
                Scores::setQuiz((int) $eid, null, null, self::uid());
            } elseif (is_numeric($val)) {
                Scores::setQuiz((int) $eid, (float) $val, null, self::uid());
                $n++;
            }
        }
        Flash::add('ok', 'Quiz results saved.');
        return Response::redirect('/lead/cohorts/' . $cohort . '/scores');
    }

    public static function quizImport(Request $r, array $p): Response
    {
        $csv = $r->upload('file', 512 * 1024);
        if ($csv === null) {
            throw new DomainError('no_file', 'Choose a CSV file first.');
        }
        $res = Scores::importQuizCsv((int) $p[0], $csv, self::uid());
        Flash::add('ok', $res['updated'] . ' quiz result(s) imported.' . ($res['unmatched'] ? ' Not matched: ' . implode(', ', array_slice($res['unmatched'], 0, 8)) . (count($res['unmatched']) > 8 ? ' and more' : '') . '.' : ''));
        return Response::redirect('/lead/cohorts/' . (int) $p[0] . '/scores');
    }

    public static function run(Request $r, array $p): Response
    {
        $run = Db::one('SELECT s.*, c.name AS cohort_name FROM lms_score_runs s JOIN lms_cohorts c ON c.id = s.cohort_id WHERE s.id = ?', [(int) $p[0]]);
        if ($run === null) {
            return Response::notFound();
        }
        return Response::html(View::page('lead/score_run', [
            'run' => $run, 'rows' => Scores::rows((int) $run['id']), 'canApprove' => Auth::hasAnyRole(['education_lead', 'admin']),
        ], 'Score run ' . $run['id'], 'cohorts'));
    }

    public static function csv(Request $r, array $p): Response
    {
        $run = Db::one('SELECT s.id, c.name FROM lms_score_runs s JOIN lms_cohorts c ON c.id = s.cohort_id WHERE s.id = ?', [(int) $p[0]]);
        if ($run === null) {
            return Response::notFound();
        }
        $name = preg_replace('/[^A-Za-z0-9]+/', '-', (string) $run['name']);
        Audit::log(self::uid(), 'scores.export', 'score_run', (int) $run['id']);
        return new Response(200, Scores::csv((int) $run['id']), [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="scores-' . trim((string) $name, '-') . '-run' . (int) $run['id'] . '.csv"',
        ]);
    }

    public static function approve(Request $r, array $p): Response
    {
        Scores::approve((int) $p[0], self::uid());
        Flash::add('ok', 'Approved. This run can no longer change. Certificates can now be prepared.');
        return Response::redirect('/lead/scores/' . (int) $p[0]);
    }

    public static function publish(Request $r, array $p): Response
    {
        Scores::publish((int) $p[0], self::uid());
        Flash::add('ok', 'Published. Each learner can see their own result and rank.');
        return Response::redirect('/lead/scores/' . (int) $p[0]);
    }
}
