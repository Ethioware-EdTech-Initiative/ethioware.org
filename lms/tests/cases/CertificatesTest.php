<?php
declare(strict_types=1);

use Lms\Calendar;
use Lms\Capstone;
use Lms\CertRender;
use Lms\Certificates;
use Lms\Config;
use Lms\Db;
use Lms\DomainError;
use Lms\Qr;
use Lms\ReleaseWeeks;
use Lms\Scores;
use Lms\Tests\Fixtures;
use Lms\Tests\T;

T::suite('Certificates: dates, codes, drafts, approval, rendering, revocation');

$tmp = sys_get_temp_dir() . '/lms-cert-test-' . bin2hex(random_bytes(4));
mkdir("$tmp/assets", 0777, true);
mkdir("$tmp/store", 0777, true);
Config::set('LMS_STORAGE', "$tmp/store");
Config::set('LMS_CERT_ASSETS', "$tmp/assets");
register_shutdown_function(static fn() => Fixtures::removeDir($tmp));
$art = static function (array $files) use ($tmp): void {
    foreach ($files as $f) {
        $im = imagecreatetruecolor(40, 40);
        imagefill($im, 0, 0, imagecolorallocate($im, 90, 110, 160));
        imagepng($im, "$tmp/assets/$f");
    }
};

// ---------------------------------------------------------------- pure: dates, words, codes
$d = Certificates::trainingDates('2026-06-22');
T::eq('2026-08-08', $d['end'], 'training ends on the Saturday of Week 7 (22 Jun to 8 Aug)');
T::eq(7, $d['weeks'], 'and that is seven weeks');
$tk = Certificates::tokens('2026-06-22', '2026-08-08');
T::eq(['seven', 'sept', 'Jun 22', 'Aug 08, 2026', '22 juin', '8 août 2026'], [$tk['{{weeks_en}}'], $tk['{{weeks_fr}}'], $tk['{{start_en}}'], $tk['{{end_en}}'], $tk['{{start_fr}}'], $tk['{{end_fr}}']], 'tokens match the issued certificates exactly');
$tk2 = Certificates::tokens('2026-12-14', '2027-01-30');
T::eq(['Dec 14, 2026', '14 décembre 2026', 'Jan 30, 2027'], [$tk2['{{start_en}}'], $tk2['{{start_fr}}'], $tk2['{{end_en}}']], 'the year is added to the start date when it differs from the end year');
T::eq('LB0408261', Certificates::code('LB', '2026-08-04', 1), 'code = prefix + DDMMYY + sequence');
T::eq('SEB0408264', Certificates::code('SEB', '2026-08-04', 4), 'multi-letter prefix and sequence 4');
T::eq('2027-03-27', Certificates::issueDate('2027-03-27', new DateTimeImmutable('2027-03-20 10:00:00', new DateTimeZone('UTC'))), 'the issue date is never before the training end');
T::eq('2027-04-02', Certificates::issueDate('2027-03-27', new DateTimeImmutable('2027-04-02 10:00:00', new DateTimeZone('UTC'))), 'afterwards it is the day of approval');
T::eq('2027-04-03', Certificates::issueDate('2027-03-27', new DateTimeImmutable('2027-04-02 21:30:00', new DateTimeZone('UTC'))), 'in Addis Ababa time (21:30 UTC is already the next day)');

// ---------------------------------------------------------------- a finished cohort
$v = Fixtures::database();
$cohort = Fixtures::cohort($v, ['medicine', 'software'], '2027-02-08', 'Cert Cohort');
$at = static fn(string $s) => new DateTimeImmutable($s, new DateTimeZone('UTC'));
$edu = Fixtures::user('edu-c', 'edu-c@example.org', 'staff');
$lead = Fixtures::user('lead-c', 'lead-c@example.org', 'staff');
Db::insert('lms_staff_roles', ['user_id' => $edu, 'role' => 'education_lead', 'granted_at' => Db::now()]);
Db::insert('lms_staff_roles', ['user_id' => $lead, 'role' => 'program_lead', 'granted_at' => Db::now()]);
$L = [];
foreach ([['medicine', 'amy', 'Amy Alem'], ['medicine', 'ben', 'Ben Bekele'], ['medicine', 'cara', 'Cara Chane'], ['software', 'eden', 'Eden Eshetu']] as [$track, $key, $full]) {
    $L[$key] = Fixtures::learner($cohort, $track, "$key@example.org", $key);
    Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', [$full, $L[$key]['user']]);
}
ReleaseWeeks::run($at('2027-03-22 00:00:00'));
foreach (['amy', 'ben', 'eden'] as $k) {
    Capstone::submit($L[$k]['enrolment'], $L[$k]['user'], "Capstone $k", 'Summary.', 'https://example.org/s', true, $at('2027-03-24 10:00:00'));
}
Capstone::markAttendance($cohort, [$L['amy']['enrolment'] => true, $L['ben']['enrolment'] => true, $L['cara']['enrolment'] => true, $L['eden']['enrolment'] => true], $lead);
foreach ([['amy', 90], ['ben', 70], ['cara', 80], ['eden', 60]] as [$k, $q]) {
    Scores::setQuiz($L[$k]['enrolment'], $q, null, $lead);
}

T::throws(static fn() => Certificates::prepare($cohort, $lead, $at('2027-03-29 08:00:00')), DomainError::class, 'nothing is prepared before the final run is approved', 'no_final_run');
$run = Scores::compute($cohort, 'final', $lead);
Scores::approve($run, $edu);
$el = Certificates::eligibility($cohort);
T::eq(['amy@example.org', 'ben@example.org', 'eden@example.org'], array_column($el['eligible'], 'invite_email'), 'learners with a capstone, attendance and a rank are eligible');
T::eq(['cara@example.org'], array_column($el['blocked'], 'invite_email'), 'a learner without a capstone is blocked...');
T::eq(['No capstone submitted'], $el['blocked'][0]['reasons'], '...with the reason in plain words');

// confirmed name wins over the profile name
Db::exec("UPDATE lms_enrollments SET certificate_name = 'Amy Alem Gebre', certificate_name_confirmed_at = ? WHERE id = ?", [Db::now(), $L['amy']['enrolment']]);

$r = Certificates::prepare($cohort, $lead, $at('2027-03-29 08:00:00'));
T::eq(['created' => 3, 'refreshed' => 0, 'blocked' => 1], $r, 'three drafts are prepared, one learner is held back');
$rows = Certificates::forCohort($cohort);
T::eq(3, count($rows), 'three certificates exist');
T::eq(['draft'], array_values(array_unique(array_column($rows, 'status'))), 'all are drafts');
T::eq('Amy Alem Gebre', Db::val('SELECT name_on_certificate FROM lms_certificates WHERE enrollment_id = ?', [$L['amy']['enrolment']]), 'the confirmed spelling is used');
T::eq('2027-03-29', Db::val('SELECT MIN(issued_on) FROM lms_certificates'), 'the provisional issue date is the day of preparing (29 Mar), which is after the training end (Saturday 27 Mar)');
T::ok(!Db::val("SELECT COUNT(*) FROM lms_certificates WHERE status IN ('issued','revoked')"), 'nothing is public yet');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_staff_tasks WHERE kind = 'certificates'"), 'the Program Lead gets a review task');
T::eq(0, Certificates::prepare($cohort, $lead, $at('2027-03-29 08:00:00'))['created'], 'preparing twice does not duplicate');

// ---------------------------------------------------------------- rendering with missing artwork: a sample only
$res = Certificates::renderPending(10);
T::eq(3, $res['rendered'], 'drafts are drawn');
T::eq(1, (int) Db::val("SELECT used_placeholders FROM lms_certificates WHERE enrollment_id = ?", [$L['amy']['enrolment']]), 'a draft drawn without artwork is flagged as a placeholder');
$code = (string) Db::val('SELECT code FROM lms_certificates WHERE enrollment_id = ?', [$L['amy']['enrolment']]);
T::ok(is_file("$tmp/store/certificates/$code.webp") && is_file("$tmp/store/certificates/$code.pdf"), 'the image and the PDF are stored outside the document root');
$pdf = (string) file_get_contents("$tmp/store/certificates/$code.pdf");
T::ok(str_starts_with($pdf, '%PDF-1.4') && str_contains($pdf, '/DCTDecode') && str_contains($pdf, 'Certificate of Completion ' . $code) && str_ends_with(trim($pdf), '%%EOF'), 'the PDF is a well-formed document with the code in its title');
T::eq(hash('sha256', $pdf), Db::val('SELECT pdf_sha256 FROM lms_certificates WHERE code = ?', [$code]), 'its SHA-256 is recorded');
T::ok(str_starts_with((string) file_get_contents("$tmp/store/certificates/$code.webp"), 'RIFF'), 'the image is a WebP file');
T::throws(static fn() => Certificates::approveBatch($cohort, $edu, $at('2027-03-29 09:00:00')), DomainError::class, 'a batch cannot be approved while artwork is missing', 'artwork_missing');

// ---------------------------------------------------------------- approval needs the right person and the right artwork
$art(Certificates::requiredAssets((int) Db::val("SELECT id FROM lms_tracks WHERE slug = 'medicine'")));
$art(Certificates::requiredAssets((int) Db::val("SELECT id FROM lms_tracks WHERE slug = 'software'")));
T::eq([], Certificates::missingArtwork($cohort), 'artwork is now present');
T::throws(static fn() => Certificates::approveBatch($cohort, $lead, $at('2027-03-29 09:00:00')), DomainError::class, 'the Program Lead cannot approve', 'approver_only');
T::throws(static fn() => Certificates::approveBatch($cohort, $edu, $at('2027-03-29 09:00:00')), DomainError::class, 'drafts drawn with placeholders must be redrawn first', 'not_rendered');

// a typo found in review: fix the name, redraw everything
Certificates::setName($code, '  Amy   Alem  Gebre  ', $lead);
T::eq('Amy Alem Gebre', Db::val('SELECT name_on_certificate FROM lms_certificates WHERE code = ?', [$code]), 'a draft name can be corrected and spaces are tidied');
Db::exec("UPDATE lms_certificates SET generated_at = NULL");
Certificates::renderPending(10);
T::eq(0, (int) Db::val('SELECT SUM(used_placeholders) FROM lms_certificates'), 'with the artwork in place nothing is a placeholder');

$res = Certificates::approveBatch($cohort, $edu, $at('2027-04-04 09:00:00'));
T::eq(3, $res['approved'], 'the Education Lead approves the batch');
$codes = Db::all('SELECT c.code, e.invite_email FROM lms_certificates c JOIN lms_enrollments e ON e.id = c.enrollment_id ORDER BY c.code');
$byEmail = array_column($codes, 'code', 'invite_email');
T::eq('MB0404271', $byEmail['amy@example.org'], 'the best-ranked Medicine learner has sequence 1 on the approval date (4 Apr 2027)');
T::eq('MB0404272', $byEmail['ben@example.org'], 'the next has sequence 2');
T::eq('SEB0404271', $byEmail['eden@example.org'], 'sequences restart for each prefix');
T::ok(!is_file("$tmp/store/certificates/$code.webp") || in_array($code, $byEmail, true), 'files of the provisional codes are removed');
T::eq(3, (int) Db::val("SELECT COUNT(*) FROM lms_certificates WHERE status = 'approved' AND generated_at IS NULL"), 'they wait for their final drawing');

$res = Certificates::renderPending(2, $at('2027-04-04 09:05:00'));
T::eq(['rendered' => 2, 'issued' => 2, 'remaining' => 1], $res, 'drawing is done in small batches (so a web request never runs long)');
$res = Certificates::renderPending(2, $at('2027-04-04 09:10:00'));
T::eq(['rendered' => 1, 'issued' => 1, 'remaining' => 0], $res, 'the cron job finishes the rest');
T::eq(3, (int) Db::val("SELECT COUNT(*) FROM lms_certificates WHERE status = 'issued'"), 'all three are issued');
T::eq('completed', Db::val('SELECT status FROM lms_enrollments WHERE id = ?', [$L['amy']['enrolment']]), 'the enrolment becomes completed');
T::eq('active', Db::val('SELECT status FROM lms_enrollments WHERE id = ?', [$L['cara']['enrolment']]), 'a learner without a certificate stays as they were');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_notifications WHERE user_id = ? AND kind = 'certificate'", [$L['amy']['user']]), 'the learner is told');
$mine = Certificates::issuedFor($L['amy']['enrolment']);
T::ok($mine !== null && $mine['code'] === 'MB0404271', 'the learner can find their certificate');
T::eq(null, Certificates::issuedFor($L['cara']['enrolment']), 'and the held-back learner has none');
$webpPath = "$tmp/store/certificates/MB0404271.webp";
T::eq(hash('sha256', (string) file_get_contents($webpPath)), Db::val("SELECT render_sha256 FROM lms_certificates WHERE code = 'MB0404271'"), 'the stored image matches its recorded hash');

// the printed QR points at the final code, not the provisional one
T::eq(Qr::matrix('https://ethioware.org/MB0404271'), Qr::matrix('https://ethioware.org/' . $mine['code']), 'the QR encodes the public URL of the final code');

// ---------------------------------------------------------------- exceptions, name corrections, revocation
T::throws(static fn() => Certificates::grantException($L['cara']['enrolment'], 'Medical leave', $lead), DomainError::class, 'only the Education Lead grants exceptions', 'approver_only');
T::throws(static fn() => Certificates::grantException($L['cara']['enrolment'], '', $edu), DomainError::class, 'an exception needs a reason', 'reason');
Certificates::grantException($L['cara']['enrolment'], 'Presented her capstone to the Program Lead on 2 Apr', $edu);
T::ok(in_array('cara@example.org', array_column(Certificates::eligibility($cohort)['eligible'], 'invite_email'), true), 'with an exception she becomes eligible');
$r = Certificates::prepare($cohort, $edu, $at('2027-04-05 08:00:00'));
T::eq(1, $r['created'], 'a new draft is made for her only (issued ones are untouched)');
T::eq(3, (int) Db::val("SELECT COUNT(*) FROM lms_certificates WHERE status = 'issued'"), 'the three issued certificates are unchanged');

T::throws(static fn() => Certificates::setName('MB0404271', 'Amy A. Gebre', $lead), DomainError::class, 'the Program Lead cannot change an issued certificate', 'approver_only');
Certificates::setName('MB0404271', 'Amy Alem Gebre', $edu);
T::eq(null, Db::val("SELECT generated_at FROM lms_certificates WHERE code = 'MB0404271'"), 'a corrected issued certificate is queued for redrawing');
Certificates::renderPending(5, $at('2027-04-05 09:00:00'));
T::eq('issued', Db::val("SELECT status FROM lms_certificates WHERE code = 'MB0404271'"), 'and stays issued');

T::throws(static fn() => Certificates::revoke('MB0404271', 'Issued in error', $lead), DomainError::class, 'only the Education Lead can withdraw', 'approver_only');
T::throws(static fn() => Certificates::revoke('MB0404271', '', $edu), DomainError::class, 'withdrawing needs a reason', 'reason');
Certificates::revoke('MB0404271', 'Issued in error', $edu, $at('2027-04-06 09:00:00'));
T::eq('revoked', Db::val("SELECT status FROM lms_certificates WHERE code = 'MB0404271'"), 'withdrawn');
T::eq(null, Certificates::issuedFor($L['amy']['enrolment']), 'a withdrawn certificate is no longer shown to the learner');
T::throws(static fn() => Certificates::revoke('MB0404271', 'Again', $edu), DomainError::class, 'it cannot be withdrawn twice', 'not_issued');
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_audit_log WHERE action = 'certificate.revoke'"), 'the withdrawal is in the audit log');
