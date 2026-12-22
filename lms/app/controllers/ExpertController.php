<?php
declare(strict_types=1);

namespace Lms;

/** Expert-session library, video progress and quizzes, for learners and staff. */
final class ExpertController
{
    private static function uid(): int
    {
        return (int) Auth::user()['id'];
    }

    // ------------------------------------------------------------------ learner

    public static function library(Request $r): Response
    {
        return LearnerController::page(static function (array $seat): Response {
            return Response::html(View::page('experts/library', [
                'seat' => $seat, 'sessions' => Quizzes::library((int) $seat['id']),
                'faq' => Faq::block('expert.library', ['seat' => $seat], 'Recordings'),
            ], 'Expert sessions', 'experts'));
        });
    }

    public static function watch(Request $r, array $p): Response
    {
        return LearnerController::page(static function (array $seat) use ($r, $p): Response {
            $id = (int) $p[0];
            $item = Quizzes::itemFor((int) $seat['id'], $id, 'expert_video');
            if ($item === null) {
                return Response::notFound();
            }
            $s = Quizzes::session($id);
            $lowData = !empty(Auth::user()['low_data_mode']);
            $resp = Response::html(View::page('experts/watch', ['s' => $s, 'item' => $item, 'lowData' => $lowData && $r->str('play') !== '1'], $s['title'], 'experts'));
            if ($s['youtube_id'] !== '') { // only this page may load the YouTube player
                $resp->headers['Content-Security-Policy'] = "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self' https://www.youtube.com; frame-src https://www.youtube-nocookie.com https://www.youtube.com; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";
                $resp->headers['Referrer-Policy'] = 'strict-origin-when-cross-origin';
            }
            return $resp;
        });
    }

    public static function videoProgress(Request $r): Response
    {
        return LearnerController::page(static function (array $seat) use ($r): Response {
            if (!RateLimit::hit('video', (string) self::uid(), 240, 3600)) {
                return Response::json(['ok' => false, 'message' => 'Slow down.'], 429);
            }
            $pct = Quizzes::watched((int) $seat['id'], $r->int('session'), $r->int('pct'));
            return Response::json(['ok' => true, 'pct' => $pct, 'quiz_open' => $pct >= Quizzes::WATCH_GATE]);
        });
    }

    public static function quiz(Request $r, array $p): Response
    {
        return LearnerController::page(static function (array $seat) use ($p): Response {
            $id = (int) $p[0];
            $st = Quizzes::state((int) $seat['id'], $id);
            $questions = Quizzes::questions($id);
            if ((int) $st['quiz']['shuffle'] === 1) {
                // A stable shuffle per learner, so a reload does not move the options around.
                $key = static fn(string $s): string => hash('sha256', $seat['id'] . '|' . $s);
                foreach ($questions as &$q) {
                    usort($q['options'], static fn($a, $b) => $key($q['id'] . $a['id']) <=> $key($q['id'] . $b['id']));
                }
                unset($q);
            }
            $attempt = Db::one('SELECT score_pct, needs_review, submitted_at FROM lms_quiz_attempts WHERE enrollment_id = ? AND quiz_id = ? ORDER BY id DESC LIMIT 1', [$seat['id'], $id]);
            return Response::html(View::page('experts/quiz', ['st' => $st, 'questions' => $questions, 'attempt' => $attempt], $st['quiz']['title'], 'experts'));
        });
    }

    public static function submit(Request $r, array $p): Response
    {
        return LearnerController::page(static function (array $seat) use ($r, $p): Response {
            $answers = $r->input()['q'] ?? [];
            $res = Quizzes::submit((int) $seat['id'], (int) $p[0], is_array($answers) ? $answers : []);
            Flash::add('ok', $res['needs_review'] ? 'Answers received. Your written answers will be marked by the team; your score may rise.' : 'Answers received. You scored ' . round((float) $res['score']) . '%.');
            return Response::redirect('/quiz/' . (int) $p[0]);
        });
    }

    // ------------------------------------------------------------------ staff

    public static function manage(Request $r): Response
    {
        $sessions = Db::all(
            'SELECT s.*, q.id AS quiz_id, (SELECT COUNT(*) FROM lms_quiz_questions x WHERE x.quiz_id = q.id) AS questions,
                    (SELECT COUNT(*) FROM lms_curriculum_items i WHERE i.expert_session_id = s.id AND i.kind = ?) AS placements
             FROM lms_expert_sessions s LEFT JOIN lms_quizzes q ON q.expert_session_id = s.id ORDER BY s.id DESC',
            ['expert_video']
        );
        $review = Db::all(
            'SELECT a.id, a.answers_json, a.submitted_at, a.quiz_id, q.title, e.invite_email,
                    (SELECT COALESCE(SUM(points), 0) FROM lms_quiz_questions x WHERE x.quiz_id = a.quiz_id AND x.kind = ?) AS max_points
             FROM lms_quiz_attempts a JOIN lms_quizzes q ON q.id = a.quiz_id JOIN lms_enrollments e ON e.id = a.enrollment_id
             WHERE a.needs_review = 1 ORDER BY a.id LIMIT 50',
            ['short']
        );
        foreach ($review as &$a) {
            $given = json_decode((string) $a['answers_json'], true)['answers'] ?? [];
            $a['written'] = [];
            foreach (Db::all("SELECT id, prompt FROM lms_quiz_questions WHERE quiz_id = ? AND kind = 'short' ORDER BY sort_order", [$a['quiz_id']]) as $q) {
                $a['written'][] = ['prompt' => $q['prompt'], 'answer' => (string) ($given[$q['id']] ?? '')];
            }
        }
        unset($a);
        return Response::html(View::page('experts/manage', ['sessions' => $sessions, 'review' => $review], 'Expert sessions and quizzes', 'experts'));
    }

    public static function create(Request $r): Response
    {
        $id = Quizzes::saveSession(null, $r->input(), self::uid());
        Flash::add('ok', 'Session saved. Now add its quiz and place it in a week.');
        return Response::redirect('/lead/experts/' . $id);
    }

    public static function edit(Request $r, array $p): Response
    {
        $id = (int) $p[0];
        $s = Quizzes::session($id);
        return Response::html(View::page('experts/edit', [
            's' => $s,
            'questions' => $s['quiz_id'] ? Quizzes::questions((int) $s['quiz_id']) : [],
            'attempts' => $s['quiz_id'] ? (int) Db::val('SELECT COUNT(*) FROM lms_quiz_attempts WHERE quiz_id = ?', [$s['quiz_id']]) : 0,
            'placements' => Db::all(
                "SELECT i.version_id, i.track_id, i.week_no, t.title AS track_title, v.label FROM lms_curriculum_items i JOIN lms_tracks t ON t.id = i.track_id JOIN lms_curriculum_versions v ON v.id = i.version_id
                 WHERE i.expert_session_id = ? AND i.kind = 'expert_video' ORDER BY v.id DESC, t.sort_order, i.week_no", [$id]),
            'versions' => Db::all('SELECT id, label FROM lms_curriculum_versions ORDER BY id DESC'),
            'tracks' => Db::all('SELECT id, title FROM lms_tracks ORDER BY sort_order'),
        ], $s['title'], 'experts'));
    }

    public static function update(Request $r, array $p): Response
    {
        Quizzes::saveSession((int) $p[0], $r->input(), self::uid());
        Flash::add('ok', 'Saved.');
        return Response::redirect('/lead/experts/' . (int) $p[0]);
    }

    public static function importQuiz(Request $r, array $p): Response
    {
        $csv = $r->upload('questions', 500_000) ?? '';
        if (trim($csv) === '') {
            $csv = (string) ($r->input()['csv'] ?? '');
        }
        if (trim($csv) === '') {
            throw new DomainError('no_file', 'Choose a CSV file or paste the rows.');
        }
        $n = Quizzes::importQuestions((int) $p[0], $csv, self::uid(), $r->int('max_attempts', 1));
        Flash::add('ok', "Quiz saved with $n question" . ($n === 1 ? '' : 's') . '.');
        return Response::redirect('/lead/experts/' . (int) $p[0]);
    }

    public static function place(Request $r, array $p): Response
    {
        $tracks = array_filter(array_map('intval', (array) ($r->input()['tracks'] ?? [])));
        if (!$tracks) {
            throw new DomainError('no_tracks', 'Tick at least one track.');
        }
        foreach ($tracks as $t) {
            Quizzes::place((int) $p[0], $r->int('version_id'), $t, $r->int('week'), self::uid());
        }
        Flash::add('ok', 'Placed in the week.');
        return Response::redirect('/lead/experts/' . (int) $p[0]);
    }

    public static function unplace(Request $r, array $p): Response
    {
        Quizzes::unplace((int) $p[0], $r->int('version_id'), $r->int('track_id'), $r->int('week'), self::uid());
        Flash::add('ok', 'Removed from the week.');
        return Response::redirect('/lead/experts/' . (int) $p[0]);
    }

    public static function grade(Request $r, array $p): Response
    {
        if (!is_numeric($r->str('points'))) {
            throw new DomainError('bad_points', 'Type the points to award.');
        }
        Quizzes::grade((int) $p[0], (float) $r->str('points'), self::uid());
        Flash::add('ok', 'Marked.');
        return Response::redirect('/lead/experts');
    }
}
