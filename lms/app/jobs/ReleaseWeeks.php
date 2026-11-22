<?php
declare(strict_types=1);

namespace Lms;

use DateTimeImmutable;

/**
 * Plan §6.3. For each running cohort, weeks whose opens_at has passed and that are not yet released get released:
 * progress rows for every active learner, a notification + queued email, then released_at is stamped.
 * Safe to re-run: rows are insert-ignored, emails and notifications are keyed, and a released week is skipped.
 */
final class ReleaseWeeks
{
    /** @return array{released:int,rows:int} */
    public static function run(?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', Calendar::utc());
        $nowDb = Calendar::toDb($now);
        $due = Db::all(
            "SELECT w.cohort_id, w.week_no, c.name FROM lms_cohort_weeks w JOIN lms_cohorts c ON c.id = w.cohort_id
             WHERE c.status IN ('running','graduation') AND w.released_at IS NULL AND w.opens_at <= ?
             ORDER BY w.cohort_id, w.week_no",
            [$nowDb]
        );
        $weeks = 0;
        $rows = 0;
        foreach ($due as $w) {
            $rows += Db::tx(static function () use ($w, $nowDb): int {
                $claimed = Db::exec('UPDATE lms_cohort_weeks SET released_at = ? WHERE cohort_id = ? AND week_no = ? AND released_at IS NULL', [$nowDb, $w['cohort_id'], $w['week_no']]);
                if ($claimed === 0) {
                    return 0; // another run got there first
                }
                $n = 0;
                $learners = Db::all("SELECT e.id, e.user_id, e.track_id FROM lms_enrollments e WHERE e.cohort_id = ? AND e.status = 'active'", [$w['cohort_id']]);
                foreach ($learners as $l) {
                    $n += Progress::ensureRows((int) $l['id']);
                    if ($l['user_id'] !== null) {
                        $theme = (string) Db::val(
                            'SELECT t.theme FROM lms_week_themes t JOIN lms_cohorts c ON c.version_id = t.version_id WHERE c.id = ? AND t.track_id = ? AND t.week_no = ?',
                            [$w['cohort_id'], $l['track_id'], $w['week_no']]
                        );
                        $due = Db::val('SELECT due_at FROM lms_cohort_weeks WHERE cohort_id = ? AND week_no = ?', [$w['cohort_id'], $w['week_no']]);
                        // The Monday email carries the week as a PDF, so a learner can read it offline.
                        $extra = [];
                        $pdf = WeekSheet::pdf((int) $l['id'], (int) $w['week_no']);
                        if ($pdf !== null) {
                            $file = 'week-' . (int) $l['id'] . '-' . (int) $w['week_no'] . '.pdf';
                            Storage::put('weeksheets', $file, $pdf);
                            $extra = ['attachments' => [['sub' => 'weeksheets', 'name' => $file, 'as' => 'week-' . (int) $w['week_no'] . '.pdf', 'type' => 'application/pdf']]];
                        }
                        Notify::user(
                            (int) $l['user_id'], 'week_released', 'Week ' . $w['week_no'] . ' is open',
                            ($theme !== '' ? $theme . '. ' : '') . 'Everything in this week is due ' . Time::due((string) $due) . ' (Addis Ababa time).',
                            '/week/' . $w['week_no'], 'week-' . $w['cohort_id'] . '-' . $w['week_no'] . '-' . $l['id'], true, $extra
                        );
                    }
                }
                return $n;
            });
            $weeks++;
        }
        return ['released' => $weeks, 'rows' => $rows];
    }
}
