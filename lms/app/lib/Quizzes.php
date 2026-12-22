<?php
declare(strict_types=1);

namespace Lms;

use DateTimeImmutable;

/**
 * Expert sessions and their quizzes (plan §5.4, §11.1). A session placed in a track-week becomes two required items
 * (watch, then quiz) in that curriculum version, so due dates, extensions and the overdue list treat them like any other work.
 *
 * Rules: the quiz opens once 80% of the video is watched, closes at the learner's own due date, and allows one attempt
 * by default. Choice questions are marked at once; short answers wait for staff. Quiz % = the mean over quizzes that are
 * past due or already answered (a missed quiz counts 0).
 */
final class Quizzes
{
    public const WATCH_GATE = 80;
    private const LETTERS = ['a', 'b', 'c', 'd', 'e', 'f'];

    // ------------------------------------------------------------------ sessions (staff)

    public static function youtubeId(string $input): string
    {
        $input = trim($input);
        if ($input === '') {
            return '';
        }
        if (preg_match('#(?:youtu\.be/|youtube(?:-nocookie)?\.com/(?:watch\?(?:[^ ]*&)?v=|embed/|shorts/|live/))([A-Za-z0-9_-]{11})#', $input, $m)) {
            return $m[1];
        }
        if (preg_match('/^[A-Za-z0-9_-]{11}$/', $input)) {
            return $input;
        }
        throw new DomainError('bad_video', 'Paste a YouTube link or the 11-character video id.');
    }

    /** @param array<string,mixed> $in */
    public static function saveSession(?int $id, array $in, int $actorId): int
    {
        $title = trim((string) ($in['title'] ?? ''));
        $name = trim((string) ($in['expert_name'] ?? ''));
        if ($title === '' || $name === '') {
            throw new DomainError('missing', 'Give the session a title and the expert\'s name.');
        }
        $row = [
            'expert_name' => mb_substr($name, 0, 120), 'expert_role' => mb_substr(trim((string) ($in['expert_role'] ?? '')), 0, 200),
            'title' => mb_substr($title, 0, 200), 'youtube_id' => self::youtubeId((string) ($in['youtube'] ?? '')),
            'duration_sec' => max(0, min(36000, (int) ($in['duration_min'] ?? 0) * 60)),
            'approx_mb_360p' => max(0, min(5000, (int) ($in['approx_mb'] ?? 0))),
            'resources_md' => mb_substr(trim((string) ($in['resources_md'] ?? '')), 0, 5000),
            'is_employability' => empty($in['is_employability']) ? 0 : 1,
        ];
        if ($id === null) {
            $id = Db::insert('lms_expert_sessions', $row + ['created_at' => Db::now()]);
        } else {
            self::session($id);
            Db::exec('UPDATE lms_expert_sessions SET expert_name = ?, expert_role = ?, title = ?, youtube_id = ?, duration_sec = ?, approx_mb_360p = ?, resources_md = ?, is_employability = ? WHERE id = ?', [...array_values($row), $id]);
        }
        Audit::log($actorId, 'expert.save', 'expert_session', $id);
        return $id;
    }

    /** @return array<string,mixed> */
    public static function session(int $id): array
    {
        return Db::one('SELECT s.*, q.id AS quiz_id FROM lms_expert_sessions s LEFT JOIN lms_quizzes q ON q.expert_session_id = s.id WHERE s.id = ?', [$id])
            ?? throw new DomainError('no_session', 'That session does not exist.');
    }

    /**
     * Columns: question, type (single|multi|short), a, b, c, d, e, f, answer (letters such as "b" or "a c"), points.
     * Replaces the quiz's questions; refused once anyone has answered it.
     * @return int number of questions
     */
    public static function importQuestions(int $sessionId, string $csv, int $actorId, int $maxAttempts = 1): int
    {
        $s = self::session($sessionId);
        if ($s['quiz_id'] !== null && (int) Db::val('SELECT COUNT(*) FROM lms_quiz_attempts WHERE quiz_id = ?', [$s['quiz_id']]) > 0) {
            throw new DomainError('quiz_used', 'Learners have already answered this quiz, so its questions can no longer be replaced.');
        }
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $csv);
        rewind($fh);
        $head = array_map(static fn($h) => strtolower(trim((string) $h)), fgetcsv($fh, null, ',', '"', '') ?: []);
        if (!in_array('question', $head, true) || !in_array('answer', $head, true)) {
            throw new DomainError('quiz_columns', 'The file needs a header row with at least "question", "type", "a", "b" and "answer".');
        }
        $questions = [];
        $line = 1;
        while (($cells = fgetcsv($fh, null, ',', '"', '')) !== false) {
            $line++;
            if ($cells === [null] || trim(implode('', array_map('strval', $cells))) === '') {
                continue;
            }
            $r = [];
            foreach ($head as $i => $h) {
                $r[$h] = trim((string) ($cells[$i] ?? ''));
            }
            $kind = strtolower($r['type'] ?? '') ?: 'single';
            if (!in_array($kind, ['single', 'multi', 'short'], true) || ($r['question'] ?? '') === '') {
                throw new DomainError('quiz_row', "Line $line: needs a question and a type of single, multi or short.");
            }
            $options = [];
            $answer = [];
            if ($kind !== 'short') {
                foreach (self::LETTERS as $l) {
                    if (($r[$l] ?? '') !== '') {
                        $options[] = ['id' => $l, 'text' => $r[$l]];
                    }
                }
                $answer = array_values(array_unique(preg_split('/[^a-f]+/', strtolower($r['answer']), -1, PREG_SPLIT_NO_EMPTY) ?: []));
                sort($answer);
                if (count($options) < 2 || !$answer || array_diff($answer, array_column($options, 'id')) || ($kind === 'single' && count($answer) !== 1)) {
                    throw new DomainError('quiz_row', "Line $line: give at least two options and an answer that matches them" . ($kind === 'single' ? ' (exactly one letter).' : '.'));
                }
            }
            $points = is_numeric($r['points'] ?? '') ? (float) $r['points'] : 1.0;
            if ($points <= 0 || $points > 100) {
                throw new DomainError('quiz_row', "Line $line: points must be between 0 and 100.");
            }
            $questions[] = ['kind' => $kind, 'prompt' => $r['question'], 'options_json' => json_encode($options, JSON_UNESCAPED_UNICODE), 'answer_json' => json_encode($answer), 'points' => $points];
        }
        fclose($fh);
        if (!$questions || count($questions) > 100) {
            throw new DomainError('quiz_empty', 'A quiz needs between 1 and 100 questions.');
        }
        return Db::tx(static function () use ($s, $sessionId, $questions, $actorId, $maxAttempts): int {
            $quizId = $s['quiz_id'] !== null ? (int) $s['quiz_id']
                : Db::insert('lms_quizzes', ['expert_session_id' => $sessionId, 'title' => mb_substr('Quiz: ' . $s['title'], 0, 200)]);
            Db::exec('UPDATE lms_quizzes SET max_attempts = ? WHERE id = ?', [max(1, min(5, $maxAttempts)), $quizId]);
            Db::exec('DELETE FROM lms_quiz_questions WHERE quiz_id = ?', [$quizId]);
            foreach ($questions as $i => $q) {
                Db::insert('lms_quiz_questions', $q + ['quiz_id' => $quizId, 'sort_order' => $i]);
            }
            Audit::log($actorId, 'quiz.import', 'quiz', $quizId, ['questions' => count($questions)]);
            // A quiz added after the session was already placed in weeks joins those weeks now.
            foreach (Db::all("SELECT version_id, track_id, week_no FROM lms_curriculum_items WHERE expert_session_id = ? AND kind = 'expert_video'", [$sessionId]) as $p) {
                self::place($sessionId, (int) $p['version_id'], (int) $p['track_id'], (int) $p['week_no'], $actorId);
            }
            return count($questions);
        });
    }

    /** Places the session (and its quiz) into a track-week of a curriculum version. Safe to repeat. */
    public static function place(int $sessionId, int $versionId, int $trackId, int $week, int $actorId): void
    {
        $s = self::session($sessionId);
        if ($week < 1 || $week > Calendar::CURRICULUM_WEEKS - 1) {
            throw new DomainError('bad_week', 'Sessions go in Weeks 1 to ' . (Calendar::CURRICULUM_WEEKS - 1) . '.');
        }
        if (Db::val('SELECT 1 FROM lms_week_themes WHERE version_id = ? AND track_id = ? AND week_no = ?', [$versionId, $trackId, $week]) === null) {
            throw new DomainError('no_week', 'That curriculum version has no such track and week.');
        }
        $isNew = Db::val("SELECT 1 FROM lms_curriculum_items WHERE version_id = ? AND track_id = ? AND week_no = ? AND expert_session_id = ? AND kind = 'expert_video'", [$versionId, $trackId, $week, $sessionId]) === null;
        if ($isNew && Db::val("SELECT 1 FROM lms_cohort_weeks w JOIN lms_cohorts c ON c.id = w.cohort_id WHERE c.version_id = ? AND c.status IN ('running','graduation') AND w.week_no = ? AND w.due_at < ?", [$versionId, $week, Db::now()]) !== null) {
            throw new DomainError('week_over', 'A running cohort is already past that week\'s deadline. Choose a later week so nobody is marked late.');
        }
        Db::tx(static function () use ($s, $sessionId, $versionId, $trackId, $week, $actorId): void {
            $base = ['version_id' => $versionId, 'track_id' => $trackId, 'week_no' => $week, 'expert_session_id' => $sessionId, 'ka_assign_mode' => 'none', 'tier' => 'core'];
            $have = static fn(string $kind): bool => Db::val('SELECT 1 FROM lms_curriculum_items WHERE version_id = ? AND track_id = ? AND week_no = ? AND expert_session_id = ? AND kind = ?', [$versionId, $trackId, $week, $sessionId, $kind]) !== null;
            if (!$have('expert_video')) {
                Db::insert('lms_curriculum_items', $base + ['kind' => 'expert_video', 'title' => mb_substr('Watch: ' . $s['title'], 0, 255), 'subject' => 'Expert session', 'est_minutes' => (int) ceil((int) $s['duration_sec'] / 60), 'counts_toward' => 'none', 'sort_order' => -2]);
            }
            $quizId = Db::val('SELECT id FROM lms_quizzes WHERE expert_session_id = ?', [$sessionId]);
            if ($quizId !== null && !$have('quiz')) {
                Db::insert('lms_curriculum_items', $base + ['kind' => 'quiz', 'quiz_id' => (int) $quizId, 'title' => mb_substr('Quiz: ' . $s['title'], 0, 255), 'subject' => 'Expert session', 'counts_toward' => 'quiz', 'sort_order' => -1]);
            }
            foreach (Db::all("SELECT e.id FROM lms_enrollments e JOIN lms_cohorts c ON c.id = e.cohort_id WHERE c.version_id = ? AND e.track_id = ? AND e.status = 'active'", [$versionId, $trackId]) as $e) {
                Progress::ensureRows((int) $e['id']);
            }
            Audit::log($actorId, 'expert.place', 'expert_session', $sessionId, ['version' => $versionId, 'track' => $trackId, 'week' => $week]);
        });
    }

    /** Removes a placement that nobody has started yet. */
    public static function unplace(int $sessionId, int $versionId, int $trackId, int $week, int $actorId): void
    {
        $ids = array_map(static fn($r) => (int) $r['id'], Db::all('SELECT id FROM lms_curriculum_items WHERE version_id = ? AND track_id = ? AND week_no = ? AND expert_session_id = ?', [$versionId, $trackId, $week, $sessionId]));
        if (!$ids) {
            return;
        }
        $marks = Db::marks(count($ids));
        if ((int) Db::val("SELECT COUNT(*) FROM lms_progress WHERE item_id IN ($marks) AND (status <> 'not_started' OR watch_pct > 0)", $ids) > 0) {
            throw new DomainError('in_use', 'Some learners have already started this, so it stays in the week.');
        }
        Db::tx(static function () use ($ids, $marks, $sessionId, $actorId): void {
            Db::exec("DELETE FROM lms_progress WHERE item_id IN ($marks)", $ids);
            Db::exec("DELETE FROM lms_curriculum_items WHERE id IN ($marks)", $ids);
            Audit::log($actorId, 'expert.unplace', 'expert_session', $sessionId);
        });
    }

    // ------------------------------------------------------------------ learner

    /** The learner's item of a kind for a session, from their own track and curriculum version. */
    public static function itemFor(int $enrolmentId, int $sessionId, string $kind): ?array
    {
        return Db::one(
            'SELECT i.id, i.week_no, p.due_at, p.status, p.score_pct, p.watch_pct
             FROM lms_enrollments e JOIN lms_cohorts c ON c.id = e.cohort_id
             JOIN lms_curriculum_items i ON i.version_id = c.version_id AND i.track_id = e.track_id AND i.expert_session_id = ? AND i.kind = ?
             JOIN lms_progress p ON p.item_id = i.id AND p.enrollment_id = e.id
             WHERE e.id = ? ORDER BY i.week_no LIMIT 1',
            [$sessionId, $kind, $enrolmentId]
        );
    }

    /** Sessions released to this learner, in week order. @return array<int,array<string,mixed>> */
    public static function library(int $enrolmentId): array
    {
        return Db::all(
            "SELECT s.*, i.week_no, p.watch_pct, p.status AS video_status, q.id AS quiz_id
             FROM lms_enrollments e JOIN lms_cohorts c ON c.id = e.cohort_id
             JOIN lms_curriculum_items i ON i.version_id = c.version_id AND i.track_id = e.track_id AND i.kind = 'expert_video'
             JOIN lms_progress p ON p.item_id = i.id AND p.enrollment_id = e.id
             JOIN lms_expert_sessions s ON s.id = i.expert_session_id
             LEFT JOIN lms_quizzes q ON q.expert_session_id = s.id
             WHERE e.id = ? ORDER BY i.week_no, s.is_employability, s.id",
            [$enrolmentId]
        );
    }

    /** Records how much of a video has been watched (never goes down). @return int stored percentage */
    public static function watched(int $enrolmentId, int $sessionId, int $pct): int
    {
        $item = self::itemFor($enrolmentId, $sessionId, 'expert_video') ?? throw new DomainError('not_released', 'That session is not open to you yet.');
        $new = max((int) $item['watch_pct'], max(0, min(100, $pct)));
        $done = $new >= self::WATCH_GATE;
        Db::exec(
            "UPDATE lms_progress SET watch_pct = ?, status = ?, completed_at = COALESCE(completed_at, ?) WHERE enrollment_id = ? AND item_id = ?",
            [$new, $done || $item['status'] === 'completed' ? 'completed' : ($new > 0 ? 'in_progress' : 'not_started'), $done ? Db::now() : null, $enrolmentId, $item['id']]
        );
        return $new;
    }

    /** @return array<string,mixed> what the quiz page needs: item, quiz, attempts used, and why it is closed (or null) */
    public static function state(int $enrolmentId, int $quizId, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', Calendar::utc());
        $quiz = Db::one('SELECT q.*, s.youtube_id, s.title AS session_title FROM lms_quizzes q LEFT JOIN lms_expert_sessions s ON s.id = q.expert_session_id WHERE q.id = ?', [$quizId]);
        $item = $quiz === null ? null : self::itemFor($enrolmentId, (int) $quiz['expert_session_id'], 'quiz');
        if ($quiz === null || $item === null) {
            throw new DomainError('not_released', 'That quiz is not open to you yet.');
        }
        $used = (int) Db::val('SELECT COUNT(*) FROM lms_quiz_attempts WHERE enrollment_id = ? AND quiz_id = ?', [$enrolmentId, $quizId]);
        $video = self::itemFor($enrolmentId, (int) $quiz['expert_session_id'], 'expert_video');
        $closed = null;
        if ($used >= (int) $quiz['max_attempts']) {
            $closed = 'done';
        } elseif ((string) $item['due_at'] < Calendar::toDb($now)) {
            $closed = 'past_due';
        } elseif ($quiz['youtube_id'] !== '' && (int) ($video['watch_pct'] ?? 0) < self::WATCH_GATE) {
            $closed = 'watch_first';
        }
        return ['quiz' => $quiz, 'item' => $item, 'used' => $used, 'closed' => $closed, 'watched' => (int) ($video['watch_pct'] ?? 0)];
    }

    /** @return array<int,array<string,mixed>> */
    public static function questions(int $quizId): array
    {
        return array_map(static function (array $q): array {
            $q['options'] = json_decode((string) $q['options_json'], true) ?: [];
            return $q;
        }, Db::all('SELECT * FROM lms_quiz_questions WHERE quiz_id = ? ORDER BY sort_order, id', [$quizId]));
    }

    /**
     * @param array<int|string,mixed> $answers question id => letter, list of letters, or text
     * @return array{score:?float,needs_review:bool}
     */
    public static function submit(int $enrolmentId, int $quizId, array $answers, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', Calendar::utc());
        return Db::tx(static function () use ($enrolmentId, $quizId, $answers, $now): array {
            $st = self::state($enrolmentId, $quizId, $now);
            if ($st['closed'] !== null) {
                $why = ['done' => 'You have already answered this quiz.', 'past_due' => 'This quiz closed at its due date.', 'watch_first' => 'Watch at least ' . self::WATCH_GATE . '% of the session first.'];
                throw new DomainError('quiz_closed', $why[$st['closed']]);
            }
            $earned = 0.0;
            $total = 0.0;
            $review = false;
            $kept = [];
            foreach (self::questions($quizId) as $q) {
                $given = $answers[$q['id']] ?? null;
                $total += (float) $q['points'];
                if ($q['kind'] === 'short') {
                    $text = mb_substr(trim(is_string($given) ? $given : ''), 0, 2000);
                    $kept[$q['id']] = $text;
                    $review = $review || $text !== '';
                    continue;
                }
                $picked = array_values(array_unique(array_filter(is_array($given) ? $given : [$given], static fn($x) => is_string($x) && in_array($x, array_column($q['options'], 'id'), true))));
                sort($picked);
                $kept[$q['id']] = $picked;
                $correct = json_decode((string) $q['answer_json'], true) ?: [];
                sort($correct);
                if ($picked === $correct) {
                    $earned += (float) $q['points'];
                }
            }
            $pct = $total > 0 ? round(100 * $earned / $total, 2) : 0.0;
            Db::insert('lms_quiz_attempts', [
                'quiz_id' => $quizId, 'enrollment_id' => $enrolmentId,
                'answers_json' => json_encode(['answers' => $kept, 'auto' => $earned, 'total' => $total], JSON_UNESCAPED_UNICODE),
                'score_pct' => $pct, 'needs_review' => $review ? 1 : 0, 'submitted_at' => Calendar::toDb($now),
            ]);
            self::syncProgress($enrolmentId, $quizId, (int) $st['item']['id']);
            return ['score' => $pct, 'needs_review' => $review];
        });
    }

    /** The best attempt is the one that counts. */
    private static function syncProgress(int $enrolmentId, int $quizId, int $itemId): void
    {
        $best = Db::val('SELECT MAX(score_pct) FROM lms_quiz_attempts WHERE enrollment_id = ? AND quiz_id = ?', [$enrolmentId, $quizId]);
        Db::exec("UPDATE lms_progress SET status = 'completed', score_pct = ?, completed_at = COALESCE(completed_at, ?) WHERE enrollment_id = ? AND item_id = ?", [$best, Db::now(), $enrolmentId, $itemId]);
    }

    /** Staff award points for the short answers of one attempt. */
    public static function grade(int $attemptId, float $shortPoints, int $actorId): void
    {
        $a = Db::one('SELECT * FROM lms_quiz_attempts WHERE id = ? AND needs_review = 1', [$attemptId]) ?? throw new DomainError('no_attempt', 'That attempt is not waiting for marking.');
        $data = json_decode((string) $a['answers_json'], true) ?: [];
        $max = (float) Db::val("SELECT COALESCE(SUM(points), 0) FROM lms_quiz_questions WHERE quiz_id = ? AND kind = 'short'", [$a['quiz_id']]);
        if ($shortPoints < 0 || $shortPoints > $max) {
            throw new DomainError('bad_points', 'Award between 0 and ' . rtrim(rtrim(number_format($max, 2), '0'), '.') . ' points.');
        }
        $total = (float) ($data['total'] ?? 0);
        $pct = $total > 0 ? round(100 * ((float) ($data['auto'] ?? 0) + $shortPoints) / $total, 2) : 0.0;
        Db::exec('UPDATE lms_quiz_attempts SET score_pct = ?, needs_review = 0 WHERE id = ?', [$pct, $attemptId]);
        $item = Db::val("SELECT i.id FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id WHERE p.enrollment_id = ? AND i.quiz_id = ? AND i.kind = 'quiz'", [$a['enrollment_id'], $a['quiz_id']]);
        if ($item !== null) {
            self::syncProgress((int) $a['enrollment_id'], (int) $a['quiz_id'], (int) $item);
        }
        Audit::log($actorId, 'quiz.grade', 'quiz_attempt', $attemptId, ['points' => $shortPoints]);
    }

    /** @return array{pct:float,score:float,pending:bool}|null null when no quiz is due or answered yet */
    public static function summary(int $enrolmentId, ?DateTimeImmutable $now = null): ?array
    {
        $now ??= new DateTimeImmutable('now', Calendar::utc());
        $rows = Db::all(
            "SELECT p.due_at, p.status, p.score_pct, i.quiz_id,
                    (SELECT COUNT(*) FROM lms_quiz_attempts a WHERE a.enrollment_id = p.enrollment_id AND a.quiz_id = i.quiz_id AND a.needs_review = 1) AS waiting
             FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id
             WHERE p.enrollment_id = ? AND i.kind = 'quiz'",
            [$enrolmentId]
        );
        $scores = [];
        $pending = false;
        foreach ($rows as $r) {
            if ($r['status'] === 'completed') {
                $scores[] = (float) $r['score_pct'];
                $pending = $pending || (int) $r['waiting'] > 0;
            } elseif ((string) $r['due_at'] < Calendar::toDb($now)) {
                $scores[] = 0.0;
            }
        }
        return $scores ? ['pct' => round(array_sum($scores) / count($scores), 2), 'score' => round(array_sum($scores), 2), 'pending' => $pending] : null;
    }
}
