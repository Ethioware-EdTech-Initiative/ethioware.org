<?php
declare(strict_types=1);

namespace Lms;

/** Per-learner progress rows: one per curriculum item of every released week. */
final class Progress
{
    /** The due date new rows get: the week's due date, or the latest cohort-wide extension that applies. */
    public static function effectiveDue(int $cohortId, int $trackId, int $weekNo): string
    {
        $week = Db::one('SELECT due_at FROM lms_cohort_weeks WHERE cohort_id = ? AND week_no = ?', [$cohortId, $weekNo]);
        if ($week === null) {
            throw new DomainError('no_week', 'Unknown cohort week.');
        }
        $ext = Db::val('SELECT MAX(new_due_at) FROM lms_cohort_extensions WHERE cohort_id = ? AND week_no = ? AND (track_id IS NULL OR track_id = ?)', [$cohortId, $weekNo, $trackId]);
        return ($ext !== null && (string) $ext > (string) $week['due_at']) ? (string) $ext : (string) $week['due_at'];
    }

    /**
     * Creates the missing progress rows for an enrolment across every week already released (so a learner who joins in
     * Week 3 gets Weeks 1-3 immediately). Only active seats get rows. Safe to run repeatedly.
     * @return int rows created
     */
    public static function ensureRows(int $enrolmentId): int
    {
        $e = Db::one("SELECT e.id, e.cohort_id, e.track_id, c.version_id FROM lms_enrollments e JOIN lms_cohorts c ON c.id = e.cohort_id WHERE e.id = ? AND e.status = 'active' AND c.status IN ('running','graduation')", [$enrolmentId]);
        if ($e === null) {
            return 0;
        }
        $created = 0;
        $released = Db::all('SELECT week_no FROM lms_cohort_weeks WHERE cohort_id = ? AND released_at IS NOT NULL ORDER BY week_no', [$e['cohort_id']]);
        foreach ($released as $w) {
            $due = self::effectiveDue((int) $e['cohort_id'], (int) $e['track_id'], (int) $w['week_no']);
            // Something added to a week the learner already extended gets the same, later deadline.
            $own = Db::val('SELECT MAX(p.due_at) FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id WHERE p.enrollment_id = ? AND i.week_no = ?', [$enrolmentId, $w['week_no']]);
            if ($own !== null && (string) $own > $due) {
                $due = (string) $own;
            }
            $items = Db::all('SELECT id FROM lms_curriculum_items WHERE version_id = ? AND track_id = ? AND week_no = ?', [$e['version_id'], $e['track_id'], $w['week_no']]);
            foreach ($items as $it) {
                if (Db::insertIgnore('lms_progress', ['enrollment_id' => $enrolmentId, 'item_id' => (int) $it['id'], 'due_at' => $due, 'status' => 'not_started'])) {
                    $created++;
                }
            }
        }
        return $created;
    }

    /** @return array<int,array<string,mixed>> the learner's items for one week, with their personal due dates */
    public static function weekItems(int $enrolmentId, int $weekNo): array
    {
        return Db::all(
            'SELECT i.*, p.due_at, p.status, p.score_pct
             FROM lms_enrollments e
             JOIN lms_cohorts c ON c.id = e.cohort_id
             JOIN lms_curriculum_items i ON i.version_id = c.version_id AND i.track_id = e.track_id AND i.week_no = ?
             LEFT JOIN lms_progress p ON p.enrollment_id = e.id AND p.item_id = i.id
             WHERE e.id = ?
             ORDER BY i.tier, i.sort_order, i.id',
            [$weekNo, $enrolmentId]
        );
    }

    /** @return array<int,array<string,mixed>> unfinished core items past their personal due date, oldest first */
    public static function overdue(int $enrolmentId, string $nowUtc): array
    {
        return Db::all(
            "SELECT i.title, i.week_no, i.subject, p.due_at
             FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id
             WHERE p.enrollment_id = ? AND p.status <> 'completed' AND p.due_at < ? AND i.tier = 'core' AND i.kind <> 'capstone'
             ORDER BY p.due_at, i.sort_order",
            [$enrolmentId, $nowUtc]
        );
    }
}
