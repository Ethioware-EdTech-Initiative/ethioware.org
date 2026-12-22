<?php
declare(strict_types=1);

namespace Lms;

/** Cohort settings, the progress board, nudges and the learner profile. */
final class ConsoleController
{
    private static function uid(): int
    {
        return (int) Auth::user()['id'];
    }

    private static function cohort(int $id): ?array
    {
        return Db::one('SELECT * FROM lms_cohorts WHERE id = ?', [$id]);
    }

    private static function cohortTracks(int $cohortId): array
    {
        return Db::all(
            'SELECT t.id, t.slug, t.title, ct.ka_class_code, ct.ka_class_id, ct.ka_assign_strategy, t.ka_class_code AS default_code
             FROM lms_cohort_tracks ct JOIN lms_tracks t ON t.id = ct.track_id WHERE ct.cohort_id = ? ORDER BY t.sort_order',
            [$cohortId]
        );
    }

    // ------------------------------------------------------------------ settings

    public static function settings(Request $r, array $p): Response
    {
        $c = self::cohort((int) $p[0]);
        if ($c === null) {
            return Response::notFound();
        }
        return Response::html(View::page('console/settings', ['c' => $c, 'tracks' => self::cohortTracks((int) $c['id'])], $c['name'] . ' settings', 'cohorts'));
    }

    public static function saveSettings(Request $r, array $p): Response
    {
        $c = self::cohort((int) $p[0]);
        if ($c === null) {
            return Response::notFound();
        }
        $id = (int) $c['id'];
        $url = static function (string $v, string $label): string {
            if ($v !== '' && (!preg_match('#^https://[^\s]+$#', $v) || mb_strlen($v) > 500)) {
                throw new DomainError('bad_url', "$label: paste the full link, starting with https://");
            }
            return $v;
        };
        $grad = null;
        $date = $r->str('graduation_date');
        if ($date !== '') {
            $local = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . $r->str('graduation_time', '14:00'), Calendar::eat());
            if ($local === false) {
                throw new DomainError('bad_date', 'Check the graduation date and time.');
            }
            $grad = Calendar::toDb($local->setTimezone(Calendar::utc()));
            if ($grad < Calendar::toDb(Calendar::weekOpens((string) $c['starts_on'], Calendar::CURRICULUM_WEEKS))) {
                throw new DomainError('too_early', 'Graduation comes at the end of the cohort, not before Week 7.');
            }
        }
        $first = max(1, min(Calendar::CURRICULUM_WEEKS - 1, $r->int('self_extension_first_week', 2)));
        $last = max($first, min(Calendar::CURRICULUM_WEEKS - 1, $r->int('self_extension_last_week', 6)));
        $days = $r->int('self_extension_days', 4);
        if ($days < 1 || $days > 14) {
            throw new DomainError('bad_days', 'The self-service extension is 1 to 14 days.');
        }
        $note = mb_substr($r->str('rec_letter_note'), 0, 400);
        Db::tx(static function () use ($r, $id, $c, $grad, $url, $first, $last, $days, $note): void {
            Db::exec(
                'UPDATE lms_cohorts SET graduation_at = ?, graduation_url = ?, graduation_recording_url = ?, self_extension_enabled = ?, self_extension_days = ?, self_extension_first_week = ?, self_extension_last_week = ?, rec_letter_guidance_json = ? WHERE id = ?',
                [$grad, $url($r->str('graduation_url'), 'Graduation link'), $url($r->str('graduation_recording_url'), 'Recording link'),
                 $r->str('self_extension_enabled') === '1' ? 1 : 0, $days, $first, $last, $note === '' ? null : json_encode(['note' => $note], JSON_UNESCAPED_UNICODE), $id]
            );
            foreach (self::cohortTracks($id) as $t) {
                $code = strtoupper(trim($r->map('ka_code')[$t['id']] ?? ''));
                $classId = trim($r->map('ka_id')[$t['id']] ?? '');
                $strategy = ($r->map('ka_strategy')[$t['id']] ?? '') === 'weekly' ? 'weekly' : 'all_at_start';
                if (!preg_match('/^[A-Z0-9]{0,20}$/', $code) || !preg_match('/^[A-Za-z0-9]{0,20}$/', $classId)) {
                    throw new DomainError('bad_code', 'A Khan class code and id contain only letters and digits.');
                }
                Db::exec('UPDATE lms_cohort_tracks SET ka_class_code = ?, ka_class_id = ?, ka_assign_strategy = ? WHERE cohort_id = ? AND track_id = ?', [$code, $classId, $strategy, $id, $t['id']]);
            }
            Audit::log(self::uid(), 'cohort.settings', 'cohort', $id);
        });
        if ($r->str('announce') === '1' && $grad !== null) {
            $ch = Db::val("SELECT id FROM lms_channels WHERE cohort_id = ? AND kind = 'announcements'", [$id]);
            if ($ch !== null) {
                Chat::post(self::uid(), (int) $ch, 'Graduation is on ' . Time::dateTime($grad) . ' (Addis Ababa time). Attendance is required for a certificate. Details: ' . Config::baseUrl() . '/graduation');
            }
        }
        Flash::add('ok', 'Cohort settings saved.');
        return Response::redirect("/lead/cohorts/$id/settings");
    }

    // ------------------------------------------------------------------ board and nudges

    public static function board(Request $r, array $p): Response
    {
        $c = self::cohort((int) $p[0]);
        if ($c === null) {
            return Response::notFound();
        }
        $filter = isset(Board::FILTERS[$r->str('filter')]) ? $r->str('filter') : 'all';
        return Response::html(View::page('console/board', [
            'c' => $c, 'rows' => Board::rows((int) $c['id'], $r->int('track'), $filter), 'filter' => $filter,
            'track' => $r->int('track'), 'tracks' => self::cohortTracks((int) $c['id']),
        ], $c['name'] . ' board', 'cohorts'));
    }

    public static function nudges(Request $r, array $p): Response
    {
        $c = self::cohort((int) $p[0]);
        if ($c === null) {
            return Response::notFound();
        }
        return Response::html(View::page('console/nudges', ['c' => $c, 'rows' => Engagement::quietThisWeek((int) $c['id'])], 'Nudge inactive learners', 'cohorts'));
    }

    public static function sendNudges(Request $r, array $p): Response
    {
        $ids = array_map('intval', (array) ($r->input()['enrolments'] ?? []));
        $n = Engagement::nudge((int) $p[0], $ids, $r->str('message'), self::uid());
        Db::exec("UPDATE lms_staff_tasks SET done_at = ?, done_by = ? WHERE cohort_id = ? AND kind = 'nudge_inactive' AND due_at < ? AND done_at IS NULL", [Db::now(), self::uid(), (int) $p[0], gmdate('Y-m-d H:i:s', time() + 4 * 86400)]);
        Flash::add('ok', $n === 0 ? 'Nobody new to nudge: each learner gets at most one a day.' : "Sent to $n learner" . ($n === 1 ? '.' : 's.'));
        return Response::redirect('/lead/cohorts/' . (int) $p[0] . '/nudges');
    }

    // ------------------------------------------------------------------ one learner

    public static function learner(Request $r, array $p): Response
    {
        $s = Seats::get((int) $p[0]);
        $id = (int) $s['id'];
        return Response::html(View::page('console/learner', [
            's' => $s,
            'weeks' => Db::all(
                "SELECT i.week_no, COUNT(*) AS total, SUM(CASE WHEN p.status = 'completed' THEN 1 ELSE 0 END) AS done
                 FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id WHERE p.enrollment_id = ? AND i.tier = 'core' AND i.kind <> 'capstone' GROUP BY i.week_no ORDER BY i.week_no", [$id]),
            'extensions' => Db::all('SELECT week_no, days_requested, source, status, reason, created_at FROM lms_extension_requests WHERE enrollment_id = ? ORDER BY id DESC', [$id]),
            'help' => $s['user_id'] === null ? [] : Db::all('SELECT id, topic, status, created_at FROM lms_help_requests WHERE user_id = ? ORDER BY id DESC LIMIT 10', [$s['user_id']]),
            'notes' => Db::all("SELECT n.body, n.created_at, COALESCE(NULLIF(u.full_name, ''), u.email) AS author FROM lms_staff_notes n JOIN lms_users u ON u.id = n.author_id WHERE n.enrollment_id = ? ORDER BY n.id DESC", [$id]),
            'targets' => Seats::deferralTargets($id),
        ], $s['full_name'] ?: $s['invite_email'], 'cohorts'));
    }

    public static function note(Request $r, array $p): Response
    {
        Seats::get((int) $p[0]);
        Seats::note((int) $p[0], $r->str('body'), self::uid());
        return Response::redirect('/lead/enrollments/' . (int) $p[0]);
    }

    public static function message(Request $r, array $p): Response
    {
        $s = Seats::get((int) $p[0]);
        if ($s['user_id'] === null) {
            throw new DomainError('not_signed_in', 'This learner has not signed in yet. Send the invitation again instead.');
        }
        return Response::redirect('/chat/' . Chat::directFor((int) $s['user_id'], (int) $s['cohort_id']));
    }

    public static function reinvite(Request $r, array $p): Response
    {
        $s = Seats::get((int) $p[0]);
        if (!RateLimit::hit('reinvite', (string) $s['id'], 3, 86400)) {
            throw new DomainError('slow_down', 'The invitation was already sent several times today.');
        }
        Cohorts::invite((int) $s['id'], 'invite-' . $s['id'] . '-' . bin2hex(random_bytes(4)));
        Flash::add('ok', 'Invitation sent again.');
        return Response::redirect('/lead/enrollments/' . (int) $p[0]);
    }

    public static function defer(Request $r, array $p): Response
    {
        $new = Seats::defer((int) $p[0], $r->int('cohort_id'), self::uid());
        Flash::add('ok', 'Moved to the later cohort. The learner has been emailed.');
        return Response::redirect('/lead/enrollments/' . $new);
    }

    public static function withdraw(Request $r, array $p): Response
    {
        Seats::withdraw((int) $p[0], $r->str('reason'), self::uid());
        Flash::add('ok', 'Marked as withdrawn. Their records are kept.');
        return Response::redirect('/lead/enrollments/' . (int) $p[0]);
    }

    public static function reinstate(Request $r, array $p): Response
    {
        Seats::reinstate((int) $p[0], self::uid());
        Flash::add('ok', 'Seat restored.');
        return Response::redirect('/lead/enrollments/' . (int) $p[0]);
    }

    // ------------------------------------------------------------------ payments

    public static function paymentImport(Request $r): Response
    {
        $csv = $r->upload('sheet', Payments::MAX_BYTES);
        if ($csv === null) {
            throw new DomainError('no_file', 'Choose the CSV export of the payment form responses.');
        }
        $res = Payments::importCsv($csv, self::uid());
        Flash::add('ok', "{$res['added']} new payment(s) imported, {$res['flagged']} need checking, {$res['duplicate']} were already here.");
        return Response::redirect('/lead/payments');
    }

    public static function paymentEdit(Request $r, array $p): Response
    {
        $amount = $r->str('amount');
        Payments::update(
            (int) $p[0], $r->str('name'), $r->str('email'), array_values(array_filter((array) ($r->input()['tracks'] ?? []), 'is_string')),
            is_numeric($amount) ? (float) $amount : null, $r->str('discount') === '' ? null : $r->int('discount'), $r->str('notes'), self::uid()
        );
        Flash::add('ok', 'Payment updated. Verify it once you have checked the money arrived.');
        return Response::redirect('/lead/payments');
    }
}
