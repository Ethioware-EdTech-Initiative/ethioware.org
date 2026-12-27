<?php
declare(strict_types=1);

namespace Lms;

use DateTimeImmutable;

/**
 * Deadline extensions (SOP §12.2 + the 5 Dec 2026 decision).
 *  1. Every learner has ONE self-service extension: automatic, no staff contact. "One" is enforced by a unique key.
 *  2. Further requests go to the Program Lead, who approves or declines.
 *  3. Three or more learners needing the same week suggests a cohort-wide extension.
 */
final class Extensions
{
    /**
     * The one-time "Give me more time" button.
     * @return array{new_due_at:string,days:int,items:int,request_id:int}
     * @throws DomainError with a stable reason when the rules say no
     */
    public static function selfService(int $enrolmentId, int $weekNo, ?DateTimeImmutable $now = null, ?int $actorUserId = null): array
    {
        $now ??= new DateTimeImmutable('now', Calendar::utc());
        $e = Db::one(
            "SELECT e.id, e.cohort_id, e.track_id, e.status, e.user_id, e.self_extension_used_at,
                    c.status AS cohort_status, c.self_extension_enabled, c.self_extension_days, c.self_extension_first_week, c.self_extension_last_week
             FROM lms_enrollments e JOIN lms_cohorts c ON c.id = e.cohort_id WHERE e.id = ?",
            [$enrolmentId]
        );
        if ($e === null || $e['status'] !== 'active' || !in_array($e['cohort_status'], ['running', 'graduation'], true)) {
            throw new DomainError('not_active', 'Extensions are only available while your cohort is running.');
        }
        if (!(int) $e['self_extension_enabled']) {
            throw new DomainError('disabled', 'Self-service extensions are not enabled for this cohort. Use "Need more time?" instead.');
        }
        if ($e['self_extension_used_at'] !== null) {
            throw new DomainError('already_used', 'You have already used your one self-service extension. Use "Need more time?" to ask for another.');
        }
        if ($weekNo < (int) $e['self_extension_first_week'] || $weekNo > (int) $e['self_extension_last_week']) {
            throw new DomainError('week_not_covered', 'The button covers Weeks ' . (int) $e['self_extension_first_week'] . ' to ' . (int) $e['self_extension_last_week'] . '. For other weeks, the capstone or graduation, use "Need more time?".');
        }
        $week = Db::one('SELECT opens_at, released_at FROM lms_cohort_weeks WHERE cohort_id = ? AND week_no = ?', [$e['cohort_id'], $weekNo]);
        if ($week === null || $week['released_at'] === null) {
            throw new DomainError('week_not_released', 'That week has not opened yet.');
        }
        $capRow = Db::one('SELECT due_at FROM lms_cohort_weeks WHERE cohort_id = ? AND week_no = ?', [$e['cohort_id'], Calendar::CURRICULUM_WEEKS]);
        $cap = Calendar::fromDb((string) $capRow['due_at']); // Sunday 23:59 EAT of Week 7: the capstone deadline
        $days = (int) $e['self_extension_days'];

        $rows = Db::all(
            "SELECT p.item_id, p.due_at FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id
             WHERE p.enrollment_id = ? AND i.week_no = ? AND p.status <> 'completed' AND i.kind <> 'capstone'",
            [$enrolmentId, $weekNo]
        );
        if (!$rows) {
            throw new DomainError('nothing_to_extend', 'Everything in that week is already finished.');
        }
        $moves = [];
        $latest = null;
        foreach ($rows as $r) {
            $new = Calendar::selfExtensionDue(Calendar::fromDb((string) $r['due_at']), $now, $days, $cap);
            if ($new !== null) {
                $moves[(int) $r['item_id']] = Calendar::toDb($new);
                $latest = ($latest === null || $new > $latest) ? $new : $latest;
            }
        }
        if (!$moves || $latest === null) {
            throw new DomainError('cap_reached', 'There is no room left before the capstone deadline. Use "Need more time?" and tell us what you need.');
        }

        return Db::tx(static function () use ($enrolmentId, $weekNo, $days, $moves, $latest, $now, $actorUserId, $e): array {
            try {
                $requestId = Db::insert('lms_extension_requests', [
                    'enrollment_id' => $enrolmentId, 'scope' => 'week', 'week_no' => $weekNo, 'days_requested' => $days,
                    'reason' => 'Self-service extension', 'status' => 'approved', 'source' => 'self_service', 'self_service_key' => 1,
                    'decided_at' => Calendar::toDb($now), 'new_due_at' => Calendar::toDb($latest), 'created_at' => Calendar::toDb($now),
                ]);
            } catch (\PDOException $ex) {
                if (Db::isUniqueViolation($ex)) { // two taps, two devices: the database says only one wins
                    throw new DomainError('already_used', 'You have already used your one self-service extension. Use "Need more time?" to ask for another.');
                }
                throw $ex;
            }
            foreach ($moves as $itemId => $newDue) {
                Db::exec('UPDATE lms_progress SET due_at = ? WHERE enrollment_id = ? AND item_id = ?', [$newDue, $enrolmentId, $itemId]);
            }
            Db::exec('UPDATE lms_enrollments SET self_extension_used_at = ? WHERE id = ?', [Calendar::toDb($now), $enrolmentId]);
            Audit::log($actorUserId, 'extension.self_service', 'enrollment', $enrolmentId, ['week' => $weekNo, 'days' => $days, 'new_due_at' => Calendar::toDb($latest), 'items' => count($moves)]);
            if ($e['user_id'] !== null) {
                Notify::user(
                    (int) $e['user_id'], 'extension_decided', 'Your extension is in',
                    'Week ' . $weekNo . ' is now due ' . Time::due(Calendar::toDb($latest)) . ' (Addis Ababa time). This was your one self-service extension; ask through "Need more time?" if you need more.',
                    '/week/' . $weekNo, "selfext-$enrolmentId"
                );
            }
            return ['new_due_at' => Calendar::toDb($latest), 'days' => $days, 'items' => count($moves), 'request_id' => $requestId];
        });
    }

    /** Staff can give a learner another self-service extension (the earlier one stays on record). */
    public static function grantAnother(int $enrolmentId, int $staffUserId): void
    {
        Db::tx(static function () use ($enrolmentId, $staffUserId): void {
            // free the unique slot by clearing the key on the old row (history is kept)
            Db::exec("UPDATE lms_extension_requests SET self_service_key = NULL WHERE enrollment_id = ? AND self_service_key = 1", [$enrolmentId]);
            Db::exec('UPDATE lms_enrollments SET self_extension_used_at = NULL WHERE id = ?', [$enrolmentId]);
            Audit::log($staffUserId, 'extension.grant_another', 'enrollment', $enrolmentId);
        });
    }

    /**
     * A learner asks for more time after using the button (or when it is disabled). Pending until staff decide.
     * @return int request id
     */
    public static function request(int $enrolmentId, int $weekNo, int $days, string $reason): int
    {
        $e = Db::one("SELECT e.status, e.self_extension_used_at, c.self_extension_enabled, c.status AS cohort_status FROM lms_enrollments e JOIN lms_cohorts c ON c.id = e.cohort_id WHERE e.id = ?", [$enrolmentId]);
        if ($e === null || $e['status'] !== 'active' || !in_array($e['cohort_status'], ['running', 'graduation'], true)) {
            throw new DomainError('not_active', 'Extensions are only available while your cohort is running.');
        }
        if ((int) $e['self_extension_enabled'] && $e['self_extension_used_at'] === null) {
            throw new DomainError('use_button_first', 'You still have your one-tap extension. Use "Give me more time" first.');
        }
        if ($days < 1 || $days > 14) {
            throw new DomainError('bad_days', 'Ask for between 1 and 14 days.');
        }
        if ($weekNo < 1 || $weekNo > Calendar::COHORT_WEEKS) {
            throw new DomainError('bad_week', 'Pick a week from 1 to 8.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainError('reason_required', 'Tell us briefly why you need more time.');
        }
        $id = Db::insert('lms_extension_requests', [
            'enrollment_id' => $enrolmentId, 'scope' => 'week', 'week_no' => $weekNo, 'days_requested' => $days,
            'reason' => mb_substr($reason, 0, 600), 'status' => 'pending', 'source' => 'learner_request', 'created_at' => Db::now(),
        ]);
        return $id;
    }

    /** Staff decision on a pending request. Approval moves the learner's due dates and queues the (optional) Khan task. */
    public static function decide(int $requestId, bool $approve, int $staffUserId, ?int $days = null, ?DateTimeImmutable $now = null): void
    {
        $now ??= new DateTimeImmutable('now', Calendar::utc());
        $r = Db::one("SELECT r.*, e.cohort_id, e.user_id FROM lms_extension_requests r JOIN lms_enrollments e ON e.id = r.enrollment_id WHERE r.id = ? AND r.status = 'pending'", [$requestId]);
        if ($r === null) {
            throw new DomainError('not_pending', 'That request has already been decided.');
        }
        Db::tx(static function () use ($r, $requestId, $approve, $staffUserId, $days, $now): void {
            if (!$approve) {
                Db::exec("UPDATE lms_extension_requests SET status = 'declined', decided_by = ?, decided_at = ? WHERE id = ?", [$staffUserId, Calendar::toDb($now), $requestId]);
                Audit::log($staffUserId, 'extension.decline', 'extension_request', $requestId);
                return;
            }
            $days = max(1, min(14, $days ?? (int) $r['days_requested']));
            $rows = Db::all(
                "SELECT p.item_id, p.due_at FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id
                 WHERE p.enrollment_id = ? AND i.week_no = ? AND p.status <> 'completed'",
                [$r['enrollment_id'], $r['week_no']]
            );
            $latest = null;
            foreach ($rows as $row) {
                $base = max(Calendar::fromDb((string) $row['due_at']), $now);
                $new = $base->modify("+$days days");
                Db::exec('UPDATE lms_progress SET due_at = ? WHERE enrollment_id = ? AND item_id = ?', [Calendar::toDb($new), $r['enrollment_id'], $row['item_id']]);
                $latest = ($latest === null || $new > $latest) ? $new : $latest;
            }
            Db::exec("UPDATE lms_extension_requests SET status = 'approved', days_requested = ?, decided_by = ?, decided_at = ?, new_due_at = ? WHERE id = ?",
                [$days, $staffUserId, Calendar::toDb($now), $latest ? Calendar::toDb($latest) : null, $requestId]);
            Audit::log($staffUserId, 'extension.approve', 'extension_request', $requestId, ['days' => $days]);
            Db::insertIgnore('lms_staff_tasks', [
                'cohort_id' => (int) $r['cohort_id'], 'role' => 'program_lead', 'kind' => 'ka_due_date',
                'title' => 'Update the due date in Khan (optional, cosmetic) for one approved extension',
                'url' => '/lead/extensions', 'dedupe_key' => 'ka-due-' . $requestId, 'created_at' => Calendar::toDb($now),
            ]);
            if ($r['user_id'] !== null && $latest !== null) {
                Notify::user((int) $r['user_id'], 'extension_decided', 'Your extension was approved',
                    'Week ' . $r['week_no'] . ' is now due ' . Time::due(Calendar::toDb($latest)) . ' (Addis Ababa time).', '/week/' . $r['week_no'], "extdecided-$requestId");
            }
        });
    }

    /**
     * Cohort-wide extension: moves the due date for every learner in the cohort (optionally one track) for a week.
     * @return int learners affected
     */
    public static function cohortWide(int $cohortId, ?int $trackId, int $weekNo, string $newDueUtc, int $staffUserId, string $reason = ''): int
    {
        return Db::tx(static function () use ($cohortId, $trackId, $weekNo, $newDueUtc, $staffUserId, $reason): int {
            Db::insert('lms_cohort_extensions', [
                'cohort_id' => $cohortId, 'track_id' => $trackId, 'week_no' => $weekNo, 'new_due_at' => $newDueUtc,
                'reason' => mb_substr($reason, 0, 300), 'decided_by' => $staffUserId, 'created_at' => Db::now(),
            ]);
            $learners = Db::all("SELECT e.id FROM lms_enrollments e WHERE e.cohort_id = ? AND e.status = 'active'" . ($trackId !== null ? ' AND e.track_id = ?' : ''), $trackId !== null ? [$cohortId, $trackId] : [$cohortId]);
            $n = 0;
            foreach ($learners as $l) {
                $n += Db::exec(
                    "UPDATE lms_progress SET due_at = ? WHERE enrollment_id = ? AND status <> 'completed' AND due_at < ?
                     AND item_id IN (SELECT id FROM lms_curriculum_items WHERE week_no = ?)",
                    [$newDueUtc, $l['id'], $newDueUtc, $weekNo]
                ) > 0 ? 1 : 0;
            }
            Audit::log($staffUserId, 'extension.cohort_wide', 'cohort', $cohortId, ['week' => $weekNo, 'track' => $trackId, 'new_due_at' => $newDueUtc, 'learners' => $n]);
            return $n;
        });
    }

    /**
     * Weeks where three or more learners used the button or asked for time: the Program Lead is nudged towards a
     * cohort-wide extension (SOP §12.2.4) and the week is flagged as probably over-loaded.
     * @return array<int,array{week_no:int,track_id:int,learners:int}>
     */
    public static function clusteredWeeks(int $cohortId, int $threshold = 3): array
    {
        return Db::all(
            "SELECT r.week_no, e.track_id, COUNT(DISTINCT r.enrollment_id) AS learners
             FROM lms_extension_requests r JOIN lms_enrollments e ON e.id = r.enrollment_id
             WHERE e.cohort_id = ? AND r.status IN ('pending','approved')
             GROUP BY r.week_no, e.track_id HAVING COUNT(DISTINCT r.enrollment_id) >= ?
             ORDER BY r.week_no",
            [$cohortId, $threshold]
        );
    }
}
