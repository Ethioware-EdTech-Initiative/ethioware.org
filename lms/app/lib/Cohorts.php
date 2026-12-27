<?php
declare(strict_types=1);

namespace Lms;

/** Cohorts, calendar, payments and enrolment. */
final class Cohorts
{
    /**
     * @param string[] $trackSlugs tracks running in this cohort
     * @return int cohort id
     */
    public static function create(string $name, int $versionId, string $startsOn, array $trackSlugs, ?int $createdBy = null): int
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 40) {
            throw new DomainError('bad_name', 'Give the cohort a name of up to 40 characters, e.g. "Feb 2027 Cohort".');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startsOn) || !Calendar::isMonday($startsOn)) {
            throw new DomainError('not_monday', 'A cohort starts on a Monday.');
        }
        if (Db::one('SELECT id FROM lms_curriculum_versions WHERE id = ?', [$versionId]) === null) {
            throw new DomainError('no_version', 'Unknown curriculum version.');
        }
        if (Db::one('SELECT id FROM lms_cohorts WHERE name = ?', [$name]) !== null) {
            throw new DomainError('duplicate_name', 'A cohort with that name already exists.');
        }
        $trackIds = [];
        foreach ($trackSlugs as $slug) {
            $id = Db::val('SELECT id FROM lms_tracks WHERE slug = ?', [$slug]);
            if ($id === null) {
                throw new DomainError('no_track', "Unknown track: $slug");
            }
            $trackIds[] = (int) $id;
        }
        if (!$trackIds) {
            throw new DomainError('no_track', 'Pick at least one track.');
        }

        return Db::tx(static function () use ($name, $versionId, $startsOn, $trackIds, $createdBy): int {
            $cohortId = Db::insert('lms_cohorts', [
                'name' => $name, 'version_id' => $versionId, 'starts_on' => $startsOn, 'status' => 'draft',
                'created_by' => $createdBy, 'created_at' => Db::now(),
            ]);
            foreach ($trackIds as $trackId) {
                Db::insert('lms_cohort_tracks', ['cohort_id' => $cohortId, 'track_id' => $trackId]);
            }
            foreach (Calendar::cohortWeeks($startsOn) as $w) {
                Db::insert('lms_cohort_weeks', [
                    'cohort_id' => $cohortId, 'week_no' => $w['week'], 'opens_at' => $w['opens_at'], 'due_at' => $w['due_at'],
                ]);
            }
            self::planCatchups($cohortId);
            Chat::ensureChannels($cohortId);
            Audit::log($createdBy, 'cohort.create', 'cohort', $cohortId, ['name' => $name, 'starts_on' => $startsOn]);
            return $cohortId;
        });
    }

    /** (Re)plans fortnightly catch-ups that are not yet scheduled, from the cohort's interval settings. */
    public static function planCatchups(int $cohortId): int
    {
        $c = Db::one('SELECT starts_on, catchup_first_week, catchup_last_week, catchup_interval_days FROM lms_cohorts WHERE id = ?', [$cohortId]);
        if ($c === null) {
            throw new DomainError('no_cohort', 'Unknown cohort.');
        }
        Db::exec("DELETE FROM lms_catchups WHERE cohort_id = ? AND status = 'planned'", [$cohortId]);
        $kept = (int) Db::val('SELECT COUNT(*) FROM lms_catchups WHERE cohort_id = ?', [$cohortId]);
        $plan = Calendar::catchupPlan((string) $c['starts_on'], (int) $c['catchup_first_week'], (int) $c['catchup_last_week'], (int) $c['catchup_interval_days']);
        foreach ($plan as $p) {
            Db::insert('lms_catchups', [
                'cohort_id' => $cohortId, 'title' => 'Catch-up session ' . ($kept + $p['n']),
                'target_week' => $p['target_week'], 'status' => 'planned', 'created_at' => Db::now(),
            ]);
        }
        return count($plan);
    }

    /** draft -> enrolling -> running -> graduation -> closed. A cohort cannot start on an unapproved curriculum. */
    public static function setStatus(int $cohortId, string $status, ?int $actorId = null): void
    {
        $order = ['draft', 'enrolling', 'running', 'graduation', 'closed'];
        $c = Db::one('SELECT c.status, v.approved_at FROM lms_cohorts c JOIN lms_curriculum_versions v ON v.id = c.version_id WHERE c.id = ?', [$cohortId]);
        if ($c === null || !in_array($status, $order, true)) {
            throw new DomainError('bad_status', 'Unknown cohort or status.');
        }
        if (in_array($status, ['enrolling', 'running'], true) && $c['approved_at'] === null) {
            throw new DomainError('curriculum_not_approved', 'The Education Lead must approve the curriculum version before this cohort can open.');
        }
        if (array_search($status, $order, true) < array_search($c['status'], $order, true)) {
            throw new DomainError('backwards', 'A cohort cannot go back to an earlier status.');
        }
        Db::exec('UPDATE lms_cohorts SET status = ? WHERE id = ?', [$status, $cohortId]);
        if ($status === 'closed') {
            Db::exec('UPDATE lms_cohorts SET closed_at = ? WHERE id = ? AND closed_at IS NULL', [Db::now(), $cohortId]);
        }
        Audit::log($actorId, 'cohort.status', 'cohort', $cohortId, ['from' => $c['status'], 'to' => $status]);
    }

    /**
     * Record a payment row (mirrors the payment form). Verification is a separate, audited step.
     * @param string[] $trackSlugs
     */
    public static function recordPayment(string $name, string $email, array $trackSlugs, string $source = 'manual', ?string $transactionRef = null, ?float $amount = null): int
    {
        return Db::insert('lms_payments', [
            'source' => $source, 'learner_name' => $name, 'learner_email' => strtolower(trim($email)),
            'track_slugs' => implode(',', $trackSlugs), 'transaction_ref' => (string) $transactionRef, 'amount' => $amount,
            'status' => 'submitted', 'created_at' => Db::now(),
        ]);
    }

    public static function verifyPayment(int $paymentId, int $verifiedBy): void
    {
        if (Db::val("SELECT 1 FROM lms_payments WHERE id = ? AND (learner_email = '' OR track_slugs = '')", [$paymentId]) !== null) {
            throw new DomainError('incomplete', 'Add the learner\'s email and course first (use Correct), then verify.');
        }
        $n = Db::exec("UPDATE lms_payments SET status = 'verified', verified_by = ?, verified_at = ? WHERE id = ? AND status IN ('submitted','unmatched')", [$verifiedBy, Db::now(), $paymentId]);
        if ($n === 0) {
            throw new DomainError('cannot_verify', 'That payment is not waiting for verification.');
        }
        Audit::log($verifiedBy, 'payment.verify', 'payment', $paymentId);
    }

    /**
     * HARD RULE (SOP): no enrolment before a verified payment.
     * @return int enrolment id
     */
    public static function enrol(int $cohortId, string $trackSlug, int $paymentId, ?int $actorId = null): int
    {
        $pay = Db::one('SELECT * FROM lms_payments WHERE id = ?', [$paymentId]);
        if ($pay === null || $pay['status'] !== 'verified') {
            throw new DomainError('payment_not_verified', 'Cannot enrol: the payment has not been verified.');
        }
        if (!in_array($trackSlug, explode(',', (string) $pay['track_slugs']), true)) {
            throw new DomainError('track_not_paid', 'The verified payment does not cover this track.');
        }
        $track = Db::one('SELECT t.id FROM lms_tracks t JOIN lms_cohort_tracks ct ON ct.track_id = t.id WHERE t.slug = ? AND ct.cohort_id = ?', [$trackSlug, $cohortId]);
        if ($track === null) {
            throw new DomainError('track_not_in_cohort', 'That track does not run in this cohort.');
        }
        $email = strtolower((string) $pay['learner_email']);
        try {
            $id = Db::insert('lms_enrollments', [
                'cohort_id' => $cohortId, 'track_id' => (int) $track['id'], 'invite_email' => $email,
                'invite_token_hash' => hash('sha256', bin2hex(random_bytes(16))), 'payment_id' => $paymentId,
                'status' => 'invited', 'certificate_name' => (string) $pay['learner_name'], 'created_at' => Db::now(),
            ]);
        } catch (\PDOException $e) {
            if (Db::isUniqueViolation($e)) {
                throw new DomainError('already_enrolled', 'This email already has a seat on this track in this cohort.');
            }
            throw $e;
        }
        Audit::log($actorId, 'enrol', 'enrollment', $id, ['cohort' => $cohortId, 'track' => $trackSlug, 'payment' => $paymentId]);
        self::invite($id, "invite-$id");
        return $id;
    }

    /** Emails (or re-emails) the invitation for a seat, naming the cohort and track. */
    public static function invite(int $enrolmentId, string $dedupeKey): void
    {
        $e = Db::one('SELECT e.invite_email, c.name, c.starts_on, t.title FROM lms_enrollments e JOIN lms_cohorts c ON c.id = e.cohort_id JOIN lms_tracks t ON t.id = e.track_id WHERE e.id = ?', [$enrolmentId]);
        if ($e === null) {
            throw new DomainError('no_seat', 'Unknown seat.');
        }
        $start = Time::day($e['starts_on'] . ' 00:00:00');
        Notify::email(
            (string) $e['invite_email'],
            "Your place in the {$e['name']}, {$e['title']}",
            "Welcome! Your seat in {$e['title']} ({$e['name']}) is confirmed. Week 1 opens on $start.\n\n"
            . "Sign in with THIS email address and complete the short welcome checklist before Week 1:\n" . Config::baseUrl() . "/signin\n\n"
            . "How the programme works, and answers to common questions:\n" . Config::baseUrl() . '/help',
            '/signin', $dedupeKey
        );
    }

    /** The Khan class code of a cohort's track, falling back to the track's standing code. */
    public static function kaClassCode(int $cohortId, int $trackId): string
    {
        $code = (string) Db::val('SELECT ka_class_code FROM lms_cohort_tracks WHERE cohort_id = ? AND track_id = ?', [$cohortId, $trackId]);
        return $code !== '' ? $code : (string) Db::val('SELECT ka_class_code FROM lms_tracks WHERE id = ?', [$trackId]);
    }

    /** Links a signed-in learner to invitations sent to their verified email; activates invited seats. @return int seats linked */
    public static function claimInvitations(int $userId, string $verifiedEmail): int
    {
        $email = strtolower(trim($verifiedEmail));
        if ($email === '') {
            return 0;
        }
        $n = Db::exec("UPDATE lms_enrollments SET user_id = ?, status = CASE WHEN status = 'invited' THEN 'active' ELSE status END WHERE user_id IS NULL AND invite_email = ?", [$userId, $email]);
        if ($n > 0) {
            // Clerk gives us no name: take the one on the payment form so staff screens do not show bare email addresses.
            $name = Db::val('SELECT p.learner_name FROM lms_enrollments e JOIN lms_payments p ON p.id = e.payment_id WHERE e.user_id = ? ORDER BY e.id DESC LIMIT 1', [$userId]);
            if ($name !== null && trim((string) $name) !== '') {
                Db::exec("UPDATE lms_users SET full_name = ? WHERE id = ? AND full_name = ''", [mb_substr(trim((string) $name), 0, 150), $userId]);
            }
            foreach (Db::all('SELECT id FROM lms_enrollments WHERE user_id = ?', [$userId]) as $row) {
                Progress::ensureRows((int) $row['id']);
            }
        }
        return $n;
    }
}
