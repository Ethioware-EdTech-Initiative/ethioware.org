<?php
declare(strict_types=1);

namespace Lms;

/** The Week 7 capstone: a short title and summary and a link to the slides, reviewed by the Program Lead. Graduation attendance is recorded here too. */
final class Capstone
{
    public const MAX_TITLE = 200;
    public const MAX_SUMMARY = 1500;

    /** @return ?array<string,mixed> */
    public static function get(int $enrolmentId): ?array
    {
        return Db::one('SELECT enrollment_id, title, summary, slides_url, english_confirmed, submitted_at, reviewed_by, feedback FROM lms_capstones WHERE enrollment_id = ?', [$enrolmentId]);
    }

    /**
     * Save a capstone. Learners can edit it until the cohort closes; the first save stamps submitted_at.
     * @throws DomainError
     */
    public static function submit(int $enrolmentId, int $userId, string $title, string $summary, string $slidesUrl, bool $englishConfirmed, ?\DateTimeImmutable $now = null): void
    {
        $now ??= new \DateTimeImmutable('now', Calendar::utc());
        $e = Db::one('SELECT e.user_id, e.status, c.status AS cohort_status, c.id AS cohort_id FROM lms_enrollments e JOIN lms_cohorts c ON c.id = e.cohort_id WHERE e.id = ?', [$enrolmentId]);
        if ($e === null || (int) $e['user_id'] !== $userId) {
            throw new DomainError('not_yours', 'That seat is not yours.');
        }
        if ($e['status'] !== 'active' || !in_array($e['cohort_status'], ['running', 'graduation'], true)) {
            throw new DomainError('not_open', 'The capstone can be submitted while your cohort is running.');
        }
        $week7 = Db::one('SELECT released_at FROM lms_cohort_weeks WHERE cohort_id = ? AND week_no = ?', [$e['cohort_id'], Calendar::CURRICULUM_WEEKS]);
        if ($week7 === null || $week7['released_at'] === null) {
            throw new DomainError('not_released', 'The capstone opens with Week 7.');
        }
        $title = trim($title);
        $summary = trim($summary);
        $slidesUrl = trim($slidesUrl);
        if ($title === '' || mb_strlen($title) > self::MAX_TITLE) {
            throw new DomainError('title', 'Give your capstone a title of up to ' . self::MAX_TITLE . ' characters.');
        }
        if ($summary === '' || mb_strlen($summary) > self::MAX_SUMMARY) {
            throw new DomainError('summary', 'Write a short summary (up to ' . self::MAX_SUMMARY . ' characters).');
        }
        if (!preg_match('#^https://[^\s]+$#i', $slidesUrl) || strlen($slidesUrl) > 500) {
            throw new DomainError('slides_url', 'Paste the link to your slides (it must start with https://). Check that anyone with the link can view it.');
        }
        if (!$englishConfirmed) {
            throw new DomainError('english', 'Please confirm your presentation will be in English.');
        }
        $row = ['title' => $title, 'summary' => $summary, 'slides_url' => $slidesUrl, 'english_confirmed' => 1];
        if (self::get($enrolmentId) === null) {
            Db::insert('lms_capstones', $row + ['enrollment_id' => $enrolmentId, 'submitted_at' => Calendar::toDb($now)]);
            StaffTasks::task((int) $e['cohort_id'], 'program_lead', 'capstone_review', 'Review submitted capstones', '/lead/cohorts/' . (int) $e['cohort_id'] . '/graduation', Calendar::toDb($now->modify('+3 days')), 'capstones-' . (int) $e['cohort_id']);
        } else {
            Db::exec('UPDATE lms_capstones SET title = ?, summary = ?, slides_url = ?, english_confirmed = 1 WHERE enrollment_id = ?', [$title, $summary, $slidesUrl, $enrolmentId]);
        }
    }

    /** Program Lead feedback; the learner is told. */
    public static function review(int $enrolmentId, int $reviewerId, string $feedback): void
    {
        $c = self::get($enrolmentId);
        if ($c === null) {
            throw new DomainError('no_capstone', 'No capstone has been submitted yet.');
        }
        $feedback = trim($feedback);
        if ($feedback === '' || mb_strlen($feedback) > 1500) {
            throw new DomainError('feedback', 'Write the feedback (up to 1500 characters).');
        }
        Db::exec('UPDATE lms_capstones SET reviewed_by = ?, feedback = ? WHERE enrollment_id = ?', [$reviewerId, $feedback, $enrolmentId]);
        $u = Db::val('SELECT user_id FROM lms_enrollments WHERE id = ?', [$enrolmentId]);
        if ($u !== null) {
            Notify::user((int) $u, 'capstone_feedback', 'Feedback on your capstone', 'Your Program Lead left feedback on your capstone.', '/capstone', 'capstone-fb-' . $enrolmentId . '-' . substr(sha1($feedback), 0, 8));
        }
        Audit::log($reviewerId, 'capstone.review', 'enrollment', $enrolmentId);
    }

    /**
     * Graduation attendance for a cohort: [enrolment id => attended]. Only seats of this cohort are touched.
     * @param array<int,bool> $attended
     */
    public static function markAttendance(int $cohortId, array $attended, int $userId): int
    {
        $n = 0;
        foreach ($attended as $eid => $yes) {
            $n += Db::exec('UPDATE lms_enrollments SET graduation_attended = ? WHERE id = ? AND cohort_id = ?', [$yes ? 1 : 0, (int) $eid, $cohortId]);
        }
        Audit::log($userId, 'graduation.attendance', 'cohort', $cohortId, ['rows' => $n]);
        return $n;
    }

    /**
     * Roster for the graduation page: capstone and attendance per active seat, in alphabetical order.
     * @return array<int,array<string,mixed>>
     */
    public static function roster(int $cohortId): array
    {
        return Db::all(
            "SELECT e.id, e.invite_email, e.graduation_attended, e.certificate_name, e.certificate_name_confirmed_at, t.title AS track_title, t.slug AS track_slug, u.full_name,
                    k.title AS capstone_title, k.submitted_at, k.slides_url, k.feedback
             FROM lms_enrollments e JOIN lms_tracks t ON t.id = e.track_id LEFT JOIN lms_users u ON u.id = e.user_id LEFT JOIN lms_capstones k ON k.enrollment_id = e.id
             WHERE e.cohort_id = ? AND e.status IN ('active','completed') ORDER BY t.sort_order, COALESCE(NULLIF(u.full_name, ''), e.invite_email)",
            [$cohortId]
        );
    }
}
