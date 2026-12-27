<?php
declare(strict_types=1);

namespace Lms;

/** Certificates: the learner's page and downloads, and the Program Lead / Education Lead review screen. */
final class CertificateController
{
    private static function uid(): int
    {
        return (int) Auth::user()['id'];
    }

    // ------------------------------------------------------------------ learner

    public static function mine(Request $r): Response
    {
        return LearnerController::page(static function (array $seat): Response {
            $cert = Certificates::issuedFor((int) $seat['id']);
            $why = [];
            if ($cert === null) {
                foreach (Certificates::eligibility((int) $seat['cohort_id'])['blocked'] as $b) {
                    if ((int) $b['id'] === (int) $seat['id']) {
                        $why = $b['reasons'];
                    }
                }
            }
            return Response::html(View::page('learner/certificate', [
                'seat' => $seat, 'cert' => $cert, 'why' => $why,
                'faq' => Faq::block('certificate.page', ['seat' => $seat], 'About your certificate'),
            ], 'My certificate', 'progress'));
        });
    }

    public static function file(Request $r, array $p): Response
    {
        $kind = (string) $p[0];
        $seat = Auth::seat(self::uid());
        $cert = $seat ? Certificates::issuedFor((int) $seat['id']) : null;
        if ($cert === null || !in_array($kind, ['pdf', 'webp'], true)) {
            return Response::notFound();
        }
        $bytes = Storage::get('certificates', $cert['code'] . '.' . $kind);
        if ($bytes === null) {
            return Response::notFound();
        }
        return new Response(200, $bytes, [
            'Content-Type' => $kind === 'pdf' ? 'application/pdf' : 'image/webp',
            'Content-Disposition' => 'attachment; filename="Ethioware-certificate-' . $cert['code'] . '.' . $kind . '"',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    // ------------------------------------------------------------------ public

    /** The certificate picture on the verification page: issued certificates only (withdrawn ones show no picture). */
    public static function publicImage(Request $r, array $p): Response
    {
        $code = strtoupper((string) $p[0]);
        $ok = preg_match('/^(MB|EB|SEB|LB)\d{7,}$/', $code) && (int) Db::val("SELECT COUNT(*) FROM lms_certificates WHERE code = ? AND status = 'issued'", [$code]) === 1;
        $bytes = $ok ? Storage::get('certificates', $code . '.webp') : null;
        if ($bytes === null) {
            return Response::notFound();
        }
        return new Response(200, $bytes, ['Content-Type' => 'image/webp', 'Cache-Control' => 'public, max-age=3600', 'X-Robots-Tag' => 'noindex']);
    }

    /** The QR code alone, for the code of an issued certificate: GET /verify/MB0404271.png */
    public static function qrPng(string $code): Response
    {
        $ok = preg_match('/^(MB|EB|SEB|LB)\d{7,}$/', $code) && (int) Db::val("SELECT COUNT(*) FROM lms_certificates WHERE code = ? AND status = 'issued'", [$code]) === 1;
        if (!$ok) {
            return Response::notFound();
        }
        return new Response(200, CertRender::qrPng('https://ethioware.org/' . $code), ['Content-Type' => 'image/png', 'Cache-Control' => 'public, max-age=86400', 'X-Robots-Tag' => 'noindex']);
    }

    // ------------------------------------------------------------------ staff

    public static function index(Request $r): Response
    {
        $cohorts = Db::all("SELECT id, name, status FROM lms_cohorts WHERE status IN ('running','graduation','closed') ORDER BY starts_on DESC LIMIT 20");
        $id = $r->int('cohort', $cohorts ? (int) $cohorts[0]['id'] : 0);
        $c = Db::one('SELECT id, name, status, starts_on FROM lms_cohorts WHERE id = ?', [$id]);
        $view = ['cohorts' => $cohorts, 'c' => $c, 'canApprove' => Auth::hasAnyRole(['education_lead', 'admin'])];
        if ($c !== null) {
            $view += [
                'finalRun' => Scores::approvedFinal((int) $c['id']), 'el' => Certificates::eligibility((int) $c['id']), 'certs' => Certificates::forCohort((int) $c['id']),
                'missing' => Certificates::missingArtwork((int) $c['id']), 'dates' => Certificates::trainingDates((string) $c['starts_on']),
                'pending' => (int) Db::val("SELECT COUNT(*) FROM lms_certificates WHERE status IN ('draft','approved') AND generated_at IS NULL AND source = 'lms'"),
            ];
        }
        return Response::html(View::page('lead/certificates', $view, 'Certificates', 'certificates'));
    }

    private static function cohortBack(int $cohort): Response
    {
        return Response::redirect('/lead/certificates?cohort=' . $cohort);
    }

    public static function prepare(Request $r): Response
    {
        $cohort = $r->int('cohort');
        $res = Certificates::prepare($cohort, self::uid());
        $draw = Certificates::renderPending(6);
        Flash::add('ok', $res['created'] . ' draft(s) created, ' . $res['refreshed'] . ' refreshed' . ($res['blocked'] ? ', ' . $res['blocked'] . ' held back (see the list below)' : '') . '.' . ($draw['remaining'] ? ' ' . $draw['remaining'] . ' still being drawn; this page will show them shortly.' : ''));
        return self::cohortBack($cohort);
    }

    public static function approve(Request $r): Response
    {
        $cohort = $r->int('cohort');
        $res = Certificates::approveBatch($cohort, self::uid());
        $draw = Certificates::renderPending(6);
        Flash::add('ok', $res['approved'] . ' certificate(s) approved. ' . $draw['issued'] . ' issued so far' . ($draw['remaining'] ? '; the rest follow within a few minutes.' : '.'));
        return self::cohortBack($cohort);
    }

    public static function render(Request $r): Response
    {
        $cohort = $r->int('cohort');
        $res = Certificates::renderPending(6);
        Flash::add('ok', $res['rendered'] . ' drawn' . ($res['remaining'] ? ', ' . $res['remaining'] . ' to go.' : '. All done.'));
        return self::cohortBack($cohort);
    }

    public static function rename(Request $r, array $p): Response
    {
        Certificates::setName((string) $p[0], $r->str('name'), self::uid());
        $draw = Certificates::renderPending(3);
        Flash::add('ok', 'Name updated' . ($draw['rendered'] ? ' and the certificate redrawn.' : '; it will be redrawn shortly.'));
        return self::cohortBack($r->int('cohort'));
    }

    public static function revoke(Request $r, array $p): Response
    {
        Certificates::revoke((string) $p[0], $r->str('reason'), self::uid());
        Flash::add('ok', 'The certificate is withdrawn. The verification page now says so.');
        return self::cohortBack($r->int('cohort'));
    }

    public static function exception(Request $r): Response
    {
        Certificates::grantException($r->int('enrollment'), $r->str('reason'), self::uid());
        Flash::add('ok', 'Exception recorded. Prepare the drafts again to include this learner.');
        return self::cohortBack($r->int('cohort'));
    }

    /** Staff preview of any certificate picture, drafts included. */
    public static function image(Request $r, array $p): Response
    {
        $code = strtoupper((string) $p[0]);
        if (!preg_match('/^(MB|EB|SEB|LB)\d{7,}$/', $code) && !preg_match('/^T\d+$/', $code)) {
            return Response::notFound();
        }
        $bytes = Storage::get('certificates', $code . '.webp');
        return $bytes === null ? Response::notFound() : new Response(200, $bytes, ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, max-age=60']);
    }
}
