<?php
declare(strict_types=1);

namespace Lms;

use DateTimeImmutable;

/**
 * Certificates of completion (plan §11.4). The pipeline is:
 *   prepare()      after the final score run is approved: a DRAFT per eligible learner (provisional code, nothing public)
 *   approveBatch() the Education Lead approves: final codes (issue date = the day of approval, never before the training end), render queued
 *   renderPending() draws the image and PDF; an approved certificate becomes ISSUED only once its final render exists
 * Drafts are invisible to /verify. An issued certificate can be revoked or have its name corrected, both audited.
 */
final class Certificates
{
    private const FR_MONTHS = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    private const EN_WEEKS = [1 => 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve'];
    private const FR_WEEKS = [1 => 'une', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf', 'dix', 'onze', 'douze'];

    // ------------------------------------------------------------------ dates and text

    /** Training end = Saturday of Week 7 (Jun 22 to Aug 08, 2026). @return array{start:string,end:string,weeks:int} */
    public static function trainingDates(string $startsOn): array
    {
        $end = Calendar::weekSaturday($startsOn, Calendar::CURRICULUM_WEEKS)->setTimezone(Calendar::eat())->format('Y-m-d');
        return ['start' => $startsOn, 'end' => $end, 'weeks' => Calendar::trainingWeeks($startsOn, $end)];
    }

    /** @return array<string,string> tokens for the two paragraphs */
    public static function tokens(string $start, string $end): array
    {
        $s = new DateTimeImmutable($start, Calendar::eat());
        $e = new DateTimeImmutable($end, Calendar::eat());
        $weeks = Calendar::trainingWeeks($start, $end);
        $sameYear = $s->format('Y') === $e->format('Y');
        return [
            '{{weeks_en}}' => self::EN_WEEKS[$weeks] ?? (string) $weeks,
            '{{weeks_fr}}' => self::FR_WEEKS[$weeks] ?? (string) $weeks,
            '{{start_en}}' => $s->format('M d') . ($sameYear ? '' : ', ' . $s->format('Y')),
            '{{end_en}}' => $e->format('M d, Y'),
            '{{start_fr}}' => (int) $s->format('j') . ' ' . self::FR_MONTHS[(int) $s->format('n')] . ($sameYear ? '' : ' ' . $s->format('Y')),
            '{{end_fr}}' => (int) $e->format('j') . ' ' . self::FR_MONTHS[(int) $e->format('n')] . ' ' . $e->format('Y'),
        ];
    }

    public static function code(string $prefix, string $issuedOn, int $seq): string
    {
        $d = new DateTimeImmutable($issuedOn);
        return $prefix . $d->format('dmy') . $seq;
    }

    /** The day the batch is approved in Addis Ababa, but never earlier than the printed training end. */
    public static function issueDate(string $trainingEnd, ?DateTimeImmutable $now = null): string
    {
        $now ??= new DateTimeImmutable('now', Calendar::utc());
        $today = $now->setTimezone(Calendar::eat())->format('Y-m-d');
        return max($today, $trainingEnd);
    }

    // ------------------------------------------------------------------ eligibility

    /**
     * @return array{eligible:array<int,array<string,mixed>>,blocked:array<int,array<string,mixed>>} each seat once; blocked rows carry "reasons"
     */
    public static function eligibility(int $cohortId): array
    {
        $run = Scores::approvedFinal($cohortId);
        $rank = [];
        if ($run !== null) {
            foreach (Db::all('SELECT enrollment_id, rank_no FROM lms_score_rows WHERE run_id = ?', [$run['id']]) as $r) {
                $rank[(int) $r['enrollment_id']] = $r['rank_no'] === null ? null : (int) $r['rank_no'];
            }
        }
        $seats = Db::all(
            "SELECT e.id, e.status, e.track_id, e.graduation_attended, e.certificate_name, e.certificate_name_confirmed_at, e.invite_email,
                    COALESCE(NULLIF(u.full_name, ''), e.invite_email) AS full_name, t.cert_prefix, t.title AS track_title, t.slug AS track_slug,
                    (SELECT COUNT(*) FROM lms_capstones k WHERE k.enrollment_id = e.id AND k.submitted_at IS NOT NULL) AS has_capstone,
                    (SELECT reason FROM lms_certificate_exceptions x WHERE x.enrollment_id = e.id) AS exception_reason
             FROM lms_enrollments e JOIN lms_tracks t ON t.id = e.track_id LEFT JOIN lms_users u ON u.id = e.user_id
             WHERE e.cohort_id = ? AND e.status IN ('active','completed') ORDER BY t.sort_order, full_name",
            [$cohortId]
        );
        $eligible = [];
        $blocked = [];
        foreach ($seats as $s) {
            $reasons = [];
            if (!(int) $s['has_capstone']) {
                $reasons[] = 'No capstone submitted';
            }
            if ((int) ($s['graduation_attended'] ?? 0) !== 1) {
                $reasons[] = 'Did not attend graduation';
            }
            if (($rank[(int) $s['id']] ?? null) === null) {
                $reasons[] = 'Not ranked in the final score run';
            }
            $s['rank_no'] = $rank[(int) $s['id']] ?? null;
            $s['name'] = trim((string) $s['certificate_name']) !== '' ? trim((string) $s['certificate_name']) : (string) $s['full_name'];
            $s['name_confirmed'] = $s['certificate_name_confirmed_at'] !== null;
            if ($reasons && $s['exception_reason'] === null) {
                $s['reasons'] = $reasons;
                $blocked[] = $s;
            } else {
                $s['reasons'] = $reasons;
                $eligible[] = $s;
            }
        }
        return ['eligible' => $eligible, 'blocked' => $blocked];
    }

    public static function grantException(int $enrolmentId, string $reason, int $userId): void
    {
        if (!Scores::isApprover($userId)) {
            throw new DomainError('approver_only', 'Only the Education Lead can make an exception.');
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 300) {
            throw new DomainError('reason', 'Write the reason for the exception (up to 300 characters).');
        }
        Db::upsert('lms_certificate_exceptions', ['enrollment_id' => $enrolmentId, 'reason' => $reason, 'granted_by' => $userId, 'granted_at' => Db::now()], ['enrollment_id']);
        Audit::log($userId, 'certificate.exception', 'enrollment', $enrolmentId, ['reason' => $reason]);
    }

    // ------------------------------------------------------------------ drafts

    /**
     * Create (or refresh) a draft for every eligible seat. Existing issued certificates are never touched.
     * @return array{created:int,refreshed:int,blocked:int}
     */
    public static function prepare(int $cohortId, int $userId, ?DateTimeImmutable $now = null): array
    {
        $run = Scores::approvedFinal($cohortId);
        if ($run === null) {
            throw new DomainError('no_final_run', 'Certificates are prepared after the Education Lead approves the final score run.');
        }
        $cohort = Db::one('SELECT starts_on FROM lms_cohorts WHERE id = ?', [$cohortId]);
        $dates = self::trainingDates((string) $cohort['starts_on']);
        $issue = self::issueDate($dates['end'], $now);
        $el = self::eligibility($cohortId);
        $created = 0;
        $refreshed = 0;
        foreach ($el['eligible'] as $s) {
            $eid = (int) $s['id'];
            $tpl = self::template((int) $s['track_id']);
            $existing = Db::one('SELECT code, status FROM lms_certificates WHERE enrollment_id = ?', [$eid]);
            if ($existing !== null && in_array($existing['status'], ['issued', 'revoked'], true)) {
                continue;
            }
            if ($existing !== null) {
                Db::exec("UPDATE lms_certificates SET name_on_certificate = ?, template_id = ?, generated_at = NULL, status = 'draft' WHERE enrollment_id = ?", [$s['name'], $tpl['id'], $eid]);
                $refreshed++;
                continue;
            }
            $seq = 1 + (int) Db::val('SELECT MAX(seq) FROM lms_certificates WHERE code LIKE ? AND issued_on = ?', [$s['cert_prefix'] . '%', $issue]);
            Db::insert('lms_certificates', [
                'code' => self::code((string) $s['cert_prefix'], $issue, $seq), 'source' => 'lms', 'track_id' => (int) $s['track_id'], 'enrollment_id' => $eid,
                'template_id' => $tpl['id'], 'name_on_certificate' => $s['name'], 'training_start' => $dates['start'], 'training_end' => $dates['end'],
                'issued_on' => $issue, 'seq' => $seq, 'status' => 'draft',
            ]);
            $created++;
        }
        if ($created || $refreshed) {
            StaffTasks::task($cohortId, 'program_lead', 'certificates', 'Review draft certificates', '/lead/certificates?cohort=' . $cohortId, Calendar::toDb(($now ?? new DateTimeImmutable('now', Calendar::utc()))->modify('+2 days')), "certs-review-$cohortId");
        }
        Audit::log($userId, 'certificate.prepare', 'cohort', $cohortId, ['created' => $created, 'refreshed' => $refreshed, 'blocked' => count($el['blocked'])]);
        return ['created' => $created, 'refreshed' => $refreshed, 'blocked' => count($el['blocked'])];
    }

    /** Change the printed name on a draft (a typo found in review) and queue a new render. */
    public static function setName(string $code, string $name, int $userId): void
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 150) {
            throw new DomainError('name', 'Enter the name as it should be printed (up to 150 characters).');
        }
        $c = Db::one('SELECT code, status, enrollment_id FROM lms_certificates WHERE code = ?', [$code]);
        if ($c === null || $c['status'] === 'revoked') {
            throw new DomainError('no_certificate', 'That certificate does not exist or was withdrawn.');
        }
        if ($c['status'] === 'issued' && !Scores::isApprover($userId)) {
            throw new DomainError('approver_only', 'Only the Education Lead corrects an issued certificate.');
        }
        Db::exec('UPDATE lms_certificates SET name_on_certificate = ?, generated_at = NULL WHERE code = ?', [$name, $code]);
        Audit::log($userId, 'certificate.rename', 'certificate', $code, ['status' => $c['status']]);
    }

    // ------------------------------------------------------------------ approve and issue

    /**
     * The Education Lead approves every draft of a cohort. Final codes are assigned in rank order, then rendering finishes the job.
     * @return array{approved:int}
     */
    public static function approveBatch(int $cohortId, int $userId, ?DateTimeImmutable $now = null): array
    {
        if (!Scores::isApprover($userId)) {
            throw new DomainError('approver_only', 'Only the Education Lead approves certificates.');
        }
        $missing = self::missingArtwork($cohortId);
        if ($missing) {
            throw new DomainError('artwork_missing', 'The certificate artwork is not uploaded yet (' . implode(', ', array_slice($missing, 0, 4)) . (count($missing) > 4 ? ', ...' : '') . '). Drafts can be previewed, but nothing can be issued until it is.');
        }
        $drafts = Db::all(
            "SELECT c.code, c.training_end, c.enrollment_id, t.cert_prefix, s.rank_no, c.name_on_certificate
             FROM lms_certificates c JOIN lms_enrollments e ON e.id = c.enrollment_id JOIN lms_tracks t ON t.id = c.track_id
             LEFT JOIN lms_score_rows s ON s.enrollment_id = e.id AND s.run_id = (SELECT MAX(id) FROM lms_score_runs WHERE cohort_id = e.cohort_id AND kind = 'final' AND approved_at IS NOT NULL)
             WHERE e.cohort_id = ? AND c.status = 'draft' ORDER BY t.sort_order, COALESCE(s.rank_no, 9999), c.name_on_certificate",
            [$cohortId]
        );
        if (!$drafts) {
            throw new DomainError('no_drafts', 'There are no draft certificates to approve.');
        }
        $failed = (int) Db::val("SELECT COUNT(*) FROM lms_certificates c JOIN lms_enrollments e ON e.id = c.enrollment_id WHERE e.cohort_id = ? AND c.status = 'draft' AND (c.used_placeholders = 1 OR c.generated_at IS NULL)", [$cohortId]);
        if ($failed) {
            throw new DomainError('not_rendered', "$failed draft(s) have not been drawn with the final artwork yet. Regenerate the drafts, check them, then approve.");
        }
        $issue = self::issueDate((string) $drafts[0]['training_end'], $now);
        $n = Db::tx(static function () use ($drafts, $issue, $userId, $now): int {
            $now ??= new DateTimeImmutable('now', Calendar::utc());
            foreach ($drafts as $d) { // free the codes first so reassigning in rank order cannot collide
                Db::exec('UPDATE lms_certificates SET code = ? WHERE code = ?', ['T' . $d['enrollment_id'], $d['code']]);
            }
            $next = [];
            foreach ($drafts as $d) {
                $p = (string) $d['cert_prefix'];
                $next[$p] ??= 1 + (int) Db::val('SELECT MAX(seq) FROM lms_certificates WHERE code LIKE ? AND issued_on = ? AND code NOT LIKE ?', [$p . '%', $issue, 'T%']);
                $seq = $next[$p]++;
                Db::exec(
                    "UPDATE lms_certificates SET code = ?, issued_on = ?, seq = ?, status = 'approved', approved_by = ?, approved_at = ?, generated_at = NULL WHERE code = ?",
                    [self::code($p, $issue, $seq), $issue, $seq, $userId, Calendar::toDb($now), 'T' . $d['enrollment_id']]
                );
            }
            return count($drafts);
        });
        foreach ($drafts as $d) {
            self::deleteFiles((string) $d['code']);
        }
        Audit::log($userId, 'certificate.approve', 'cohort', $cohortId, ['count' => $n, 'issued_on' => $issue]);
        return ['approved' => $n];
    }

    /** Artwork files still missing for the tracks of this cohort (empty = ready to issue). @return string[] */
    public static function missingArtwork(int $cohortId): array
    {
        $dir = CertRender::assetsDir();
        $missing = [];
        foreach (Db::all('SELECT DISTINCT track_id FROM lms_enrollments WHERE cohort_id = ?', [$cohortId]) as $t) {
            foreach (self::requiredAssets((int) $t['track_id']) as $f) {
                if (!is_file("$dir/$f")) {
                    $missing[$f] = $f;
                }
            }
        }
        return array_values($missing);
    }

    /** @return string[] */
    public static function requiredAssets(int $trackId): array
    {
        $tpl = self::template($trackId);
        $L = $tpl['layout']['layout'];
        return array_values(array_unique(array_filter([
            $L['canvas']['background'] ?? '', $L['canvas']['overlay'] ?? '', $L['logo']['file'] ?? '', $L['divider_top']['file'] ?? '',
            $L['seal']['file'] ?? '', $tpl['layout']['logo_strip'] ?? '',
        ])));
    }

    // ------------------------------------------------------------------ rendering

    /**
     * Draw up to $limit certificates that need it. An approved certificate becomes issued as soon as its final render exists.
     * @return array{rendered:int,issued:int,remaining:int}
     */
    public static function renderPending(int $limit = 10, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', Calendar::utc());
        $rows = Db::all("SELECT code, status FROM lms_certificates WHERE status IN ('draft','approved') AND generated_at IS NULL AND source = 'lms' ORDER BY (status = 'approved') DESC, code LIMIT " . max(1, $limit));
        $rendered = 0;
        $issued = 0;
        foreach ($rows as $r) {
            self::renderOne((string) $r['code']);
            $rendered++;
            $c = Db::one('SELECT code, status, used_placeholders, enrollment_id FROM lms_certificates WHERE code = ?', [$r['code']]);
            if ($c['status'] === 'approved' && !(int) $c['used_placeholders']) {
                Db::exec("UPDATE lms_certificates SET status = 'issued', issued_at = ? WHERE code = ? AND status = 'approved'", [Calendar::toDb($now), $c['code']]);
                $e = Db::one('SELECT user_id FROM lms_enrollments WHERE id = ?', [$c['enrollment_id']]);
                Db::exec("UPDATE lms_enrollments SET status = 'completed' WHERE id = ? AND status = 'active'", [$c['enrollment_id']]);
                if ($e !== null && $e['user_id'] !== null) {
                    Notify::user((int) $e['user_id'], 'certificate', 'Your certificate is ready', 'Congratulations. Your certificate of completion is attached, and you can download it any time.', '/certificate', 'cert-' . $c['code'], true, [
                        'attachments' => [['sub' => 'certificates', 'name' => $c['code'] . '.pdf', 'as' => 'Ethioware-certificate-' . $c['code'] . '.pdf', 'type' => 'application/pdf']],
                    ]);
                }
                $issued++;
            }
        }
        $left = (int) Db::val("SELECT COUNT(*) FROM lms_certificates WHERE status IN ('draft','approved') AND generated_at IS NULL AND source = 'lms'");
        return ['rendered' => $rendered, 'issued' => $issued, 'remaining' => $left];
    }

    /** Draws one certificate and stores the files and their hashes. */
    public static function renderOne(string $code): void
    {
        $c = Db::one('SELECT c.*, t.slug AS track_slug FROM lms_certificates c JOIN lms_tracks t ON t.id = c.track_id WHERE c.code = ?', [$code]);
        if ($c === null) {
            throw new DomainError('no_certificate', 'That certificate does not exist.');
        }
        $tpl = self::template((int) $c['track_id']);
        $meta = $tpl['layout'];
        $tokens = self::tokens((string) $c['training_start'], (string) $c['training_end']);
        $data = [
            'code' => (string) $c['code'], 'name' => (string) $c['name_on_certificate'],
            'body_en' => strtr((string) $tpl['body_en'], $tokens), 'body_fr' => strtr((string) $tpl['body_fr'], $tokens),
            'from_label' => (string) $tpl['from_label'], 'logo_strip' => (string) ($meta['logo_strip'] ?? ''),
            'layout' => $meta['layout'], 'shared' => $meta['shared_text'],
        ];
        $full = CertRender::render($data);
        $webp = CertRender::webp($full['image']);
        $noQr = CertRender::render($data, ['qr' => false]);
        $q = $noQr['qr_box'];
        $q['matrix'] = Qr::matrix('https://ethioware.org/' . $c['code']);
        $pdf = Pdf::certificate(CertRender::jpeg($noQr['image']), (int) $meta['layout']['canvas']['w'], (int) $meta['layout']['canvas']['h'], $q, 'Certificate of Completion ' . $c['code']);
        Storage::put('certificates', $c['code'] . '.webp', $webp);
        Storage::put('certificates', $c['code'] . '.pdf', $pdf);
        $warn = $full['overflow'] ? 'Text does not fit: ' . implode(', ', $full['overflow']) : '';
        Db::exec(
            'UPDATE lms_certificates SET render_sha256 = ?, pdf_sha256 = ?, used_placeholders = ?, render_warnings = ?, generated_at = ? WHERE code = ?',
            [hash('sha256', $webp), hash('sha256', $pdf), $full['placeholders'] ? 1 : 0, $warn, Db::now(), $c['code']]
        );
    }

    public static function deleteFiles(string $code): void
    {
        foreach (['webp', 'pdf'] as $ext) {
            $p = Storage::path('certificates', "$code.$ext");
            if (is_file($p)) {
                @unlink($p);
            }
        }
    }

    // ------------------------------------------------------------------ revoke, read

    public static function revoke(string $code, string $reason, int $userId, ?DateTimeImmutable $now = null): void
    {
        if (!Scores::isApprover($userId)) {
            throw new DomainError('approver_only', 'Only the Education Lead withdraws a certificate.');
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 200) {
            throw new DomainError('reason', 'Write the reason (up to 200 characters).');
        }
        $c = Db::one('SELECT status FROM lms_certificates WHERE code = ?', [$code]);
        if ($c === null || $c['status'] !== 'issued') {
            throw new DomainError('not_issued', 'Only an issued certificate can be withdrawn.');
        }
        Db::exec("UPDATE lms_certificates SET status = 'revoked', revoked_at = ?, revoke_reason = ? WHERE code = ?", [Calendar::toDb($now ?? new DateTimeImmutable('now', Calendar::utc())), $reason, $code]);
        Audit::log($userId, 'certificate.revoke', 'certificate', $code, ['reason' => $reason]);
    }

    /** @return ?array<string,mixed> the learner's issued certificate */
    public static function issuedFor(int $enrolmentId): ?array
    {
        return Db::one(
            "SELECT c.code, c.name_on_certificate, c.issued_on, c.status, c.pdf_sha256, t.title AS track_title FROM lms_certificates c JOIN lms_tracks t ON t.id = c.track_id
             WHERE c.enrollment_id = ? AND c.status = 'issued'",
            [$enrolmentId]
        );
    }

    /** @return array<string,mixed> */
    public static function template(int $trackId): array
    {
        $t = Db::one('SELECT id, track_id, version, body_en, body_fr, from_label, layout_json FROM lms_certificate_templates WHERE track_id = ? AND is_active = 1 ORDER BY id DESC LIMIT 1', [$trackId]);
        if ($t === null) {
            throw new DomainError('no_template', 'There is no approved certificate template for this track. Seed and approve one first.');
        }
        $t['layout'] = json_decode((string) $t['layout_json'], true) ?: [];
        return $t;
    }

    /** @return array<int,array<string,mixed>> certificates of a cohort for the review screen */
    public static function forCohort(int $cohortId): array
    {
        return Db::all(
            "SELECT c.code, c.status, c.name_on_certificate, c.issued_on, c.generated_at, c.used_placeholders, c.render_warnings, c.verify_count, t.title AS track_title, e.id AS enrollment_id, e.certificate_name_confirmed_at
             FROM lms_certificates c JOIN lms_enrollments e ON e.id = c.enrollment_id JOIN lms_tracks t ON t.id = c.track_id WHERE e.cohort_id = ? ORDER BY t.sort_order, c.seq, c.code",
            [$cohortId]
        );
    }
}
