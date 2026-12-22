<?php
declare(strict_types=1);

namespace Lms;

final class LearnerController
{
    /** @return array<string,mixed> the signed-in learner's seat, or a redirect when there is none */
    private static function seat(): array
    {
        $u = Auth::user();
        $seat = $u ? Auth::seat((int) $u['id']) : null;
        if ($seat === null) {
            throw new NoSeat();
        }
        return $seat;
    }

    private static function nowDb(): string
    {
        return Db::now();
    }

    /** Runs a learner page; people with no seat see a friendly explanation instead of an error. */
    public static function page(callable $fn): Response
    {
        try {
            return $fn(self::seat());
        } catch (NoSeat) {
            return Response::html(View::page('learner/noseat', ['email' => (string) (Auth::user()['email'] ?? '')], 'No seat found', 'dashboard'));
        }
    }

    public static function dashboard(Request $r): Response
    {
        return self::page(static function (array $seat) use ($r): Response {
            if ($seat['onboarding_done_at'] === null && $seat['status'] === 'active') {
                return Response::redirect('/onboarding');
            }
            $now = new \DateTimeImmutable('now', Calendar::utc());
            $week = max(1, min(Calendar::COHORT_WEEKS, Calendar::weekAt((string) $seat['starts_on'], $now)));
            $started = $seat['cohort_status'] !== 'enrolling' && $now >= Calendar::weekOpens((string) $seat['starts_on'], 1);
            $items = $started ? Progress::weekItems((int) $seat['id'], $week) : [];
            $theme = Db::one('SELECT theme, is_catch_up, is_capstone FROM lms_week_themes WHERE version_id = ? AND track_id = ? AND week_no = ?', [$seat['version_id'], $seat['track_id'], $week]);
            $cw = Db::one('SELECT opens_at, due_at, released_at FROM lms_cohort_weeks WHERE cohort_id = ? AND week_no = ?', [$seat['cohort_id'], $week]);
            $overdue = Progress::overdue((int) $seat['id'], self::nowDb());
            $totals = Db::one(
                "SELECT COUNT(*) AS total, SUM(CASE WHEN p.status = 'completed' THEN 1 ELSE 0 END) AS done
                 FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id
                 WHERE p.enrollment_id = ? AND i.tier = 'core' AND i.kind <> 'capstone'",
                [$seat['id']]
            );
            $catchup = Db::one("SELECT id, title, target_week, starts_at, status FROM lms_catchups WHERE cohort_id = ? AND (track_id IS NULL OR track_id = ?) AND status IN ('scheduled','polling','planned') ORDER BY target_week, id LIMIT 1", [$seat['cohort_id'], $seat['track_id']]);
            $ctx = ['seat' => $seat, 'week' => $week];
            return Response::html(View::page('learner/dashboard', [
                'seat' => $seat, 'week' => $week, 'theme' => $theme, 'cw' => $cw, 'items' => $items, 'overdue' => $overdue,
                'totals' => $totals, 'catchup' => $catchup, 'started' => $started,
                'pinned' => Chat::pinnedAnnouncements((int) $seat['cohort_id'], (int) $seat['user_id']),
                'chatUnread' => Chat::unreadTotal((int) $seat['user_id']),
                'faqHeader' => Faq::block('dashboard.cohort_header', $ctx, 'About your cohort'),
                'faqWeek' => Faq::block('dashboard.this_week', $ctx, 'This week'),
                'faqOverdue' => $overdue ? Faq::block('overdue.banner', $ctx, 'Behind on something?') : '',
                'faqProgress' => Faq::block('dashboard.progress_widget', $ctx, 'About your progress'),
                'canSelf' => self::canSelf($seat, $week),
            ], 'Dashboard', 'dashboard'));
        });
    }

    /** Whether the one-tap extension may be offered for this week right now (the rules themselves are enforced on POST). */
    private static function canSelf(array $seat, int $week): bool
    {
        return (int) $seat['self_extension_enabled'] === 1 && $seat['self_extension_used_at'] === null
            && $seat['status'] === 'active' && $week >= (int) $seat['self_extension_first_week'] && $week <= (int) $seat['self_extension_last_week'];
    }

    public static function onboarding(Request $r): Response
    {
        return self::page(static function (array $seat): Response {
            $ctx = ['seat' => $seat];
            return Response::html(View::page('learner/onboarding', [
                'seat' => $seat,
                'faqHow' => Faq::block('onboarding.how_it_works', $ctx, 'How the programme works'),
                'faqKa' => Faq::block('onboarding.ka_join', $ctx, 'Joining the Khan Academy class'),
                'faqAck' => Faq::block('onboarding.acknowledge', $ctx, 'Before you confirm'),
            ], 'Welcome', 'dashboard'));
        });
    }

    public static function onboardingSave(Request $r): Response
    {
        return self::page(static function (array $seat) use ($r): Response {
            if ($r->str('ack') !== '1') {
                throw new DomainError('ack_required', 'Please tick the box to confirm you have read the programme rules.');
            }
            $ka = $r->str('ka_display_name');
            if (mb_strlen($ka) < 2 || mb_strlen($ka) > 150) {
                throw new DomainError('ka_name', 'Type your name exactly as it appears in Khan Academy.');
            }
            $kaEmail = strtolower($r->str('ka_login_email'));
            if ($kaEmail !== '' && !filter_var($kaEmail, FILTER_VALIDATE_EMAIL)) {
                throw new DomainError('ka_email', 'That Khan Academy email address does not look right.');
            }
            if ($r->str('ka_joined') !== '1') {
                throw new DomainError('ka_joined', 'Join the Khan Academy class first, then tick the box.');
            }
            $now = Db::now();
            Db::exec(
                'UPDATE lms_enrollments SET ack_graduation_at = COALESCE(ack_graduation_at, ?), ka_joined_at = COALESCE(ka_joined_at, ?), ka_display_name = ?, ka_login_email = ?, onboarding_done_at = COALESCE(onboarding_done_at, ?) WHERE id = ?',
                [$now, $now, $ka, $kaEmail, $now, $seat['id']]
            );
            Audit::log((int) Auth::user()['id'], 'onboarding.done', 'enrollment', (int) $seat['id']);
            Flash::add('ok', 'You are all set. Welcome to the cohort.');
            return Response::redirect('/dashboard');
        });
    }

    public static function week(Request $r, array $p): Response
    {
        return self::page(static function (array $seat) use ($p): Response {
            $n = (int) $p[0];
            if ($n < 1 || $n > Calendar::COHORT_WEEKS) {
                return Response::notFound();
            }
            $cw = Db::one('SELECT opens_at, due_at, released_at FROM lms_cohort_weeks WHERE cohort_id = ? AND week_no = ?', [$seat['cohort_id'], $n]);
            $theme = Db::one('SELECT theme, is_catch_up, is_capstone FROM lms_week_themes WHERE version_id = ? AND track_id = ? AND week_no = ?', [$seat['version_id'], $seat['track_id'], $n]);
            $released = $cw !== null && $cw['released_at'] !== null;
            $items = $released ? Progress::weekItems((int) $seat['id'], $n) : [];
            $ctx = ['seat' => $seat, 'week' => $n];
            return Response::html(View::page('learner/week', [
                'seat' => $seat, 'n' => $n, 'cw' => $cw, 'theme' => $theme, 'released' => $released, 'items' => $items,
                'kaAt' => KaImport::lastImportAt((int) $seat['cohort_id'], (int) $seat['track_id']),
                'canSelf' => $released && self::canSelf($seat, $n),
                'faqHeader' => Faq::block('week.header', $ctx, 'Good to know this week'),
                'faqKa' => Faq::block('ka.panel_header', $ctx, 'Working in Khan Academy'),
                'faqMore' => Faq::block('week.need_more_time', $ctx, 'Need more time?'),
                'faqCapstone' => $theme && $theme['is_capstone'] ? Faq::block('capstone.page', $ctx, 'About the capstone') : '',
            ], 'Week ' . $n, 'dashboard'));
        });
    }

    public static function progress(Request $r): Response
    {
        return self::page(static function (array $seat): Response {
            $rows = Db::all(
                "SELECT i.week_no, i.title, i.tier, i.kind, p.status, p.score_pct, p.due_at
                 FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id
                 WHERE p.enrollment_id = ? ORDER BY i.week_no, i.tier, i.sort_order",
                [$seat['id']]
            );
            $ctx = ['seat' => $seat];
            return Response::html(View::page('learner/progress', [
                'seat' => $seat, 'rows' => $rows, 'ka' => KaImport::forLearner((int) $seat['id']),
                'result' => Scores::forLearner((int) $seat['id']), 'cert' => Certificates::issuedFor((int) $seat['id']),
                'faqScore' => Faq::block('progress.score_explainer', $ctx, 'How scores work'),
                'faqLetter' => Faq::block('progress.rec_letter', $ctx, 'Recommendation letters'),
            ], 'My progress', 'progress'));
        });
    }

    /** POST /extension/self and /api/extension/self: the one-tap "Give me more time". */
    public static function extensionSelf(Request $r): Response
    {
        return self::page(static function (array $seat) use ($r): Response {
            $week = $r->int('week');
            $res = Extensions::selfService((int) $seat['id'], $week, null, (int) Auth::user()['id']);
            $text = 'Done. Week ' . $week . ' is now due ' . Time::due($res['new_due_at']) . ' (Addis Ababa time). That was your one extension; if you need more later, you can still ask.';
            if ($r->wantsJson()) {
                return Response::json(['ok' => true, 'new_due_at' => $res['new_due_at'], 'new_due_text' => Time::due($res['new_due_at']), 'days' => $res['days'], 'items' => $res['items'], 'message' => $text]);
            }
            Flash::add('ok', $text);
            return Response::redirect('/week/' . $week);
        });
    }

    public static function extensionForm(Request $r): Response
    {
        return self::page(static function (array $seat) use ($r): Response {
            $week = max(1, min(Calendar::COHORT_WEEKS, $r->int('week', 1)));
            $ctx = ['seat' => $seat, 'week' => $week];
            $mine = Db::all("SELECT week_no, days_requested, status, reason, created_at FROM lms_extension_requests WHERE enrollment_id = ? AND source = 'learner_request' ORDER BY id DESC LIMIT 10", [$seat['id']]);
            return Response::html(View::page('learner/extension', [
                'seat' => $seat, 'week' => $week, 'mine' => $mine, 'buttonUnused' => $seat['self_extension_used_at'] === null && (int) $seat['self_extension_enabled'] === 1,
                'faq' => Faq::block('extension.form', $ctx, 'How extensions work'),
            ], 'Need more time?', 'dashboard'));
        });
    }

    public static function extensionRequest(Request $r): Response
    {
        return self::page(static function (array $seat) use ($r): Response {
            Extensions::request((int) $seat['id'], $r->int('week'), $r->int('days', 3), $r->str('reason'));
            Flash::add('ok', 'Request sent. The Program Lead will reply here within two working days.');
            return Response::redirect('/extension/request?week=' . $r->int('week'));
        });
    }

    public static function certificateName(Request $r): Response
    {
        return self::page(static function (array $seat) use ($r): Response {
            $name = preg_replace('/\s+/u', ' ', $r->str('name')) ?? '';
            if (mb_strlen($name) < 3 || mb_strlen($name) > 150 || !preg_match('/^[\p{L}\p{M}\' .\-]+$/u', $name)) {
                throw new DomainError('bad_name', 'Use letters, spaces, dots, hyphens and apostrophes only (3 to 150 characters).');
            }
            if ($r->str('confirm') !== '1') {
                throw new DomainError('confirm_name', 'Tick the box to confirm the spelling.');
            }
            if (!in_array($seat['cohort_status'], ['running', 'graduation'], true)) {
                throw new DomainError('not_now', 'Name confirmation is open while the cohort is running.');
            }
            Db::exec('UPDATE lms_enrollments SET certificate_name = ?, certificate_name_confirmed_at = ? WHERE id = ?', [$name, Db::now(), $seat['id']]);
            Audit::log((int) Auth::user()['id'], 'certificate.name', 'enrollment', (int) $seat['id']);
            Flash::add('ok', 'Thank you. Your certificate will carry this name exactly as written.');
            return Response::redirect(App::safeReturn($r, '/progress'));
        });
    }

    public static function letters(Request $r): Response
    {
        return self::page(static function (array $seat): Response {
            return Response::html(View::page('learner/letters', [
                'seat' => $seat, 'mine' => Letters::forEnrolment((int) $seat['id']),
                'faq' => Faq::block('progress.rec_letter', ['seat' => $seat], 'About recommendation letters'),
            ], 'Recommendation letter', 'progress'));
        });
    }

    public static function letterRequest(Request $r): Response
    {
        return self::page(static function (array $seat) use ($r): Response {
            Letters::request((int) $seat['id'], (int) Auth::user()['id'], $r->str('purpose'), $r->str('addressee'), $r->str('needed_by') ?: null, $r->str('notes'));
            Flash::add('ok', 'Request received. The Education Lead will draft your letter and you will see it here once approved.');
            return Response::redirect('/letters');
        });
    }

    public static function faqFeedback(Request $r, array $p): Response
    {
        $id = Db::val('SELECT id FROM lms_faq_entries WHERE slug = ?', [$p[0]]);
        $u = Auth::user();
        if ($id !== null && RateLimit::hit('faqfb', (string) $u['id'], 60, 600)) {
            $seat = Auth::seat((int) $u['id']);
            Db::insert('lms_faq_events', [
                'faq_entry_id' => (int) $id, 'user_id' => (int) $u['id'], 'cohort_id' => $seat['cohort_id'] ?? null,
                'placement' => mb_substr($r->str('placement', 'help.center'), 0, 60),
                'event' => $r->str('answered') === '1' ? 'helpful' : 'not_helpful', 'created_at' => Db::now(),
            ]);
        }
        if ($r->wantsJson()) {
            return Response::json(['ok' => true]);
        }
        // "Not really" leads straight to asking a person, with the question already filled in.
        if ($r->str('answered') === '0' && $id !== null) {
            return Response::redirect('/help/ask?about=' . rawurlencode($p[0]) . '&from=' . rawurlencode($r->str('placement')));
        }
        Flash::add('ok', 'Thank you for telling us.');
        return Response::redirect(App::safeReturn($r, '/help'));
    }
}

/** Internal: the signed-in person has no seat yet. */
final class NoSeat extends \RuntimeException
{
}
