<?php
declare(strict_types=1);

namespace Lms;

/** Deferral, withdrawal and staff notes. Nothing here deletes a learner's records (SOP §12.1, §12.4). */
final class Seats
{
    /** @return array<string,mixed> */
    public static function get(int $enrolmentId): array
    {
        return Db::one(
            "SELECT e.*, c.name AS cohort_name, c.status AS cohort_status, c.starts_on, t.title AS track_title, t.slug AS track_slug,
                    u.full_name, u.email, u.phone, u.last_seen_at
             FROM lms_enrollments e JOIN lms_cohorts c ON c.id = e.cohort_id JOIN lms_tracks t ON t.id = e.track_id LEFT JOIN lms_users u ON u.id = e.user_id
             WHERE e.id = ?",
            [$enrolmentId]
        ) ?? throw new DomainError('no_seat', 'Unknown seat.');
    }

    /** Cohorts a seat may move to: later ones that have this track and have not started. @return array<int,array<string,mixed>> */
    public static function deferralTargets(int $enrolmentId): array
    {
        $s = self::get($enrolmentId);
        return Db::all(
            "SELECT c.id, c.name FROM lms_cohorts c JOIN lms_cohort_tracks ct ON ct.cohort_id = c.id AND ct.track_id = ?
             WHERE c.id <> ? AND c.starts_on > ? AND c.status IN ('draft','enrolling') ORDER BY c.starts_on",
            [$s['track_id'], $s['cohort_id'], $s['starts_on']]
        );
    }

    /** Moves a learner to a later cohort without a new payment. Allowed once. @return int new enrolment id */
    public static function defer(int $enrolmentId, int $toCohortId, int $actorId): int
    {
        $s = self::get($enrolmentId);
        if (!in_array($s['status'], ['invited', 'active', 'withdrawn'], true)) {
            throw new DomainError('cannot_defer', 'Only a current seat can be deferred.');
        }
        if (Db::val("SELECT 1 FROM lms_enrollments WHERE payment_id = ? AND track_id = ? AND status = 'deferred'", [$s['payment_id'], $s['track_id']]) !== null) {
            throw new DomainError('already_deferred', 'This learner has already used their one deferral.');
        }
        if (!in_array($toCohortId, array_map(static fn($c) => (int) $c['id'], self::deferralTargets($enrolmentId)), true)) {
            throw new DomainError('bad_cohort', 'Choose a later cohort that runs this track and has not started.');
        }
        return Db::tx(static function () use ($s, $enrolmentId, $toCohortId, $actorId): int {
            $new = Db::insert('lms_enrollments', [
                'cohort_id' => $toCohortId, 'track_id' => $s['track_id'], 'user_id' => $s['user_id'], 'invite_email' => $s['invite_email'],
                'invite_token_hash' => hash('sha256', bin2hex(random_bytes(16))), 'payment_id' => $s['payment_id'],
                'status' => $s['user_id'] !== null ? 'active' : 'invited', 'certificate_name' => $s['certificate_name'], 'created_at' => Db::now(),
            ]);
            Db::exec("UPDATE lms_enrollments SET status = 'deferred', deferred_to_cohort_id = ? WHERE id = ?", [$toCohortId, $enrolmentId]);
            Audit::log($actorId, 'enrol.defer', 'enrollment', $enrolmentId, ['to_cohort' => $toCohortId, 'new' => $new]);
            Cohorts::invite($new, "invite-$new");
            return $new;
        });
    }

    public static function withdraw(int $enrolmentId, string $reason, int $actorId): void
    {
        $s = self::get($enrolmentId);
        if (!in_array($s['status'], ['invited', 'active'], true)) {
            throw new DomainError('cannot_withdraw', 'Only a current seat can be withdrawn.');
        }
        if (trim($reason) === '') {
            throw new DomainError('reason_needed', 'Record why the learner is withdrawing.');
        }
        Db::exec("UPDATE lms_enrollments SET status = 'withdrawn' WHERE id = ?", [$enrolmentId]);
        self::note($enrolmentId, 'Withdrawn: ' . $reason, $actorId);
        Audit::log($actorId, 'enrol.withdraw', 'enrollment', $enrolmentId);
    }

    public static function reinstate(int $enrolmentId, int $actorId): void
    {
        $s = self::get($enrolmentId);
        if ($s['status'] !== 'withdrawn') {
            throw new DomainError('not_withdrawn', 'That seat is not withdrawn.');
        }
        Db::exec('UPDATE lms_enrollments SET status = ? WHERE id = ?', [$s['user_id'] !== null ? 'active' : 'invited', $enrolmentId]);
        Progress::ensureRows($enrolmentId);
        Audit::log($actorId, 'enrol.reinstate', 'enrollment', $enrolmentId);
    }

    public static function note(int $enrolmentId, string $body, int $actorId): void
    {
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 1000) {
            throw new DomainError('bad_note', 'A note has 1 to 1000 characters.');
        }
        Db::insert('lms_staff_notes', ['enrollment_id' => $enrolmentId, 'author_id' => $actorId, 'body' => $body, 'created_at' => Db::now()]);
    }
}
