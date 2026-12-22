<?php
declare(strict_types=1);

namespace Lms;

/**
 * Payment intake: the Google Form behind ethioware.org/pay, either uploaded as the sheet's CSV export or posted row by
 * row by the script in docs/payment-form-sync.gs. Everything arrives unverified; Operations verifies.
 */
final class Payments
{
    public const MAX_BYTES = 2_000_000;

    /** Header words that identify each column of the form's sheet. Order matters: the first match wins. */
    private const COLUMNS = [
        'payer' => ['account holder', 'payer'],
        'email' => ['email', 'e-mail'],
        'telegram' => ['telegram'],
        'transaction_ref' => ['transaction', 'txn', 'reference'],
        'program' => ['program', 'course', 'track'],
        'package' => ['package', 'plan'],
        'name' => ['full name', 'name'],
    ];

    /** @return string[] track slugs named in free text such as "Medicine Basics" */
    public static function tracks(string $program): array
    {
        $p = strtolower($program);
        $out = [];
        if (str_contains($p, 'software')) {
            $out[] = 'software';
            $p = str_replace('software engineering', '', $p);
        }
        foreach (['medicine' => 'medicine', 'engineering' => 'engineering', 'law' => 'law'] as $word => $slug) {
            if (preg_match('/\b' . $word . '\b/', $p)) {
                $out[] = $slug;
            }
        }
        return $out;
    }

    /** @return array{0:string[],1:bool} learner names, and whether the field held more than one */
    private static function names(string $raw): array
    {
        $parts = preg_split('/\s*(?:,|&|\/|;|\+|\band\b)\s*/iu', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return count($parts) > 1 ? [array_slice($parts, 0, 4), true] : [[trim($raw)], false];
    }

    /**
     * One form response. Returns how many rows were added (0 when seen before).
     * @param array<string,string> $r keys: name, email, program, package, transaction_ref, payer, telegram
     * @return array{added:int,flagged:int,duplicate:int}
     */
    public static function intake(array $r, string $source): array
    {
        $out = ['added' => 0, 'flagged' => 0, 'duplicate' => 0];
        $get = static fn(string $k, int $max): string => mb_substr(trim((string) ($r[$k] ?? '')), 0, $max);
        if ($get('name', 400) === '') {
            return $out;
        }
        [$names, $split] = self::names($get('name', 400));
        preg_match_all('/[^\s,;<>]+@[^\s,;<>]+\.[^\s,;<>]+/', strtolower($get('email', 400)), $m);
        $emails = array_values(array_filter($m[0], static fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false));
        $tracks = self::tracks($get('program', 200));
        $first = null;
        foreach ($names as $i => $name) {
            $email = $emails[$i] ?? '';
            $ref = $get('transaction_ref', 120);
            $hash = hash('sha256', mb_strtolower(implode('|', [$name, $email, $ref, implode(',', $tracks)])));
            if (Db::val('SELECT id FROM lms_payments WHERE source_row_hash = ?', [$hash]) !== null) {
                $out['duplicate']++;
                continue;
            }
            $problems = [];
            if ($split) {
                $problems[] = 'Two learners on one payment: check names and emails';
            }
            if ($email === '') {
                $problems[] = 'No email for this learner';
            }
            if (!$tracks) {
                $problems[] = 'Course not clear: "' . $get('program', 60) . '"';
            }
            if ($ref !== '' && Db::val('SELECT 1 FROM lms_payments WHERE transaction_ref = ? AND (paid_together_with IS NULL OR paid_together_with <> ?)', [$ref, $first ?? 0]) !== null && $i === 0) {
                $problems[] = 'This transaction reference was already used';
            }
            $id = Db::insert('lms_payments', [
                'source' => $source, 'source_row_hash' => $hash, 'learner_name' => mb_substr($name, 0, 150), 'learner_email' => $email,
                'telegram' => $get('telegram', 100), 'track_slugs' => implode(',', $tracks), 'package_label' => $get('package', 80),
                'transaction_ref' => $ref, 'payer_name' => $get('payer', 150), 'paid_together_with' => $first,
                'status' => $problems ? 'unmatched' : 'submitted', 'notes' => mb_substr(implode('. ', $problems), 0, 500), 'created_at' => Db::now(),
            ]);
            $first ??= $id;
            $out['added']++;
            $out['flagged'] += $problems ? 1 : 0;
        }
        return $out;
    }

    /** @return array{added:int,flagged:int,duplicate:int} */
    public static function importCsv(string $csv, int $actorId): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $csv);
        rewind($fh);
        $head = array_map(static fn($h) => strtolower(trim((string) $h)), fgetcsv($fh, null, ',', '"', '') ?: []);
        $map = [];
        foreach (self::COLUMNS as $key => $words) {
            foreach ($head as $i => $h) {
                if (in_array($i, $map, true)) {
                    continue;
                }
                foreach ($words as $w) {
                    if (str_contains($h, $w)) {
                        $map[$key] = $i;
                        break 2;
                    }
                }
            }
        }
        if (!isset($map['name'], $map['email'], $map['program'])) {
            throw new DomainError('payment_columns', 'The file needs columns for the full name, email and program. Export the form\'s response sheet as CSV.');
        }
        $total = ['added' => 0, 'flagged' => 0, 'duplicate' => 0];
        $rows = 0;
        while (($cells = fgetcsv($fh, null, ',', '"', '')) !== false) {
            if (++$rows > 2000) {
                throw new DomainError('too_many_rows', 'Import at most 2000 rows at a time.');
            }
            $r = [];
            foreach ($map as $key => $i) {
                $r[$key] = (string) ($cells[$i] ?? '');
            }
            foreach (self::intake($r, 'payment_form_import') as $k => $n) {
                $total[$k] += $n;
            }
        }
        fclose($fh);
        Audit::log($actorId, 'payment.import', 'payment', 0, $total);
        return $total;
    }

    /** Operations corrects a row before verifying it. @param string[] $tracks */
    public static function update(int $id, string $name, string $email, array $tracks, ?float $amount, ?int $discount, string $notes, int $actorId): void
    {
        $p = Db::one('SELECT * FROM lms_payments WHERE id = ?', [$id]);
        if ($p === null || !in_array($p['status'], ['submitted', 'unmatched'], true)) {
            throw new DomainError('locked', 'Only a payment still waiting for verification can be changed.');
        }
        $email = strtolower(trim($email));
        $known = array_column(Db::all('SELECT slug FROM lms_tracks'), 'slug');
        $tracks = array_values(array_intersect($known, $tracks));
        if (trim($name) === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || !$tracks) {
            throw new DomainError('bad_payment', 'Give the learner\'s name, a valid email and at least one track.');
        }
        if ($discount !== null && ($discount < 0 || $discount > 100)) {
            throw new DomainError('bad_discount', 'A discount is between 0 and 100 percent.');
        }
        Db::exec(
            "UPDATE lms_payments SET learner_name = ?, learner_email = ?, track_slugs = ?, amount = ?, discount_pct = ?, discount_approved_by = ?, notes = ?, status = 'submitted' WHERE id = ?",
            [mb_substr(trim($name), 0, 150), $email, implode(',', $tracks), $amount, $discount ?: null, $discount ? $actorId : null, mb_substr(trim($notes), 0, 500), $id]
        );
        Audit::log($actorId, 'payment.update', 'payment', $id);
    }
}
