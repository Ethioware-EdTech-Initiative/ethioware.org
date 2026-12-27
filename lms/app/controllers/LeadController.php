<?php
declare(strict_types=1);

namespace Lms;

/** The Program Lead / staff console. Every action goes through the same domain classes the tests cover. */
final class LeadController
{
    private static function uid(): int
    {
        return (int) Auth::user()['id'];
    }

    private static function back(Request $r, string $fallback): Response
    {
        return Response::redirect(App::safeReturn($r, $fallback));
    }

    private static function cohortOr404(int $id): ?array
    {
        return Db::one('SELECT c.*, v.label AS version_label, v.approved_at AS version_approved_at FROM lms_cohorts c JOIN lms_curriculum_versions v ON v.id = c.version_id WHERE c.id = ?', [$id]);
    }

    public static function today(Request $r): Response
    {
        $roles = Auth::user()['roles'];
        $isAdmin = in_array('admin', $roles, true);
        $tasks = Db::all(
            'SELECT t.id, t.role, t.kind, t.title, t.url, t.due_at, c.name AS cohort_name FROM lms_staff_tasks t LEFT JOIN lms_cohorts c ON c.id = t.cohort_id
             WHERE t.done_at IS NULL ORDER BY CASE WHEN t.due_at IS NULL THEN 1 ELSE 0 END, t.due_at, t.id LIMIT 200'
        );
        if (!$isAdmin) {
            $tasks = array_values(array_filter($tasks, static fn($t) => in_array($t['role'], $roles, true)));
        }
        $now = Db::now();
        $counts = [
            'extensions' => (int) Db::val("SELECT COUNT(*) FROM lms_extension_requests WHERE status = 'pending'"),
            'payments' => (int) Db::val("SELECT COUNT(*) FROM lms_payments WHERE status IN ('submitted','unmatched')"),
            'letters' => (int) Db::val("SELECT COUNT(*) FROM lms_recommendation_requests WHERE status = 'requested'"),
        ];
        if (Chat::isStaff(self::uid())) {
            $counts['dms'] = count(array_filter(Chat::inbox(self::uid()), static fn($d) => $d['waiting']));
            $counts['reports'] = count(Chat::openReports());
        }
        return Response::html(View::page('lead/today', ['tasks' => $tasks, 'counts' => $counts, 'now' => $now, 'roles' => $roles], 'Today', 'today'));
    }

    public static function taskDone(Request $r, array $p): Response
    {
        Db::exec('UPDATE lms_staff_tasks SET done_at = ?, done_by = ? WHERE id = ? AND done_at IS NULL', [Db::now(), self::uid(), (int) $p[0]]);
        return self::back($r, '/lead');
    }

    public static function cohorts(Request $r): Response
    {
        $cohorts = Db::all(
            "SELECT c.id, c.name, c.starts_on, c.status, v.label AS version_label,
                    (SELECT COUNT(*) FROM lms_enrollments e WHERE e.cohort_id = c.id AND e.status IN ('invited','active','completed','not_completed')) AS seats
             FROM lms_cohorts c JOIN lms_curriculum_versions v ON v.id = c.version_id ORDER BY c.starts_on DESC"
        );
        return Response::html(View::page('lead/cohorts', [
            'cohorts' => $cohorts,
            'versions' => Db::all('SELECT id, label, approved_at FROM lms_curriculum_versions ORDER BY id DESC'),
            'tracks' => Db::all('SELECT slug, title FROM lms_tracks ORDER BY sort_order'),
        ], 'Cohorts', 'cohorts'));
    }

    public static function cohortCreate(Request $r): Response
    {
        $tracks = array_values(array_filter((array) ($r->input()['tracks'] ?? []), 'is_string'));
        if (!$tracks) {
            throw new DomainError('no_tracks', 'Pick at least one track for this cohort.');
        }
        $id = Cohorts::create($r->str('name'), $r->int('version_id'), $r->str('starts_on'), $tracks, self::uid());
        Flash::add('ok', 'Cohort created as a draft. Check the calendar below, then open enrolment.');
        return Response::redirect('/lead/cohorts/' . $id);
    }

    public static function cohort(Request $r, array $p): Response
    {
        $c = self::cohortOr404((int) $p[0]);
        if ($c === null) {
            return Response::notFound();
        }
        $id = (int) $c['id'];
        $weeks = Db::all('SELECT * FROM lms_cohort_weeks WHERE cohort_id = ? ORDER BY week_no', [$id]);
        $roster = Db::all(
            "SELECT e.id, e.invite_email, e.status, e.onboarding_done_at, e.ka_joined_at, e.self_extension_used_at, e.certificate_name_confirmed_at, t.title AS track_title,
                    u.full_name,
                    (SELECT COUNT(*) FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id WHERE p.enrollment_id = e.id AND p.status <> 'completed' AND p.due_at < ? AND i.tier = 'core' AND i.kind <> 'capstone') AS overdue
             FROM lms_enrollments e JOIN lms_tracks t ON t.id = e.track_id LEFT JOIN lms_users u ON u.id = e.user_id
             WHERE e.cohort_id = ? ORDER BY t.sort_order, e.invite_email",
            [Db::now(), $id]
        );
        $payments = Db::all(
            "SELECT p.id, p.learner_name, p.learner_email, p.track_slugs FROM lms_payments p WHERE p.status = 'verified'
             ORDER BY p.id DESC LIMIT 100"
        );
        $tracks = Db::all('SELECT t.id, t.slug, t.title FROM lms_tracks t JOIN lms_cohort_tracks ct ON ct.track_id = t.id WHERE ct.cohort_id = ? ORDER BY t.sort_order', [$id]);
        $catchups = Db::all('SELECT id, title, target_week, status, starts_at FROM lms_catchups WHERE cohort_id = ? ORDER BY target_week, id', [$id]);
        return Response::html(View::page('lead/cohort', [
            'c' => $c, 'weeks' => $weeks, 'roster' => $roster, 'payments' => $payments, 'tracks' => $tracks,
            'catchups' => $catchups, 'clusters' => Extensions::clusteredWeeks($id),
            'ka' => array_reduce($tracks, static fn($acc, $t) => $acc + KaImport::standings($id, (int) $t['id']), []),
        ], $c['name'], 'cohorts'));
    }

    public static function cohortStatus(Request $r, array $p): Response
    {
        Cohorts::setStatus((int) $p[0], $r->str('status'), self::uid());
        Flash::add('ok', 'Cohort status updated.');
        return Response::redirect('/lead/cohorts/' . (int) $p[0]);
    }

    public static function enrol(Request $r, array $p): Response
    {
        Cohorts::enrol((int) $p[0], $r->str('track'), $r->int('payment_id'), self::uid());
        Flash::add('ok', 'Seat created. The learner has been emailed an invitation.');
        return Response::redirect('/lead/cohorts/' . (int) $p[0]);
    }

    public static function khanSetup(Request $r, array $p): Response
    {
        $c = self::cohortOr404((int) $p[0]);
        if ($c === null) {
            return Response::notFound();
        }
        $tracks = Db::all(
            'SELECT t.id, t.slug, t.title, ct.ka_setup_done_at, ct.ka_class_code, ct.ka_assign_strategy FROM lms_cohort_tracks ct JOIN lms_tracks t ON t.id = ct.track_id WHERE ct.cohort_id = ? ORDER BY t.sort_order',
            [$c['id']]
        );
        foreach ($tracks as &$t) {
            $t['weeks'] = [];
            foreach (Db::all('SELECT week_no, theme, is_catch_up FROM lms_week_themes WHERE version_id = ? AND track_id = ? ORDER BY week_no', [$c['version_id'], $t['id']]) as $w) {
                $w['items'] = Db::all(
                    "SELECT title, subject, ka_path, ka_assign_mode, lessons_json, est_minutes, est_source, tier, mapping_assumed FROM lms_curriculum_items
                     WHERE version_id = ? AND track_id = ? AND week_no = ? AND ka_assign_mode <> 'none' ORDER BY tier, sort_order",
                    [$c['version_id'], $t['id'], $w['week_no']]
                );
                $t['weeks'][] = $w;
            }
        }
        unset($t);
        return Response::html(View::page('lead/khan', ['c' => $c, 'tracks' => $tracks], 'Khan setup sheet', 'cohorts'));
    }

    public static function khanDone(Request $r, array $p): Response
    {
        $n = Db::exec('UPDATE lms_cohort_tracks SET ka_setup_done_at = ? WHERE cohort_id = ? AND track_id = ? AND ka_setup_done_at IS NULL', [Db::now(), (int) $p[0], (int) $p[1]]);
        if ($n > 0) {
            Db::exec('UPDATE lms_staff_tasks SET done_at = ?, done_by = ? WHERE dedupe_key = ? AND done_at IS NULL', [Db::now(), self::uid(), 'ka-brief-' . (int) $p[0] . '-' . (int) $p[1]]);
            Audit::log(self::uid(), 'khan.setup_done', 'cohort', (int) $p[0], ['track' => (int) $p[1]]);
        }
        Flash::add('ok', 'Marked as assigned in Khan Academy.');
        return Response::redirect('/lead/cohorts/' . (int) $p[0] . '/khan');
    }

    public static function khanImportForm(Request $r, array $p): Response
    {
        $c = self::cohortOr404((int) $p[0]);
        if ($c === null) {
            return Response::notFound();
        }
        $tracks = Db::all('SELECT t.id, t.title FROM lms_tracks t JOIN lms_cohort_tracks ct ON ct.track_id = t.id WHERE ct.cohort_id = ? ORDER BY t.sort_order', [$c['id']]);
        foreach ($tracks as &$t) {
            $t['last'] = KaImport::lastImportAt((int) $c['id'], (int) $t['id']);
        }
        unset($t);
        $recent = Db::all(
            "SELECT i.id, i.status, i.created_at, i.applied_at, i.students_total, i.students_matched, t.title AS track_title
             FROM lms_ka_imports i JOIN lms_tracks t ON t.id = i.track_id WHERE i.cohort_id = ? ORDER BY i.id DESC LIMIT 15",
            [$c['id']]
        );
        return Response::html(View::page('lead/khan_import', ['c' => $c, 'tracks' => $tracks, 'recent' => $recent], 'Import Khan progress', 'cohorts'));
    }

    public static function khanImportUpload(Request $r, array $p): Response
    {
        $csv = $r->upload('report', KaImport::MAX_BYTES);
        if ($csv === null || trim($csv) === '') {
            throw new DomainError('no_file', 'Choose the CSV file you downloaded from Khan Academy.');
        }
        $id = KaImport::preview((int) $p[0], $r->int('track_id'), $csv, self::uid());
        return Response::redirect('/lead/khan-imports/' . $id);
    }

    public static function khanImportShow(Request $r, array $p): Response
    {
        $imp = Db::one('SELECT i.*, t.title AS track_title, c.name AS cohort_name FROM lms_ka_imports i JOIN lms_tracks t ON t.id = i.track_id JOIN lms_cohorts c ON c.id = i.cohort_id WHERE i.id = ?', [(int) $p[0]]);
        if ($imp === null) {
            return Response::notFound();
        }
        $data = json_decode((string) $imp['summary_json'], true) ?: ['columns' => [], 'students' => []];
        $learners = KaImport::learners((int) $imp['cohort_id'], (int) $imp['track_id']);
        $c = Db::one('SELECT version_id FROM lms_cohorts WHERE id = ?', [$imp['cohort_id']]);
        $items = Db::all('SELECT id, week_no, title FROM lms_curriculum_items WHERE version_id = ? AND track_id = ? ORDER BY week_no, sort_order', [$c['version_id'], $imp['track_id']]);
        $inFile = [];
        foreach ($data['students'] as $s) {
            if (!empty($s['match']['enrolment'])) {
                $inFile[(int) $s['match']['enrolment']] = true;
            }
        }
        return Response::html(View::page('lead/khan_preview', [
            'imp' => $imp, 'data' => $data, 'learners' => $learners, 'items' => $items, 'inFile' => $inFile,
        ], 'Check the Khan import', 'cohorts'));
    }

    public static function khanImportApply(Request $r, array $p): Response
    {
        $res = KaImport::apply((int) $p[0], $r->map('student'), $r->map('column'), self::uid());
        $n = (int) $res['learners_updated'];
        $msg = "Khan progress imported for $n learner" . ($n === 1 ? '' : 's') . '.';
        if ((int) $res['learners_missing'] > 0) {
            $msg .= ' ' . (int) $res['learners_missing'] . ' learner(s) were not in the Khan file; a task was added for you.';
        }
        Flash::add('ok', $msg);
        $cohort = (int) Db::val('SELECT cohort_id FROM lms_ka_imports WHERE id = ?', [(int) $p[0]]);
        return Response::redirect('/lead/cohorts/' . $cohort);
    }

    public static function khanImportDiscard(Request $r, array $p): Response
    {
        KaImport::discard((int) $p[0], self::uid());
        Flash::add('ok', 'Import discarded. Nothing was changed.');
        $cohort = (int) Db::val('SELECT cohort_id FROM lms_ka_imports WHERE id = ?', [(int) $p[0]]);
        return Response::redirect('/lead/cohorts/' . $cohort . '/khan/import');
    }

    public static function cohortExtension(Request $r, array $p): Response
    {
        $day = $r->str('new_due_date');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            throw new DomainError('bad_date', 'Pick the new due date.');
        }
        $due = new \DateTimeImmutable($day . ' 23:59:00', Calendar::eat());
        $week = $r->int('week');
        $cur = Db::val('SELECT due_at FROM lms_cohort_weeks WHERE cohort_id = ? AND week_no = ?', [(int) $p[0], $week]);
        if ($cur === null) {
            throw new DomainError('bad_week', 'Pick a week from 1 to 8.');
        }
        if (Calendar::toDb($due) <= (string) $cur) {
            throw new DomainError('not_later', 'The new date must be later than the current due date.');
        }
        $track = $r->int('track_id');
        $n = Extensions::cohortWide((int) $p[0], $track > 0 ? $track : null, $week, Calendar::toDb($due), self::uid(), $r->str('reason'));
        Flash::add('ok', "Extension applied: $n learner" . ($n === 1 ? '' : 's') . ' moved to ' . Time::due(Calendar::toDb($due)) . '.');
        return Response::redirect('/lead/cohorts/' . (int) $p[0]);
    }

    public static function extensions(Request $r): Response
    {
        $pending = Db::all(
            "SELECT r.id, r.week_no, r.days_requested, r.reason, r.created_at, e.id AS enrollment_id, e.invite_email, e.self_extension_used_at, t.title AS track_title, c.name AS cohort_name
             FROM lms_extension_requests r JOIN lms_enrollments e ON e.id = r.enrollment_id JOIN lms_tracks t ON t.id = e.track_id JOIN lms_cohorts c ON c.id = e.cohort_id
             WHERE r.status = 'pending' ORDER BY r.created_at"
        );
        $recent = Db::all(
            "SELECT r.id, r.week_no, r.days_requested, r.status, r.source, r.decided_at, e.invite_email, c.name AS cohort_name
             FROM lms_extension_requests r JOIN lms_enrollments e ON e.id = r.enrollment_id JOIN lms_cohorts c ON c.id = e.cohort_id
             WHERE r.status <> 'pending' AND r.source <> 'staff' ORDER BY r.id DESC LIMIT 30"
        );
        return Response::html(View::page('lead/extensions', ['pending' => $pending, 'recent' => $recent], 'Extensions', 'extensions'));
    }

    public static function extensionDecide(Request $r, array $p): Response
    {
        $approve = $r->str('decision') === 'approve';
        $days = $r->int('days');
        Extensions::decide((int) $p[0], $approve, self::uid(), $days > 0 ? $days : null);
        Flash::add('ok', $approve ? 'Approved. The learner has been told.' : 'Declined.');
        return Response::redirect('/lead/extensions');
    }

    public static function grantExtension(Request $r, array $p): Response
    {
        Extensions::grantAnother((int) $p[0], self::uid());
        Flash::add('ok', 'The learner has their one-tap extension again.');
        return self::back($r, '/lead/extensions');
    }

    public static function payments(Request $r): Response
    {
        $rows = Db::all("SELECT id, learner_name, learner_email, track_slugs, amount, currency, transaction_ref, payer_name, discount_pct, notes, status, created_at FROM lms_payments ORDER BY (status IN ('submitted','unmatched')) DESC, id DESC LIMIT 200");
        return Response::html(View::page('lead/payments', ['rows' => $rows, 'tracks' => Db::all('SELECT slug, title FROM lms_tracks ORDER BY sort_order'), 'canVerify' => Auth::hasAnyRole(['operations', 'admin'])], 'Payments', 'payments'));
    }

    public static function paymentRecord(Request $r): Response
    {
        $email = strtolower($r->str('email'));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $r->str('name') === '') {
            throw new DomainError('bad_payment', 'Enter the learner name and a valid email address.');
        }
        $tracks = array_values(array_filter((array) ($r->input()['tracks'] ?? []), 'is_string'));
        if (!$tracks) {
            throw new DomainError('no_tracks', 'Pick the track or tracks that were paid for.');
        }
        $amount = $r->str('amount') !== '' && is_numeric($r->str('amount')) ? (float) $r->str('amount') : null;
        Cohorts::recordPayment($r->str('name'), $email, $tracks, 'manual', $r->str('transaction_ref'), $amount);
        Flash::add('ok', 'Payment recorded. It now needs verification before any seat can be created.');
        return Response::redirect('/lead/payments');
    }

    public static function paymentVerify(Request $r, array $p): Response
    {
        Cohorts::verifyPayment((int) $p[0], self::uid());
        Flash::add('ok', 'Payment verified. The learner can now be enrolled.');
        return Response::redirect('/lead/payments');
    }

    public static function letters(Request $r): Response
    {
        $rows = Db::all(
            "SELECT q.id, q.purpose, q.addressee, q.needed_by, q.status, q.created_at, e.invite_email, t.title AS track_title
             FROM lms_recommendation_requests q JOIN lms_enrollments e ON e.id = q.enrollment_id JOIN lms_tracks t ON t.id = e.track_id
             ORDER BY (q.status IN ('requested','drafting')) DESC, q.needed_by IS NULL, q.needed_by, q.id DESC LIMIT 100"
        );
        return Response::html(View::page('lead/letters', ['rows' => $rows], 'Recommendation letters', 'letters'));
    }
}
