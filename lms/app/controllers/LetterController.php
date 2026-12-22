<?php
declare(strict_types=1);

namespace Lms;

/** Recommendation letters: the draft editor for staff and the PDF download for the learner. */
final class LetterController
{
    private static function uid(): int
    {
        return (int) Auth::user()['id'];
    }

    public static function edit(Request $r, array $p): Response
    {
        $q = Letters::get((int) $p[0]);
        if ($q === null) {
            return Response::notFound();
        }
        return Response::html(View::page('lead/letter', [
            'q' => $q, 'facts' => Letters::facts((int) $q['id']), 'canApprove' => Auth::hasAnyRole(['education_lead', 'admin']),
            'prior' => Db::all("SELECT id, purpose, status, approved_at FROM lms_recommendation_requests WHERE enrollment_id = ? AND id <> ? ORDER BY id DESC", [$q['enrollment_id'], $q['id']]),
        ], 'Letter for ' . $q['full_name'], 'letters'));
    }

    public static function start(Request $r, array $p): Response
    {
        Letters::startDraft((int) $p[0], self::uid());
        return Response::redirect('/lead/letters/' . (int) $p[0]);
    }

    public static function save(Request $r, array $p): Response
    {
        Letters::saveDraft((int) $p[0], $r->str('draft'), self::uid());
        Flash::add('ok', 'Draft saved.');
        return Response::redirect('/lead/letters/' . (int) $p[0]);
    }

    public static function regenerate(Request $r, array $p): Response
    {
        Db::exec("UPDATE lms_recommendation_requests SET draft_md = NULL WHERE id = ? AND status IN ('requested','drafting')", [(int) $p[0]]);
        Letters::startDraft((int) $p[0], self::uid());
        Flash::add('ok', 'Draft rebuilt from the latest results.');
        return Response::redirect('/lead/letters/' . (int) $p[0]);
    }

    public static function approve(Request $r, array $p): Response
    {
        if ($r->str('draft') !== '') {
            Letters::saveDraft((int) $p[0], $r->str('draft'), self::uid());
        }
        Letters::approve((int) $p[0], self::uid());
        Flash::add('ok', 'Approved. The learner can now download the PDF.');
        return Response::redirect('/lead/letters/' . (int) $p[0]);
    }

    public static function decline(Request $r, array $p): Response
    {
        Letters::decline((int) $p[0], $r->str('reason'), self::uid());
        Flash::add('ok', 'The learner has been told.');
        return Response::redirect('/lead/letters');
    }

    /** The learner's own approved letter. */
    public static function pdf(Request $r, array $p): Response
    {
        $seat = Auth::seat(self::uid());
        $bytes = $seat ? Letters::pdfFor((int) $p[0], (int) $seat['id']) : null;
        if ($bytes === null) {
            return Response::notFound();
        }
        return new Response(200, $bytes, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="Ethioware-recommendation-letter.pdf"', 'Cache-Control' => 'private, max-age=300']);
    }
}
