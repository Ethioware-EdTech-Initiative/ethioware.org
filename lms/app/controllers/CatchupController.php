<?php
declare(strict_types=1);

namespace Lms;

/** Catch-up sessions: the learner pages, and the Program Lead / Education Lead console. */
final class CatchupController
{
    private static function uid(): int
    {
        return (int) Auth::user()['id'];
    }

    private static function back(Request $r, string $fallback): Response
    {
        return Response::redirect(App::safeReturn($r, $fallback));
    }

    private static function seat(): ?array
    {
        return Auth::seat(self::uid());
    }

    // ------------------------------------------------------------------ learner

    public static function index(Request $r): Response
    {
        $seat = self::seat();
        if ($seat === null) {
            return Response::html(View::page('learner/noseat', ['email' => (string) (Auth::user()['email'] ?? '')], 'No seat found', 'catchups'));
        }
        $rows = Db::all(
            "SELECT k.*, t.title AS track_title FROM lms_catchups k LEFT JOIN lms_tracks t ON t.id = k.track_id
             WHERE k.cohort_id = ? AND (k.track_id IS NULL OR k.track_id = ?) AND k.status <> 'cancelled' ORDER BY k.target_week, k.id",
            [$seat['cohort_id'], $seat['track_id']]
        );
        return Response::html(View::page('catchups/index', [
            'seat' => $seat, 'rows' => $rows, 'faq' => Faq::block('catchup.page', ['seat' => $seat], 'About catch-up sessions'),
        ], 'Catch-up sessions', 'catchups'));
    }

    /** A learner's own session, or null (so other cohorts and tracks see "not found"). */
    private static function mine(int $id): ?array
    {
        try {
            $c = Catchups::get($id);
        } catch (DomainError) {
            return null;
        }
        return Catchups::isInvited(self::uid(), $c) ? $c : null;
    }

    public static function show(Request $r, array $p): Response
    {
        $c = self::mine((int) $p[0]);
        if ($c === null) {
            return Response::notFound();
        }
        $seat = self::seat();
        $rsvp = (string) (Db::val('SELECT rsvp FROM lms_catchup_attendance WHERE catchup_id = ? AND enrollment_id = ?', [$c['id'], $seat['id']]) ?? '');
        return Response::html(View::page('catchups/show', [
            'c' => $c, 'slots' => $c['status'] === 'polling' ? Catchups::tally((int) $c['id']) : [], 'myVotes' => Catchups::myVotes(self::uid(), (int) $c['id']),
            'pollOpen' => Catchups::pollIsOpen($c), 'questions' => Catchups::questions((int) $c['id'], self::uid()), 'rsvp' => $rsvp,
            'host' => $c['host_user_id'] ? Chat::displayName((int) $c['host_user_id']) : '',
            'faq' => Faq::block('catchup.page', ['seat' => $seat], 'About catch-up sessions'),
        ], $c['title'], 'catchups'));
    }

    public static function vote(Request $r, array $p): Response
    {
        $c = self::mine((int) $p[0]) ?? throw new DomainError('no_catchup', 'That session is not available.');
        $n = Catchups::voteAll(self::uid(), (int) $c['id'], $r->map('vote'));
        Flash::add('ok', $n > 0 ? 'Thank you. Your answers are saved. You can change them until voting closes.' : 'Choose yes, maybe or no for at least one time.');
        return Response::redirect('/catchups/' . (int) $c['id']);
    }

    public static function ask(Request $r, array $p): Response
    {
        Catchups::ask(self::uid(), (int) $p[0], (string) ($r->input()['question'] ?? ''));
        Flash::add('ok', 'Your question was added to the agenda.');
        return Response::redirect('/catchups/' . (int) $p[0] . '#questions');
    }

    public static function upvote(Request $r, array $p): Response
    {
        Catchups::upvote(self::uid(), (int) $p[0]);
        $cid = (int) Db::val('SELECT catchup_id FROM lms_catchup_questions WHERE id = ?', [(int) $p[0]]);
        return Response::redirect('/catchups/' . $cid . '#questions');
    }

    public static function rsvp(Request $r, array $p): Response
    {
        Catchups::rsvp(self::uid(), (int) $p[0], $r->str('answer'));
        Flash::add('ok', $r->str('answer') === 'going' ? 'See you there.' : 'Thanks for letting us know. The recording will be posted afterwards.');
        return Response::redirect('/catchups/' . (int) $p[0]);
    }

    /** Calendar file for invited learners and the team. */
    public static function ics(Request $r, array $p): Response
    {
        $c = null;
        try {
            $c = Catchups::get((int) $p[0]);
        } catch (DomainError) {
        }
        if ($c === null || !(Chat::isStaff(self::uid()) || Catchups::isInvited(self::uid(), $c)) || $c['starts_at'] === null) {
            return Response::notFound();
        }
        return new Response(200, Catchups::ics((int) $c['id']), [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="catchup-' . (int) $c['id'] . '.ics"',
        ]);
    }

    // ------------------------------------------------------------------ staff

    public static function lead(Request $r): Response
    {
        $rows = Db::all(
            "SELECT k.*, c.name AS cohort_name, t.title AS track_title,
                    (SELECT COUNT(*) FROM lms_catchup_questions q WHERE q.catchup_id = k.id) AS questions
             FROM lms_catchups k JOIN lms_cohorts c ON c.id = k.cohort_id LEFT JOIN lms_tracks t ON t.id = k.track_id
             WHERE c.status <> 'closed' ORDER BY c.starts_on DESC, k.target_week, k.id"
        );
        return Response::html(View::page('catchups/lead', [
            'rows' => $rows, 'cohorts' => Db::all("SELECT id, name FROM lms_cohorts WHERE status IN ('enrolling','running','graduation') ORDER BY starts_on DESC"),
            'tracks' => Db::all('SELECT id, title FROM lms_tracks ORDER BY sort_order'),
        ], 'Catch-up sessions', 'catchups'));
    }

    public static function manage(Request $r, array $p): Response
    {
        try {
            $c = Catchups::get((int) $p[0]);
        } catch (DomainError) {
            return Response::notFound();
        }
        $hosts = Db::all("SELECT DISTINCT u.id, u.full_name, u.email FROM lms_users u JOIN lms_staff_roles r ON r.user_id = u.id WHERE r.role = 'education_lead' ORDER BY u.id");
        $hostId = (int) ($c['host_user_id'] ?: ($hosts[0]['id'] ?? 0));
        $suggestions = ($hostId > 0 && in_array($c['status'], ['planned', 'polling'], true)) ? Catchups::suggest($hostId, (int) $c['id']) : [];
        $learners = Catchups::learners($c);
        $attendance = [];
        foreach (Db::all('SELECT enrollment_id, rsvp, attended FROM lms_catchup_attendance WHERE catchup_id = ?', [$c['id']]) as $a) {
            $attendance[(int) $a['enrollment_id']] = $a;
        }
        return Response::html(View::page('catchups/manage', [
            'c' => $c, 'hosts' => $hosts, 'hostId' => $hostId, 'suggestions' => $suggestions, 'tally' => $c['status'] === 'polling' ? Catchups::tally((int) $c['id']) : [],
            'questions' => Catchups::questions((int) $c['id']), 'learners' => $learners, 'attendance' => $attendance,
            'windows' => $hostId > 0 ? Catchups::windows($hostId) : [], 'canHost' => Auth::hasAnyRole(['education_lead', 'admin']),
        ], $c['title'], 'catchups'));
    }

    public static function create(Request $r): Response
    {
        $track = $r->int('track_id');
        $id = Catchups::create($r->int('cohort_id'), $r->str('title'), $r->int('target_week'), $track > 0 ? $track : null, self::uid());
        Flash::add('ok', 'Session added. Now choose a time.');
        return Response::redirect('/lead/catchups/' . $id);
    }

    public static function poll(Request $r, array $p): Response
    {
        $slots = [];
        foreach ($r->map('slot') as $v) {
            if ($v !== '') {
                $slots[] = Catchups::parseEat($v);
            }
        }
        Catchups::openPoll((int) $p[0], $slots, $r->int('host_id'), self::uid());
        Flash::add('ok', 'The poll is open for ' . Catchups::POLL_HOURS . ' hours and learners were told.');
        return Response::redirect('/lead/catchups/' . (int) $p[0]);
    }

    public static function schedule(Request $r, array $p): Response
    {
        Catchups::schedule(
            (int) $p[0], Catchups::parseEat($r->str('starts_at')), $r->int('host_id'), $r->str('meeting_url'), $r->int('duration') ?: 60, self::uid(),
            (string) ($r->input()['agenda'] ?? ''), $r->str('outside') === '1'
        );
        Flash::add('ok', 'Scheduled. Learners were told in #announcements and can add it to their calendar.');
        return Response::redirect('/lead/catchups/' . (int) $p[0]);
    }

    public static function cancel(Request $r, array $p): Response
    {
        Catchups::cancel((int) $p[0], self::uid(), $r->str('reason'));
        Flash::add('ok', 'The session was cancelled and the cohort told.');
        return Response::redirect('/lead/catchups');
    }

    public static function finish(Request $r, array $p): Response
    {
        $attended = array_map('intval', array_keys(array_filter($r->map('attended'), static fn($v) => $v === '1')));
        Catchups::finish((int) $p[0], self::uid(), $attended, $r->str('recording_url'), (string) ($r->input()['notes'] ?? ''));
        Flash::add('ok', 'Saved. The recording and notes are on the session page for learners.');
        return Response::redirect('/lead/catchups/' . (int) $p[0]);
    }

    public static function markQuestion(Request $r, array $p): Response
    {
        $answered = Db::val('SELECT answered FROM lms_catchup_questions WHERE id = ?', [(int) $p[0]]);
        Catchups::markQuestion(self::uid(), (int) $p[0], (int) $answered === 0);
        return self::back($r, '/lead/catchups');
    }

    // ---- availability

    public static function availability(Request $r): Response
    {
        $hosts = Db::all("SELECT DISTINCT u.id, u.full_name, u.email FROM lms_users u JOIN lms_staff_roles r ON r.user_id = u.id WHERE r.role = 'education_lead' ORDER BY u.id");
        $rows = [];
        foreach ($hosts as $h) {
            $rows[] = ['host' => $h, 'windows' => Catchups::windows((int) $h['id'])];
        }
        return Response::html(View::page('catchups/availability', ['rows' => $rows, 'me' => self::uid(), 'canEdit' => Auth::hasAnyRole(['education_lead', 'admin'])], 'Availability', 'catchups'));
    }

    /** kind: weekly (weekday + times), once (date + times) or block (date + times to avoid). */
    public static function addWindow(Request $r): Response
    {
        $kind = $r->str('kind');
        if (!in_array($kind, ['weekly', 'once', 'block'], true)) {
            throw new DomainError('bad_window', 'Choose weekly, one date, or a time to avoid.');
        }
        $host = Auth::hasAnyRole(['admin']) && $r->int('host_id') > 0 ? $r->int('host_id') : self::uid();
        Catchups::addWindow(
            $host, $kind === 'weekly' ? $r->int('weekday') : null, $kind === 'weekly' ? null : $r->str('date'),
            $r->str('start'), $r->str('end'), $kind === 'block'
        );
        Flash::add('ok', 'Saved.');
        return Response::redirect('/lead/availability');
    }

    public static function removeWindow(Request $r, array $p): Response
    {
        Catchups::removeWindow(self::uid(), (int) $p[0]);
        Flash::add('ok', 'Removed.');
        return Response::redirect('/lead/availability');
    }
}
