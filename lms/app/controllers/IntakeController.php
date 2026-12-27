<?php
declare(strict_types=1);

namespace Lms;

/**
 * POST /api/intake/payment: one payment-form response, sent by the script attached to the response sheet.
 * Off unless LMS_INTAKE_SECRET is set. The body is signed (HMAC-SHA256) and time-stamped; nothing is verified or
 * enrolled by this call.
 */
final class IntakeController
{
    private const WINDOW = 600;

    public static function payment(Request $r): Response
    {
        $secret = Config::string('LMS_INTAKE_SECRET');
        if (strlen($secret) < 24) {
            return Response::notFound();
        }
        if (!RateLimit::hit('intake', $r->ip, 120, 600)) {
            return Response::json(['ok' => false], 429);
        }
        $ts = $r->header('x-lms-timestamp');
        $sig = strtolower($r->header('x-lms-signature'));
        if (strlen($r->body) > 5000 || !ctype_digit($ts) || abs(time() - (int) $ts) > self::WINDOW
            || !hash_equals(hash_hmac('sha256', $ts . '.' . $r->body, $secret), $sig)) {
            return Response::json(['ok' => false, 'message' => 'Not accepted.'], 403);
        }
        $d = json_decode($r->body, true);
        if (!is_array($d)) {
            return Response::json(['ok' => false, 'message' => 'Not understood.'], 422);
        }
        $row = [];
        foreach (['name', 'email', 'program', 'package', 'transaction_ref', 'payer', 'telegram'] as $k) {
            $row[$k] = is_scalar($d[$k] ?? null) ? (string) $d[$k] : '';
        }
        return Response::json(['ok' => true] + Payments::intake($row, 'pay_page'));
    }
}
