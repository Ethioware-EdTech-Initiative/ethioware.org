<?php
declare(strict_types=1);

namespace Lms;

use DateTimeImmutable;

/** Loads certificates issued before the LMS (code, name, start, end) so /verify covers them and they can be revoked. */
final class LegacyCertificates
{
    /** @return array{added:int,skipped:array<int,string>} */
    public static function import(string $csv, int $actorId): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $csv);
        rewind($fh);
        $head = array_map(static fn($h) => strtolower(trim((string) $h)), fgetcsv($fh, null, ',', '"', '') ?: []);
        foreach (['code', 'name', 'start', 'end'] as $need) {
            if (!in_array($need, $head, true)) {
                throw new DomainError('legacy_columns', 'The file needs the columns code, name, start, end (dates as YYYY-MM-DD).');
            }
        }
        $tracks = [];
        foreach (Db::all('SELECT id, cert_prefix FROM lms_tracks') as $t) {
            $tracks[(string) $t['cert_prefix']] = (int) $t['id'];
        }
        $added = 0;
        $skipped = [];
        $line = 1;
        while (($cells = fgetcsv($fh, null, ',', '"', '')) !== false) {
            $line++;
            $r = [];
            foreach ($head as $i => $h) {
                $r[$h] = trim((string) ($cells[$i] ?? ''));
            }
            $code = strtoupper($r['code'] ?? '');
            if ($code === '') {
                continue;
            }
            if (!preg_match('/^(SEB|MB|EB|LB)(\d{2})(\d{2})(\d{2})(\d{1,3})$/', $code, $m) || !isset($tracks[$m[1]]) || !checkdate((int) $m[3], (int) $m[2], 2000 + (int) $m[4])) {
                $skipped[] = "Line $line: $code is not a certificate code";
                continue;
            }
            $date = static fn(string $s): bool => ($d = DateTimeImmutable::createFromFormat('!Y-m-d', $s)) !== false && $d->format('Y-m-d') === $s;
            if (($r['name'] ?? '') === '' || !$date($r['start'] ?? '') || !$date($r['end'] ?? '') || $r['end'] < $r['start']) {
                $skipped[] = "Line $line: check the name and dates of $code";
                continue;
            }
            if (Db::val('SELECT 1 FROM lms_certificates WHERE code = ?', [$code]) !== null) {
                $skipped[] = "Line $line: $code is already recorded";
                continue;
            }
            Db::insert('lms_certificates', [
                'code' => $code, 'source' => 'legacy_import', 'track_id' => $tracks[$m[1]], 'name_on_certificate' => mb_substr($r['name'], 0, 150),
                'training_start' => $r['start'], 'training_end' => $r['end'], 'issued_on' => sprintf('20%s-%s-%s', $m[4], $m[3], $m[2]),
                'seq' => (int) $m[5], 'status' => 'issued', 'issued_at' => Db::now(),
            ]);
            $added++;
        }
        fclose($fh);
        Audit::log($actorId, 'certificate.legacy_import', 'certificate', 'legacy', ['added' => $added, 'skipped' => count($skipped)]);
        return ['added' => $added, 'skipped' => $skipped];
    }
}
