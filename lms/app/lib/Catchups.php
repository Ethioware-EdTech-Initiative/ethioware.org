<?php
declare(strict_types=1);

namespace Lms;

use DateTimeImmutable;

/**
 * Fortnightly catch-up sessions (plan §10): the Education Lead's availability, planning, optional time poll, scheduling,
 * calendar file, reminders, questions in advance, attendance and recording.
 *
 * States: planned -> (polling) -> scheduled -> held, or cancelled. All times are UTC in the database; people enter and see EAT.
 */
final class Catchups
{
    public const MAX_QUESTION = 600;
    public const POLL_HOURS = 48;
    public const TEAM_ROLES = ['program_lead', 'education_lead', 'admin'];

    // ------------------------------------------------------------------ time helpers

    /** "2027-02-20T15:00" or "2027-02-20 15:00" typed in Addis Ababa time. */
    public static function parseEat(string $local): DateTimeImmutable
    {
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}):(\d{2})$/', trim($local), $m) || !checkdate((int) substr($m[1], 5, 2), (int) substr($m[1], 8, 2), (int) substr($m[1], 0, 4))) {
            throw new DomainError('bad_time', 'Enter a date and time such as 2027-02-20 15:00.');
        }
        if ((int) $m[2] > 23 || (int) $m[3] > 59) {
            throw new DomainError('bad_time', 'Enter a date and time such as 2027-02-20 15:00.');
        }
        return new DateTimeImmutable("$m[1] $m[2]:$m[3]:00", Calendar::eat());
    }

    private static function now(?DateTimeImmutable $now): DateTimeImmutable
    {
        return $now ?? new DateTimeImmutable('now', Calendar::utc());
    }

    // ------------------------------------------------------------------ availability (Education Lead)

    private static function hhmm(string $t): string
    {
        if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::\d{2})?$/', trim($t), $m)) {
            throw new DomainError('bad_time', 'Times look like 14:00.');
        }
        return sprintf('%02d:%s:00', (int) $m[1], $m[2]);
    }

    /** A weekly window (weekday 1=Mon..7=Sun), or a one-off window on a date, or (blocked) a time to avoid. */
    public static function addWindow(int $hostId, ?int $weekday, ?string $onDate, string $start, string $end, bool $blocked = false): int
    {
        if (!Db::val("SELECT 1 FROM lms_staff_roles WHERE user_id = ? AND role IN ('education_lead','admin')", [$hostId])) {
            throw new DomainError('not_host', 'Only the Education Lead sets availability.');
        }
        if (($weekday === null) === ($onDate === null)) {
            throw new DomainError('bad_window', 'Choose either a weekday or a date.');
        }
        if ($weekday !== null && ($weekday < 1 || $weekday > 7)) {
            throw new DomainError('bad_window', 'Choose a weekday.');
        }
        if ($onDate !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $onDate)) {
            throw new DomainError('bad_window', 'Choose a date.');
        }
        [$s, $e] = [self::hhmm($start), self::hhmm($end)];
        if ($e <= $s) {
            throw new DomainError('bad_window', 'The end time must be after the start time.');
        }
        return Db::insert('lms_host_availability', ['user_id' => $hostId, 'weekday' => $weekday, 'on_date' => $onDate, 'start_time' => $s, 'end_time' => $e, 'is_blocked' => $blocked ? 1 : 0]);
    }

    public static function removeWindow(int $actorId, int $windowId): void
    {
        $w = Db::one('SELECT user_id FROM lms_host_availability WHERE id = ?', [$windowId]);
        if ($w === null) {
            return;
        }
        if ((int) $w['user_id'] !== $actorId && !Db::val("SELECT 1 FROM lms_staff_roles WHERE user_id = ? AND role = 'admin'", [$actorId])) {
            throw new DomainError('not_yours', 'You can only change your own availability.');
        }
        Db::exec('DELETE FROM lms_host_availability WHERE id = ?', [$windowId]);
    }

    /** @return array<int,array<string,mixed>> */
    public static function windows(int $hostId): array
    {
        return Db::all('SELECT * FROM lms_host_availability WHERE user_id = ? ORDER BY is_blocked, COALESCE(weekday, 8), on_date, start_time', [$hostId]);
    }

    /** Is the host free for the whole session? Inside a window, and not touching a block. */
    public static function isAvailable(int $hostId, DateTimeImmutable $startUtc, int $durationMin): bool
    {
        $start = $startUtc->setTimezone(Calendar::eat());
        $end = $start->modify("+$durationMin minutes");
        if ($end->format('Y-m-d') !== $start->format('Y-m-d')) {
            return false;
        }
        [$s, $e] = [$start->format('H:i:s'), $end->format('H:i:s')];
        $rows = Db::all(
            'SELECT start_time, end_time, is_blocked FROM lms_host_availability WHERE user_id = ? AND ((weekday = ? AND on_date IS NULL) OR on_date = ?)',
            [$hostId, (int) $start->format('N'), $start->format('Y-m-d')]
        );
        $inside = false;
        foreach ($rows as $r) {
            $rs = substr((string) $r['start_time'], 0, 8);
            $re = substr((string) $r['end_time'], 0, 8);
            if ((int) $r['is_blocked'] === 1) {
                if ($s < $re && $e > $rs) {
                    return false;
                }
            } elseif ($s >= $rs && $e <= $re) {
                $inside = true;
            }
        }
        return $inside;
    }

    /**
     * Start times the host can do in the days around the planned Saturday (Thursday to Sunday of the target week),
     * the Saturday first.
     * @return DateTimeImmutable[] UTC
     */
    public static function suggest(int $hostId, int $catchupId, ?DateTimeImmutable $now = null, int $limit = 5): array
    {
        $now = self::now($now);
        $c = self::get($catchupId);
        $cohort = Db::one('SELECT starts_on FROM lms_cohorts WHERE id = ?', [$c['cohort_id']]);
        $monday = Calendar::weekOpens((string) $cohort['starts_on'], (int) $c['target_week']);
        $dur = (int) $c['duration_min'];
        $out = [];
        foreach ([5, 4, 6, 3] as $offset) { // Saturday, Friday, Sunday, Thursday
            $day = $monday->modify("+$offset days");
            foreach (Db::all(
                'SELECT start_time, end_time FROM lms_host_availability WHERE user_id = ? AND is_blocked = 0 AND ((weekday = ? AND on_date IS NULL) OR on_date = ?) ORDER BY start_time',
                [$hostId, (int) $day->format('N'), $day->format('Y-m-d')]
            ) as $w) {
                [$h, $m] = array_map('intval', explode(':', (string) $w['start_time']));
                $t = $day->setTime($h, $m);
                $endLimit = $day->setTime(...array_map('intval', array_slice(explode(':', (string) $w['end_time']), 0, 2)));
                while ($t->modify("+$dur minutes") <= $endLimit) {
                    $utc = $t->setTimezone(Calendar::utc());
                    if ($utc > $now && self::isAvailable($hostId, $utc, $dur)) {
                        $out[Calendar::toDb($utc)] = $utc;
                    }
                    $t = $t->modify("+$dur minutes");
                }
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return array_slice(array_values($out), 0, $limit);
    }

    // ------------------------------------------------------------------ reading

    public static function get(int $id): array
    {
        return Db::one(
            'SELECT k.*, c.name AS cohort_name, c.starts_on, c.status AS cohort_status, t.title AS track_title FROM lms_catchups k
             JOIN lms_cohorts c ON c.id = k.cohort_id LEFT JOIN lms_tracks t ON t.id = k.track_id WHERE k.id = ?',
            [$id]
        ) ?? throw new DomainError('no_catchup', 'That catch-up session does not exist.');
    }

    /** Who is invited: active learners of the cohort (of the track, for a track-only session). @return array<int,array<string,mixed>> */
    public static function learners(array $catchup): array
    {
        return Db::all(
            "SELECT e.id AS enrolment_id, e.user_id, e.track_id, u.full_name, e.invite_email FROM lms_enrollments e LEFT JOIN lms_users u ON u.id = e.user_id
             WHERE e.cohort_id = ? AND e.status IN ('invited','active','completed','not_completed')" . ($catchup['track_id'] !== null ? ' AND e.track_id = ' . (int) $catchup['track_id'] : '') . ' ORDER BY e.id',
            [$catchup['cohort_id']]
        );
    }

    public static function isInvited(int $userId, array $catchup): bool
    {
        foreach (self::learners($catchup) as $l) {
            if ((int) $l['user_id'] === $userId) {
                return true;
            }
        }
        return false;
    }

    private static function assertOpen(array $c): void
    {
        if (in_array($c['cohort_status'], ['draft', 'closed'], true)) {
            throw new DomainError('cohort_not_running', 'This cohort is not running, so sessions cannot be changed.');
        }
        if (in_array($c['status'], ['held', 'cancelled'], true)) {
            throw new DomainError('catchup_closed', 'This session is already ' . $c['status'] . '.');
        }
    }

    // ------------------------------------------------------------------ creating, polling, scheduling

    /** An extra session on top of the plan (for example Week 8, or one for a single track). */
    public static function create(int $cohortId, string $title, int $targetWeek, ?int $trackId, int $actorId): int
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 160) {
            throw new DomainError('bad_title', 'Give the session a short title.');
        }
        if ($targetWeek < 1 || $targetWeek > Calendar::COHORT_WEEKS) {
            throw new DomainError('bad_week', 'Pick a week from 1 to 8.');
        }
        if (Db::one('SELECT id FROM lms_cohorts WHERE id = ?', [$cohortId]) === null) {
            throw new DomainError('no_cohort', 'Unknown cohort.');
        }
        if ($trackId !== null && Db::val('SELECT 1 FROM lms_cohort_tracks WHERE cohort_id = ? AND track_id = ?', [$cohortId, $trackId]) === null) {
            throw new DomainError('wrong_track', 'That track does not run in this cohort.');
        }
        $id = Db::insert('lms_catchups', ['cohort_id' => $cohortId, 'track_id' => $trackId, 'title' => $title, 'target_week' => $targetWeek, 'status' => 'planned', 'created_at' => Db::now()]);
        Audit::log($actorId, 'catchup.create', 'catchup', $id, ['title' => $title]);
        return $id;
    }

    /** Offers 3 to 5 times; learners vote yes/maybe/no for 48 hours. @param DateTimeImmutable[] $slots */
    public static function openPoll(int $catchupId, array $slots, int $hostId, int $actorId, ?DateTimeImmutable $now = null): void
    {
        $now = self::now($now);
        $c = self::get($catchupId);
        self::assertOpen($c);
        if ($c['status'] === 'scheduled') {
            throw new DomainError('already_scheduled', 'This session already has a time. Reschedule it instead.');
        }
        if (count($slots) < 3 || count($slots) > 5) {
            throw new DomainError('slot_count', 'Offer between 3 and 5 times.');
        }
        self::assertHost($hostId);
        $keys = [];
        foreach ($slots as $s) {
            $utc = $s->setTimezone(Calendar::utc());
            if ($utc <= $now->modify('+2 hours')) {
                throw new DomainError('slot_past', 'Every offered time must be at least two hours from now.');
            }
            if (!self::isAvailable($hostId, $utc, (int) $c['duration_min'])) {
                throw new DomainError('host_busy', 'One of those times is outside the Education Lead\'s availability: ' . Time::dateTime(Calendar::toDb($utc)) . '.');
            }
            $keys[Calendar::toDb($utc)] = true;
        }
        if (count($keys) !== count($slots)) {
            throw new DomainError('slot_duplicate', 'The same time was offered twice.');
        }
        Db::tx(static function () use ($catchupId, $keys, $hostId, $actorId, $now): void {
            Db::exec('DELETE FROM lms_catchup_votes WHERE slot_id IN (SELECT id FROM lms_catchup_slots WHERE catchup_id = ?)', [$catchupId]);
            Db::exec('DELETE FROM lms_catchup_slots WHERE catchup_id = ?', [$catchupId]);
            foreach (array_keys($keys) as $k) {
                Db::insert('lms_catchup_slots', ['catchup_id' => $catchupId, 'starts_at' => $k]);
            }
            Db::exec("UPDATE lms_catchups SET status = 'polling', host_user_id = ?, poll_closes_at = ?, scheduled_by = ? WHERE id = ?",
                [$hostId, Calendar::toDb($now->modify('+' . self::POLL_HOURS . ' hours')), $actorId, $catchupId]);
        });
        Audit::log($actorId, 'catchup.poll_open', 'catchup', $catchupId, ['slots' => count($keys)]);
        self::announce($catchupId, $actorId, "Vote for a time for {$c['title']}: tick the times that work for you. Voting closes in " . self::POLL_HOURS . ' hours.', 'poll');
    }

    private static function assertHost(int $hostId): void
    {
        if (!Db::val("SELECT 1 FROM lms_staff_roles WHERE user_id = ? AND role = 'education_lead'", [$hostId])) {
            throw new DomainError('not_host', 'The host must be the Education Lead.');
        }
    }

    public static function pollIsOpen(array $c, ?DateTimeImmutable $now = null): bool
    {
        return $c['status'] === 'polling' && $c['poll_closes_at'] !== null && (string) $c['poll_closes_at'] > Calendar::toDb(self::now($now));
    }

    public static function vote(int $userId, int $slotId, string $answer, ?DateTimeImmutable $now = null): void
    {
        if (!in_array($answer, ['yes', 'maybe', 'no'], true)) {
            throw new DomainError('bad_answer', 'Choose yes, maybe or no.');
        }
        $slot = Db::one('SELECT id, catchup_id FROM lms_catchup_slots WHERE id = ?', [$slotId]) ?? throw new DomainError('no_slot', 'That time does not exist.');
        $c = self::get((int) $slot['catchup_id']);
        if (!self::isInvited($userId, $c)) {
            throw new DomainError('not_invited', 'This session is not for your seat.');
        }
        if (!self::pollIsOpen($c, $now)) {
            throw new DomainError('poll_closed', 'Voting has closed for this session.');
        }
        Db::upsert('lms_catchup_votes', ['slot_id' => $slotId, 'user_id' => $userId, 'answer' => $answer], ['slot_id', 'user_id']);
    }

    /** @param array<int|string,string> $answers slot id => yes|maybe|no. Slots left out count as no response. */
    public static function voteAll(int $userId, int $catchupId, array $answers, ?DateTimeImmutable $now = null): int
    {
        $n = 0;
        $slotIds = array_map('intval', array_column(Db::all('SELECT id FROM lms_catchup_slots WHERE catchup_id = ?', [$catchupId]), 'id'));
        foreach ($answers as $slot => $ans) {
            if ($ans === '' || !in_array((int) $slot, $slotIds, true)) {
                continue;
            }
            self::vote($userId, (int) $slot, (string) $ans, $now);
            $n++;
        }
        return $n;
    }

    public static function myVotes(int $userId, int $catchupId): array
    {
        $out = [];
        foreach (Db::all('SELECT v.slot_id, v.answer FROM lms_catchup_votes v JOIN lms_catchup_slots s ON s.id = v.slot_id WHERE s.catchup_id = ? AND v.user_id = ?', [$catchupId, $userId]) as $r) {
            $out[(int) $r['slot_id']] = (string) $r['answer'];
        }
        return $out;
    }

    /**
     * Votes per time with coverage by track ("Medicine 4 of 6 can come"). Best first: most "yes", then "maybe", then earliest.
     * @return array<int,array<string,mixed>>
     */
    public static function tally(int $catchupId): array
    {
        $c = self::get($catchupId);
        $learners = self::learners($c);
        $byTrack = [];
        foreach ($learners as $l) {
            $byTrack[(int) $l['track_id']] = ($byTrack[(int) $l['track_id']] ?? 0) + 1;
        }
        $titles = array_column(Db::all('SELECT id, title FROM lms_tracks'), 'title', 'id');
        $trackOf = [];
        foreach ($learners as $l) {
            $trackOf[(int) $l['user_id']] = (int) $l['track_id'];
        }
        $out = [];
        foreach (Db::all('SELECT id, starts_at FROM lms_catchup_slots WHERE catchup_id = ? ORDER BY starts_at', [$catchupId]) as $s) {
            $row = ['id' => (int) $s['id'], 'starts_at' => (string) $s['starts_at'], 'yes' => 0, 'maybe' => 0, 'no' => 0, 'tracks' => []];
            foreach ($byTrack as $tid => $total) {
                $row['tracks'][$tid] = ['title' => $titles[$tid] ?? '?', 'yes' => 0, 'maybe' => 0, 'total' => $total];
            }
            foreach (Db::all('SELECT user_id, answer FROM lms_catchup_votes WHERE slot_id = ?', [$s['id']]) as $v) {
                if (!isset($trackOf[(int) $v['user_id']])) {
                    continue; // a vote from someone who has since left the cohort
                }
                $row[$v['answer']]++;
                if ($v['answer'] !== 'no') {
                    $row['tracks'][$trackOf[(int) $v['user_id']]][$v['answer']]++;
                }
            }
            $row['no_reply'] = max(0, count($learners) - $row['yes'] - $row['maybe'] - $row['no']);
            $out[] = $row;
        }
        usort($out, static fn($a, $b) => [$b['yes'], $b['maybe'], $a['starts_at']] <=> [$a['yes'], $a['maybe'], $b['starts_at']]);
        return $out;
    }

    /**
     * Fixes the time. Cancels any poll, tells the learners and the host, and bumps the calendar SEQUENCE when it was already scheduled.
     * @param bool $outsideAvailability set only when the Program Lead has agreed this with the Education Lead
     */
    public static function schedule(int $catchupId, DateTimeImmutable $startsAt, int $hostId, string $meetingUrl, int $durationMin, int $actorId, string $agenda = '', bool $outsideAvailability = false, ?DateTimeImmutable $now = null): void
    {
        $now = self::now($now);
        $c = self::get($catchupId);
        self::assertOpen($c);
        self::assertHost($hostId);
        $utc = $startsAt->setTimezone(Calendar::utc());
        if ($utc <= $now) {
            throw new DomainError('in_past', 'Pick a time in the future.');
        }
        if ($durationMin < 15 || $durationMin > 240) {
            throw new DomainError('bad_duration', 'Sessions last between 15 minutes and 4 hours.');
        }
        $url = trim($meetingUrl);
        if (!preg_match('#^https://[^\s]+$#', $url) || mb_strlen($url) > 500) {
            throw new DomainError('bad_url', 'Paste the full meeting link, starting with https://');
        }
        if (!$outsideAvailability && !self::isAvailable($hostId, $utc, $durationMin)) {
            throw new DomainError('host_busy', 'That time is outside the Education Lead\'s availability. Choose another time, or confirm with them and tick the box to schedule anyway.');
        }
        $changed = $c['status'] === 'scheduled';
        $uid = $c['ics_uid'] !== '' ? $c['ics_uid'] : 'catchup-' . $catchupId . '-' . bin2hex(random_bytes(4)) . '@' . (parse_url(Config::baseUrl(), PHP_URL_HOST) ?: 'lms.ethioware.org');
        Db::exec(
            "UPDATE lms_catchups SET status = 'scheduled', starts_at = ?, duration_min = ?, host_user_id = ?, meeting_url = ?, agenda_md = ?, scheduled_by = ?, ics_uid = ?, ics_sequence = ics_sequence + ?, poll_closes_at = NULL WHERE id = ?",
            [Calendar::toDb($utc), $durationMin, $hostId, $url, $agenda !== '' ? mb_substr($agenda, 0, 2000) : null, $actorId, $uid, $changed ? 1 : 0, $catchupId]
        );
        Db::exec('UPDATE lms_staff_tasks SET done_at = ?, done_by = ? WHERE dedupe_key = ? AND done_at IS NULL', [Db::now(), $actorId, "catchup-sched-$catchupId"]);
        Audit::log($actorId, $changed ? 'catchup.reschedule' : 'catchup.schedule', 'catchup', $catchupId, ['starts_at' => Calendar::toDb($utc)]);
        $when = Time::eat(Calendar::toDb($utc))->format('D j M, H:i') . ' to ' . Time::eat(Calendar::toDb($utc->modify("+$durationMin minutes")))->format('H:i') . ' Addis Ababa time';
        self::announce($catchupId, $actorId, ($changed ? 'The time of ' : '') . "{$c['title']} " . ($changed ? 'has changed. It is now ' : 'is on ') . "$when. Join: $url", $changed ? 'change' : 'scheduled');
        // Each learner and the host get an email carrying the calendar invite (the announcement above is in-app only).
        $seq = $changed ? (int) $c['ics_sequence'] + 1 : 0;
        $ics = self::ics($catchupId);
        foreach (self::learners(self::get($catchupId)) as $l) {
            if ($l['user_id'] !== null) {
                Notify::user((int) $l['user_id'], 'catchup_scheduled', ($changed ? 'New time: ' : 'Scheduled: ') . $c['title'], "$when\nJoin: $url", "/catchups/$catchupId", "catchup-inv-$catchupId-$seq-" . $l['user_id'], true, ['ics' => $ics]);
            }
        }
        Notify::user($hostId, 'catchup_host', ($changed ? 'Catch-up moved: ' : 'You are hosting: ') . $c['title'], "$when\n$url", "/lead/catchups/$catchupId", "catchup-host-$catchupId-$seq", true, ['ics' => $ics]);
    }

    public static function cancel(int $catchupId, int $actorId, string $reason = ''): void
    {
        $c = self::get($catchupId);
        self::assertOpen($c);
        $wasScheduled = $c['status'] === 'scheduled';
        Db::exec("UPDATE lms_catchups SET status = 'cancelled', ics_sequence = ics_sequence + ? WHERE id = ?", [$wasScheduled ? 1 : 0, $catchupId]);
        Db::exec('UPDATE lms_staff_tasks SET done_at = ?, done_by = ? WHERE dedupe_key = ? AND done_at IS NULL', [Db::now(), $actorId, "catchup-sched-$catchupId"]);
        Audit::log($actorId, 'catchup.cancel', 'catchup', $catchupId, ['reason' => mb_substr($reason, 0, 200)]);
        if ($wasScheduled || $c['status'] === 'polling') {
            self::announce($catchupId, $actorId, "{$c['title']} has been cancelled." . ($reason !== '' ? ' ' . mb_substr($reason, 0, 200) : '') . ' We will share a new time soon.', 'cancel');
        }
    }

    /** Posts to #announcements (which emails every learner of the cohort). Never blocks the scheduling step. */
    private static function announce(int $catchupId, int $actorId, string $text, string $kind): void
    {
        $c = self::get($catchupId);
        $ch = Db::val("SELECT id FROM lms_channels WHERE cohort_id = ? AND kind = 'announcements'", [$c['cohort_id']]);
        if ($ch === null) {
            return;
        }
        try {
            Chat::post($actorId, (int) $ch, $text . "\n" . Config::baseUrl() . "/catchups/$catchupId", null, !in_array($kind, ['scheduled', 'change'], true));
        } catch (DomainError) {
            // The notice is a courtesy; the session state is already saved.
        }
    }

    // ------------------------------------------------------------------ questions, RSVP

    public static function ask(int $userId, int $catchupId, string $body): int
    {
        $c = self::get($catchupId);
        if (!self::isInvited($userId, $c)) {
            throw new DomainError('not_invited', 'This session is not for your seat.');
        }
        if (in_array($c['status'], ['held', 'cancelled'], true)) {
            throw new DomainError('catchup_closed', 'This session is already ' . $c['status'] . '.');
        }
        $body = trim(preg_replace('/\s+/u', ' ', $body) ?? '');
        if ($body === '') {
            throw new DomainError('empty', 'Write your question first.');
        }
        if (mb_strlen($body) > self::MAX_QUESTION) {
            throw new DomainError('too_long', 'Keep the question under ' . self::MAX_QUESTION . ' characters.');
        }
        if (!RateLimit::hit('catchup_q', (string) $userId, 5, 600)) {
            throw new DomainError('slow_down', 'You have asked several questions already. Wait a few minutes.');
        }
        return Db::insert('lms_catchup_questions', ['catchup_id' => $catchupId, 'user_id' => $userId, 'body' => $body, 'created_at' => Db::now()]);
    }

    /** One upvote per person per question; your own question does not count. */
    public static function upvote(int $userId, int $questionId): void
    {
        $q = Db::one('SELECT id, catchup_id, user_id FROM lms_catchup_questions WHERE id = ?', [$questionId]) ?? throw new DomainError('no_question', 'That question does not exist.');
        $c = self::get((int) $q['catchup_id']);
        if (!self::isInvited($userId, $c)) {
            throw new DomainError('not_invited', 'This session is not for your seat.');
        }
        if ((int) $q['user_id'] === $userId) {
            throw new DomainError('own_question', 'You cannot upvote your own question.');
        }
        if (Db::insertIgnore('lms_catchup_question_votes', ['question_id' => $questionId, 'user_id' => $userId])) {
            Db::exec('UPDATE lms_catchup_questions SET upvotes = upvotes + 1 WHERE id = ?', [$questionId]);
        }
    }

    /** The agenda: most upvoted first. @return array<int,array<string,mixed>> */
    public static function questions(int $catchupId, ?int $viewerId = null): array
    {
        $rows = Db::all('SELECT id, user_id, body, upvotes, answered, created_at FROM lms_catchup_questions WHERE catchup_id = ? ORDER BY answered, upvotes DESC, id', [$catchupId]);
        foreach ($rows as &$r) {
            $r['author'] = Chat::displayName((int) $r['user_id']);
            $r['mine'] = $viewerId !== null && (int) $r['user_id'] === $viewerId;
            $r['voted'] = $viewerId !== null && Db::val('SELECT 1 FROM lms_catchup_question_votes WHERE question_id = ? AND user_id = ?', [$r['id'], $viewerId]) !== null;
        }
        return $rows;
    }

    public static function markQuestion(int $staffId, int $questionId, bool $answered): void
    {
        if (!Db::val("SELECT 1 FROM lms_staff_roles WHERE user_id = ? AND role IN ('program_lead','education_lead','admin')", [$staffId])) {
            throw new DomainError('staff_only', 'Only the team can do that.');
        }
        Db::exec('UPDATE lms_catchup_questions SET answered = ? WHERE id = ?', [$answered ? 1 : 0, $questionId]);
    }

    public static function rsvp(int $userId, int $catchupId, string $answer): void
    {
        if (!in_array($answer, ['going', 'not_going'], true)) {
            throw new DomainError('bad_answer', 'Choose going or not going.');
        }
        $c = self::get($catchupId);
        if ($c['status'] !== 'scheduled') {
            throw new DomainError('not_scheduled', 'You can say whether you are coming once the time is fixed.');
        }
        foreach (self::learners($c) as $l) {
            if ((int) $l['user_id'] === $userId) {
                Db::insertIgnore('lms_catchup_attendance', ['catchup_id' => $catchupId, 'enrollment_id' => (int) $l['enrolment_id']]);
                Db::exec('UPDATE lms_catchup_attendance SET rsvp = ? WHERE catchup_id = ? AND enrollment_id = ?', [$answer, $catchupId, (int) $l['enrolment_id']]);
                return;
            }
        }
        throw new DomainError('not_invited', 'This session is not for your seat.');
    }

    /** @return array<int,string> enrolment id => going|not_going */
    public static function rsvps(int $catchupId): array
    {
        $out = [];
        foreach (Db::all('SELECT enrollment_id, rsvp FROM lms_catchup_attendance WHERE catchup_id = ? AND rsvp IS NOT NULL', [$catchupId]) as $r) {
            $out[(int) $r['enrollment_id']] = (string) $r['rsvp'];
        }
        return $out;
    }

    // ------------------------------------------------------------------ after the session

    /**
     * Marks the session held, records who came and posts the recording and notes.
     * @param int[] $attendedEnrolmentIds
     */
    public static function finish(int $catchupId, int $actorId, array $attendedEnrolmentIds, string $recordingUrl = '', string $notes = '', ?DateTimeImmutable $now = null): void
    {
        $now = self::now($now);
        $c = self::get($catchupId);
        if (!in_array($c['status'], ['scheduled', 'held'], true)) {
            throw new DomainError('not_scheduled', 'Only a scheduled session can be marked as held.');
        }
        if ($c['status'] === 'scheduled' && (string) $c['starts_at'] > Calendar::toDb($now)) {
            throw new DomainError('not_started', 'The session has not started yet.');
        }
        $rec = trim($recordingUrl);
        if ($rec !== '' && (!preg_match('#^https://[^\s]+$#', $rec) || mb_strlen($rec) > 500)) {
            throw new DomainError('bad_url', 'The recording link must start with https://');
        }
        $valid = array_map(static fn($l) => (int) $l['enrolment_id'], self::learners($c));
        Db::tx(static function () use ($catchupId, $valid, $attendedEnrolmentIds, $rec, $notes, $c): void {
            foreach ($valid as $eid) {
                Db::insertIgnore('lms_catchup_attendance', ['catchup_id' => $catchupId, 'enrollment_id' => $eid]);
                Db::exec('UPDATE lms_catchup_attendance SET attended = ? WHERE catchup_id = ? AND enrollment_id = ?', [in_array($eid, $attendedEnrolmentIds, true) ? 1 : 0, $catchupId, $eid]);
            }
            Db::exec("UPDATE lms_catchups SET status = 'held', recording_url = ?, notes_md = ? WHERE id = ?", [$rec !== '' ? $rec : (string) $c['recording_url'], $notes !== '' ? mb_substr($notes, 0, 4000) : $c['notes_md'], $catchupId]);
        });
        Db::exec('UPDATE lms_staff_tasks SET done_at = ?, done_by = ? WHERE dedupe_key = ? AND done_at IS NULL', [Db::now(), $actorId, "catchup-after-$catchupId"]);
        Audit::log($actorId, 'catchup.held', 'catchup', $catchupId, ['attended' => count(array_intersect($valid, $attendedEnrolmentIds))]);
    }

    // ------------------------------------------------------------------ calendar file

    /** RFC 5545 calendar file for one session. */
    public static function ics(int $catchupId): string
    {
        $c = self::get($catchupId);
        if ($c['starts_at'] === null || $c['ics_uid'] === '') {
            throw new DomainError('not_scheduled', 'This session does not have a time yet.');
        }
        $start = Calendar::fromDb((string) $c['starts_at']);
        $end = $start->modify('+' . (int) $c['duration_min'] . ' minutes');
        $esc = static fn(string $s): string => str_replace(["\\", ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\;', '\,', '\n', '\n', '\n'], $s);
        $desc = trim("Ethioware pre-training: {$c['cohort_name']}\n" . ($c['agenda_md'] ?? '') . "\nQuestions and details: " . Config::baseUrl() . '/catchups/' . $catchupId);
        $lines = [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Ethioware//Learning//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:' . $c['ics_uid'],
            'SEQUENCE:' . (int) $c['ics_sequence'],
            'DTSTAMP:' . gmdate('Ymd\THis\Z'),
            'DTSTART:' . $start->format('Ymd\THis\Z'),
            'DTEND:' . $end->format('Ymd\THis\Z'),
            'SUMMARY:' . $esc((string) $c['title']),
            'DESCRIPTION:' . $esc($desc),
            'LOCATION:' . $esc((string) $c['meeting_url']),
            'URL:' . Config::baseUrl() . '/catchups/' . $catchupId,
            'STATUS:' . ($c['status'] === 'cancelled' ? 'CANCELLED' : 'CONFIRMED'),
            'BEGIN:VALARM', 'ACTION:DISPLAY', 'DESCRIPTION:Catch-up session in 1 hour', 'TRIGGER:-PT1H', 'END:VALARM',
            'END:VEVENT', 'END:VCALENDAR',
        ];
        $out = '';
        foreach ($lines as $line) {
            while (strlen($line) > 74) { // fold at 75 octets without splitting a UTF-8 character
                $cut = 74;
                while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
                    $cut--;
                }
                $out .= substr($line, 0, $cut) . "\r\n ";
                $line = substr($line, $cut);
            }
            $out .= $line . "\r\n";
        }
        return $out;
    }

    // ------------------------------------------------------------------ cron: poll closing, reminders, follow-up tasks

    /** @return array{polls_closed:int,reminders:int,tasks:int} */
    public static function cronTick(?DateTimeImmutable $now = null): array
    {
        $now = self::now($now);
        $nowDb = Calendar::toDb($now);
        $res = ['polls_closed' => 0, 'reminders' => 0, 'tasks' => 0];

        // Polls past their closing time: tell the Program Lead to pick the winner.
        foreach (Db::all("SELECT id, title, cohort_id FROM lms_catchups WHERE status = 'polling' AND poll_closes_at <= ?", [$nowDb]) as $k) {
            $res['tasks'] += StaffTasks::task((int) $k['cohort_id'], 'program_lead', 'catchup_poll_closed', "Poll closed for {$k['title']}: choose the time and add the meeting link", '/lead/catchups/' . (int) $k['id'], $nowDb, 'catchup-poll-closed-' . $k['id']);
            $res['polls_closed']++;
        }

        // Plan ahead: a session needs a time when its Saturday is within two weeks.
        foreach (Db::all("SELECT k.id, k.title, k.cohort_id, k.target_week, c.starts_on FROM lms_catchups k JOIN lms_cohorts c ON c.id = k.cohort_id WHERE k.status IN ('planned','polling') AND c.status IN ('running','graduation','enrolling')") as $k) {
            $sat = Calendar::weekSaturday((string) $k['starts_on'], (int) $k['target_week']);
            if ($sat->modify('-14 days') <= $now && $sat > $now) {
                $res['tasks'] += StaffTasks::task((int) $k['cohort_id'], 'program_lead', 'catchup_schedule', "Schedule {$k['title']} (end of Week {$k['target_week']}, Saturday " . $sat->format('j M') . ')', '/lead/catchups/' . (int) $k['id'], Calendar::toDb($sat->modify('-10 days')), 'catchup-sched-' . $k['id']);
            }
        }

        // After the session: attendance and recording.
        foreach (Db::all("SELECT id, title, cohort_id, starts_at, duration_min FROM lms_catchups WHERE status = 'scheduled'") as $k) {
            $endsAt = Calendar::fromDb((string) $k['starts_at'])->modify('+' . (int) $k['duration_min'] . ' minutes');
            if ($endsAt <= $now) {
                $res['tasks'] += StaffTasks::task((int) $k['cohort_id'], 'program_lead', 'catchup_after', "{$k['title']} is over: mark attendance and post the recording", '/lead/catchups/' . (int) $k['id'], $nowDb, 'catchup-after-' . $k['id']);
            }
        }

        // Reminders: once at 24 h and once at 1 h before, per version of the time.
        foreach (Db::all("SELECT * FROM lms_catchups WHERE status = 'scheduled' AND starts_at > ?", [$nowDb]) as $k) {
            $secs = Calendar::fromDb((string) $k['starts_at'])->getTimestamp() - $now->getTimestamp();
            $kind = $secs <= 3600 ? 'catchup_rem1' : ($secs <= 86400 ? 'catchup_rem24' : null);
            if ($kind === null) {
                continue;
            }
            $url = '/catchups/' . (int) $k['id'] . '?v=' . (int) $k['ics_sequence'];
            $when = Time::eat((string) $k['starts_at'])->format('D j M, H:i');
            $people = array_map(static fn($l) => (int) $l['user_id'], array_filter(self::learners($k), static fn($l) => $l['user_id'] !== null));
            if ($k['host_user_id'] !== null) {
                $people[] = (int) $k['host_user_id'];
            }
            foreach (array_unique($people) as $uid) {
                if (Db::val('SELECT 1 FROM lms_notifications WHERE user_id = ? AND kind = ? AND url = ?', [$uid, $kind, $url]) !== null) {
                    continue;
                }
                Notify::user($uid, $kind, ($kind === 'catchup_rem1' ? 'Starting within the hour: ' : 'Tomorrow: ') . $k['title'], "$when (Addis Ababa time)\nJoin: {$k['meeting_url']}", $url, "$kind-{$k['id']}-{$k['ics_sequence']}-$uid");
                $res['reminders']++;
            }
        }
        return $res;
    }
}
