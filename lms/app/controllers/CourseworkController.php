<?php
declare(strict_types=1);

namespace Lms;

/** Learner pages that gather things in one place: Khan Academy, graduation, and the printable week sheet. */
final class CourseworkController
{
    public static function khan(Request $r): Response
    {
        return LearnerController::page(static function (array $seat): Response {
            $rows = Db::all(
                "SELECT i.week_no, i.title, i.subject, i.ka_path, i.tier, i.est_minutes, p.status, p.score_pct, p.due_at
                 FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id
                 WHERE p.enrollment_id = ? AND i.ka_path <> '' ORDER BY i.week_no, i.tier, i.sort_order",
                [$seat['id']]
            );
            return Response::html(View::page('learner/khan', [
                'seat' => $seat, 'rows' => $rows,
                'code' => Cohorts::kaClassCode((int) $seat['cohort_id'], (int) $seat['track_id']),
                'importedAt' => KaImport::lastImportAt((int) $seat['cohort_id'], (int) $seat['track_id']),
                'faq' => Faq::block('ka.panel_header', ['seat' => $seat], 'Working in Khan Academy'),
            ], 'Khan Academy', 'khan'));
        });
    }

    public static function graduation(Request $r): Response
    {
        return LearnerController::page(static function (array $seat): Response {
            $c = Db::one('SELECT graduation_at, graduation_url, graduation_recording_url FROM lms_cohorts WHERE id = ?', [$seat['cohort_id']]);
            $order = Db::all(
                "SELECT t.title AS track, cp.title, COALESCE(NULLIF(e.certificate_name, ''), NULLIF(u.full_name, ''), 'A classmate') AS name
                 FROM lms_capstones cp JOIN lms_enrollments e ON e.id = cp.enrollment_id JOIN lms_tracks t ON t.id = e.track_id LEFT JOIN lms_users u ON u.id = e.user_id
                 WHERE e.cohort_id = ? AND cp.submitted_at IS NOT NULL AND e.status IN ('active','completed') ORDER BY t.sort_order, cp.submitted_at",
                [$seat['cohort_id']]
            );
            return Response::html(View::page('learner/graduation', [
                'seat' => $seat, 'c' => $c, 'order' => $order,
                'faq' => Faq::block('capstone.page', ['seat' => $seat], 'About the capstone and graduation'),
            ], 'Graduation', 'graduation'));
        });
    }

    /** A one-file copy of the week, for reading offline or when the site or the power is down. */
    public static function weekPdf(Request $r, array $p): Response
    {
        return LearnerController::page(static function (array $seat) use ($p): Response {
            $n = (int) $p[0];
            $pdf = WeekSheet::pdf((int) $seat['id'], $n);
            return $pdf === null ? Response::notFound() : new Response(200, $pdf, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => "attachment; filename=\"ethioware-week-$n.pdf\"",
                'Content-Length' => (string) strlen($pdf),
            ]);
        });
    }
}
