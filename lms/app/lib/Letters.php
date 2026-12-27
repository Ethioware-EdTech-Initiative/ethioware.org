<?php
declare(strict_types=1);

namespace Lms;

/**
 * Recommendation letters are requested whenever a learner needs one (decided 5 Dec 2026). Nothing is issued
 * automatically. Requests become drafts (Education Lead, or the Program Lead drafting for her); only the Education Lead
 * approves, which renders the PDF. Ranks and scores in a letter come from the approved final run only.
 */
final class Letters
{
    /** @return int request id */
    public static function request(int $enrolmentId, int $userId, string $purpose, string $addressee, ?string $neededBy, string $notes): int
    {
        $purpose = trim($purpose);
        if ($purpose === '') {
            throw new DomainError('purpose_required', 'Tell us what the letter is for (for example the course and university).');
        }
        if ($neededBy !== null && $neededBy !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $neededBy)) {
            throw new DomainError('bad_date', 'Enter the date you need it by as YYYY-MM-DD, or leave it empty.');
        }
        $e = Db::one('SELECT user_id FROM lms_enrollments WHERE id = ?', [$enrolmentId]);
        if ($e === null || (int) $e['user_id'] !== $userId) {
            throw new DomainError('not_yours', 'That seat is not yours.');
        }
        $open = (int) Db::val("SELECT COUNT(*) FROM lms_recommendation_requests WHERE enrollment_id = ? AND status IN ('requested','drafting')", [$enrolmentId]);
        if ($open >= 3) {
            throw new DomainError('too_many', 'You already have three open requests. We will finish those first.');
        }
        $id = Db::insert('lms_recommendation_requests', [
            'enrollment_id' => $enrolmentId, 'requested_by' => $userId, 'purpose' => mb_substr($purpose, 0, 200),
            'addressee' => mb_substr(trim($addressee), 0, 200), 'needed_by' => $neededBy !== '' ? $neededBy : null,
            'notes' => mb_substr(trim($notes), 0, 600), 'status' => 'requested', 'created_at' => Db::now(),
        ]);
        Db::insertIgnore('lms_staff_tasks', [
            'cohort_id' => (int) Db::val('SELECT cohort_id FROM lms_enrollments WHERE id = ?', [$enrolmentId]), 'role' => 'education_lead', 'kind' => 'rec_letter',
            'title' => 'Recommendation letter requested: ' . mb_substr($purpose, 0, 120), 'url' => '/lead/letters',
            'due_at' => $neededBy ? $neededBy . ' 12:00:00' : null, 'dedupe_key' => "rec-letter-$id", 'created_at' => Db::now(),
        ]);
        return $id;
    }

    /** @return array<int,array<string,mixed>> */
    public static function forEnrolment(int $enrolmentId): array
    {
        return Db::all('SELECT id, purpose, addressee, needed_by, status, declined_reason, created_at FROM lms_recommendation_requests WHERE enrollment_id = ? ORDER BY id DESC', [$enrolmentId]);
    }

    // ------------------------------------------------------------------ drafting and approval

    /** @return ?array<string,mixed> */
    public static function get(int $id): ?array
    {
        return Db::one(
            "SELECT q.*, e.cohort_id, e.track_id, e.user_id AS learner_user_id, e.invite_email, e.certificate_name, e.graduation_attended, t.title AS track_title,
                    COALESCE(NULLIF(u.full_name, ''), e.invite_email) AS full_name, c.name AS cohort_name, c.starts_on
             FROM lms_recommendation_requests q JOIN lms_enrollments e ON e.id = q.enrollment_id JOIN lms_tracks t ON t.id = e.track_id
             JOIN lms_cohorts c ON c.id = e.cohort_id LEFT JOIN lms_users u ON u.id = e.user_id WHERE q.id = ?",
            [$id]
        );
    }

    /** The facts a letter may use. Rank and score appear only when the final run was approved. @return array<string,mixed> */
    public static function facts(int $id): array
    {
        $q = self::get($id);
        if ($q === null) {
            throw new DomainError('no_request', 'That request does not exist.');
        }
        $dates = Certificates::trainingDates((string) $q['starts_on']);
        $facts = [
            'name' => trim((string) $q['certificate_name']) !== '' ? trim((string) $q['certificate_name']) : (string) $q['full_name'],
            'track' => (string) $q['track_title'], 'cohort' => (string) $q['cohort_name'], 'start' => $dates['start'], 'end' => $dates['end'],
            'rank' => null, 'ranked' => null, 'average' => null, 'capstone' => null, 'attended' => (int) ($q['graduation_attended'] ?? 0) === 1,
        ];
        $run = Scores::approvedFinal((int) $q['cohort_id']);
        if ($run !== null) {
            $row = Db::one('SELECT rank_no, final_avg FROM lms_score_rows WHERE run_id = ? AND enrollment_id = ?', [$run['id'], $q['enrollment_id']]);
            if ($row !== null && $row['rank_no'] !== null) {
                $facts['rank'] = (int) $row['rank_no'];
                $facts['average'] = (float) $row['final_avg'];
                $facts['ranked'] = (int) Db::val('SELECT COUNT(*) FROM lms_score_rows r JOIN lms_enrollments e ON e.id = r.enrollment_id WHERE r.run_id = ? AND e.track_id = ? AND r.rank_no IS NOT NULL', [$run['id'], $q['track_id']]);
            }
        }
        $facts['capstone'] = Db::val('SELECT title FROM lms_capstones WHERE enrollment_id = ? AND submitted_at IS NOT NULL', [$q['enrollment_id']]);
        return $facts;
    }

    /**
     * A first draft the Education Lead edits. Plain paragraphs separated by blank lines.
     * @param array<string,mixed> $q a request row from get() @param array<string,mixed> $f facts()
     */
    public static function template(array $q, array $f, string $signer): string
    {
        $fmt = static fn(string $d): string => (new \DateTimeImmutable($d))->format('j F Y');
        $to = trim((string) $q['addressee']) !== '' ? 'Dear ' . trim((string) $q['addressee']) . ',' : 'To whom it may concern,';
        $p = [
            $to,
            "I am pleased to recommend {$f['name']}, who completed the {$f['track']} pre-training programme of Ethioware EdTech Initiative (" . $q['cohort_name'] . ') from ' . $fmt($f['start']) . ' to ' . $fmt($f['end']) . '. The programme combines weekly sessions with professionals, expert-session quizzes and self-paced Khan Academy coursework.',
        ];
        if ($f['rank'] !== null && $f['ranked'] !== null) {
            $p[] = "On the programme's final assessment, {$f['name']} ranked {$f['rank']} of {$f['ranked']} learners in the {$f['track']} track, with an average of " . rtrim(rtrim(number_format((float) $f['average'], 1), '0'), '.') . '%.';
        }
        if ($f['capstone'] !== null) {
            $p[] = $f['name'] . ' completed a capstone project titled "' . $f['capstone'] . '"' . ($f['attended'] ? ' and presented it at our graduation session' : '') . '.';
        }
        $p[] = '[Add a short, personal paragraph here: what you observed about this learner\'s effort, curiosity and reliability.]';
        $p[] = 'This letter supports ' . $q['purpose'] . '. The Department of Education can confirm it at doe@ethioware.org.';
        $p[] = "Sincerely,\n$signer\nEducation Lead, Department of Education\nEthioware EdTech Initiative";
        return implode("\n\n", $p);
    }

    /** Open a request for drafting; the first call fills in the template. */
    public static function startDraft(int $id, int $userId): void
    {
        $q = self::get($id);
        if ($q === null) {
            throw new DomainError('no_request', 'That request does not exist.');
        }
        if (!in_array($q['status'], ['requested', 'drafting'], true)) {
            throw new DomainError('closed', 'That request has already been ' . $q['status'] . '.');
        }
        if ($q['draft_md'] === null || trim((string) $q['draft_md']) === '') {
            $signer = (string) (Db::val("SELECT u.full_name FROM lms_users u JOIN lms_staff_roles r ON r.user_id = u.id WHERE r.role = 'education_lead' AND u.full_name <> '' ORDER BY u.id LIMIT 1") ?: 'The Education Lead');
            Db::exec("UPDATE lms_recommendation_requests SET draft_md = ?, drafted_by = ?, status = 'drafting' WHERE id = ?", [self::template($q, self::facts($id), $signer), $userId, $id]);
        } else {
            Db::exec("UPDATE lms_recommendation_requests SET status = 'drafting' WHERE id = ?", [$id]);
        }
    }

    public static function saveDraft(int $id, string $text, int $userId): void
    {
        $q = self::get($id);
        if ($q === null || !in_array($q['status'], ['requested', 'drafting'], true)) {
            throw new DomainError('closed', 'That request is no longer open for editing.');
        }
        $text = str_replace("\r\n", "\n", trim($text));
        if ($text === '' || mb_strlen($text) > 6000) {
            throw new DomainError('draft', 'The letter must have text (up to 6000 characters).');
        }
        Db::exec("UPDATE lms_recommendation_requests SET draft_md = ?, drafted_by = ?, status = 'drafting' WHERE id = ?", [$text, $userId, $id]);
    }

    /** Education Lead only: renders the PDF and tells the learner. */
    public static function approve(int $id, int $userId, ?\DateTimeImmutable $now = null): void
    {
        if (!Scores::isApprover($userId)) {
            throw new DomainError('approver_only', 'Only the Education Lead approves recommendation letters.');
        }
        $q = self::get($id);
        if ($q === null || !in_array($q['status'], ['requested', 'drafting'], true) || trim((string) $q['draft_md']) === '') {
            throw new DomainError('not_ready', 'Write the letter first, then approve it.');
        }
        if (str_contains((string) $q['draft_md'], '[Add a short')) {
            throw new DomainError('placeholder', 'The letter still has the "[Add a short, personal paragraph]" prompt. Replace it with your own words.');
        }
        $now ??= new \DateTimeImmutable('now', Calendar::utc());
        $pdf = self::render($q, (string) $q['draft_md'], $now);
        Storage::put('letters', $id . '.pdf', $pdf);
        Db::exec("UPDATE lms_recommendation_requests SET status = 'approved', approved_by = ?, approved_at = ? WHERE id = ?", [$userId, Calendar::toDb($now), $id]);
        if ($q['learner_user_id'] !== null) {
            Notify::user((int) $q['learner_user_id'], 'letter', 'Your recommendation letter is ready', 'Your letter for ' . mb_substr((string) $q['purpose'], 0, 100) . ' is ready to download.', '/letters', 'letter-' . $id);
        }
        Audit::log($userId, 'letter.approve', 'recommendation_request', $id);
    }

    public static function decline(int $id, string $reason, int $userId): void
    {
        if (!Scores::isApprover($userId)) {
            throw new DomainError('approver_only', 'Only the Education Lead can decline a request.');
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 300) {
            throw new DomainError('reason', 'Explain why, in plain words the learner will read (up to 300 characters).');
        }
        $q = self::get($id);
        if ($q === null || !in_array($q['status'], ['requested', 'drafting'], true)) {
            throw new DomainError('closed', 'That request is already closed.');
        }
        Db::exec("UPDATE lms_recommendation_requests SET status = 'declined', declined_reason = ? WHERE id = ?", [$reason, $id]);
        if ($q['learner_user_id'] !== null) {
            Notify::user((int) $q['learner_user_id'], 'letter', 'About your recommendation request', $reason, '/letters', 'letter-declined-' . $id);
        }
        Audit::log($userId, 'letter.decline', 'recommendation_request', $id);
    }

    /** @param array<string,mixed> $q */
    public static function render(array $q, string $text, \DateTimeImmutable $now): string
    {
        // the signature block keeps its line breaks: split it back into lines
        $out = [];
        foreach (preg_split('/\n{2,}/', $text) ?: [] as $p) {
            if (str_starts_with(trim($p), 'Sincerely')) {
                foreach (explode("\n", trim($p)) as $l) {
                    $out[] = $l;
                }
                continue;
            }
            $out[] = str_replace("\n", ' ', trim($p));
            $out[] = '';
        }
        return Pdf::letter(
            ['Ethioware EdTech Initiative', 'Department of Education · doe@ethioware.org · ethioware.org', $now->setTimezone(Calendar::eat())->format('j F Y')],
            $out,
            ['Reference: LTR-' . (int) $q['id'] . ' · Please contact doe@ethioware.org to confirm this letter.'],
            'Recommendation letter for ' . ($q['certificate_name'] ?: $q['full_name'])
        );
    }

    /** The approved PDF of one of the learner's own requests. */
    public static function pdfFor(int $id, int $enrolmentId): ?string
    {
        $q = self::get($id);
        if ($q === null || (int) $q['enrollment_id'] !== $enrolmentId || $q['status'] !== 'approved') {
            return null;
        }
        return Storage::get('letters', $id . '.pdf');
    }
}
