<?php
declare(strict_types=1);

namespace Lms;

/** The Week 7 capstone (learner) and the graduation page (Program Lead): who submitted, who attended, feedback. */
final class CapstoneController
{
    private static function uid(): int
    {
        return (int) Auth::user()['id'];
    }

    // ------------------------------------------------------------------ learner

    public static function show(Request $r): Response
    {
        return LearnerController::page(static function (array $seat): Response {
            $ctx = ['seat' => $seat];
            $week7 = Db::one('SELECT opens_at, due_at, released_at FROM lms_cohort_weeks WHERE cohort_id = ? AND week_no = ?', [$seat['cohort_id'], Calendar::CURRICULUM_WEEKS]);
            return Response::html(View::page('learner/capstone', [
                'seat' => $seat, 'cap' => Capstone::get((int) $seat['id']), 'week7' => $week7,
                'open' => $week7 !== null && $week7['released_at'] !== null && $seat['status'] === 'active' && in_array($seat['cohort_status'], ['running', 'graduation'], true),
                'faq' => Faq::block('capstone.page', $ctx, 'About the capstone'),
            ], 'Capstone', 'dashboard'));
        });
    }

    public static function submit(Request $r): Response
    {
        return LearnerController::page(static function (array $seat) use ($r): Response {
            Capstone::submit((int) $seat['id'], self::uid(), $r->str('title'), $r->str('summary'), $r->str('slides_url'), $r->str('english') === '1');
            Flash::add('ok', 'Saved. Your Program Lead will read it and may leave feedback here. You can edit it until the cohort closes.');
            return Response::redirect('/capstone');
        });
    }

    // ------------------------------------------------------------------ staff

    public static function graduation(Request $r, array $p): Response
    {
        $c = Db::one('SELECT id, name, status, graduation_at, starts_on FROM lms_cohorts WHERE id = ?', [(int) $p[0]]);
        if ($c === null) {
            return Response::notFound();
        }
        return Response::html(View::page('lead/graduation', [
            'c' => $c, 'rows' => Capstone::roster((int) $c['id']),
            'canApprove' => Auth::hasAnyRole(['education_lead', 'admin']),
        ], 'Graduation · ' . $c['name'], 'cohorts'));
    }

    public static function attendance(Request $r, array $p): Response
    {
        $cohort = (int) $p[0];
        $present = array_map('intval', array_keys($r->map('present')));
        $all = array_map('intval', array_keys($r->map('seen')));
        $marks = [];
        foreach ($all as $eid) {
            $marks[$eid] = in_array($eid, $present, true);
        }
        Capstone::markAttendance($cohort, $marks, self::uid());
        Flash::add('ok', 'Attendance saved.');
        return Response::redirect('/lead/cohorts/' . $cohort . '/graduation');
    }

    public static function review(Request $r, array $p): Response
    {
        $eid = (int) $p[0];
        $cohort = (int) Db::val('SELECT cohort_id FROM lms_enrollments WHERE id = ?', [$eid]);
        if ($cohort === 0) {
            return Response::notFound();
        }
        Capstone::review($eid, self::uid(), $r->str('feedback'));
        Flash::add('ok', 'Feedback sent to the learner.');
        return Response::redirect('/lead/cohorts/' . $cohort . '/graduation');
    }
}
