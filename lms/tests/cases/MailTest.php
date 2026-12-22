<?php
declare(strict_types=1);

use Lms\Catchups;
use Lms\Chat;
use Lms\Config;
use Lms\Db;
use Lms\Mailer;
use Lms\Notify;
use Lms\Outbox;
use Lms\ReleaseWeeks;
use Lms\Reminders;
use Lms\Storage;
use Lms\Tests\Fixtures;
use Lms\Tests\T;

T::suite('Outgoing email, reminders and clean-up');

$utc = new DateTimeZone('UTC');
$at = static fn(string $s) => new DateTimeImmutable($s, $utc);
$tmp = sys_get_temp_dir() . '/lms-mail-test-' . bin2hex(random_bytes(4));
Config::set('LMS_ENV', 'local');
Config::set('LMS_STORAGE', $tmp);
Config::set('LMS_MAIL_FROM', 'learn@example.org');
$v = Fixtures::database();
$cohort = Fixtures::cohort($v);
$l = Fixtures::learner($cohort, 'medicine', 'mail@example.org', 'mail');

T::ok(Db::val("SELECT body_text FROM lms_email_outbox WHERE dedupe_key LIKE 'invite-%'") !== null, 'enrolling queues an invitation');
T::ok(str_contains((string) Db::val("SELECT body_text FROM lms_email_outbox WHERE dedupe_key LIKE 'invite-%'"), '/signin'), 'the invitation says where to sign in');
T::eq('Test mail', Db::val('SELECT full_name FROM lms_users WHERE id = ?', [$l['user']]), 'user keeps an existing name');

T::eq('email not configured', Outbox::send()['state'] ?? '', 'nothing is lost when email is not configured');

$sent = [];
Mailer::useTransport(static function (string $from, string $to, string $raw) use (&$sent): void {
    $sent[] = [$from, $to, $raw];
});
$now = new DateTimeImmutable('now', $utc);
$r = Outbox::send($now);
T::ok($r['sent'] >= 1 && count($sent) === $r['sent'], 'queued messages are sent');
T::eq(0, Outbox::send($now)['sent'], 'a second run sends nothing twice');
T::ok(str_contains($sent[0][2], "From: Ethioware Learning <learn@example.org>\r\n"), 'From header');
T::ok(str_contains($sent[0][2], 'multipart/alternative'), 'text and HTML parts');
T::throws(static fn() => Mailer::build(['to' => "a@b.co\r\nBcc: x@y.co", 'subject' => 's', 'text' => 't', 'html' => 'h']), InvalidArgumentException::class, 'header injection through the address is refused');
$raw = Mailer::build(['to' => 'a@b.co', 'subject' => "Hi\r\nBcc: x@y.co", 'text' => 't', 'html' => 'h']);
T::ok(!preg_match('/^Bcc:/mi', $raw), 'a newline in the subject cannot add a header');

// attachments and calendar invites
Storage::put('certificates', 'MB1.pdf', '%PDF-1.4 test');
Notify::user($l['user'], 'certificate', 'Your certificate', 'Attached.', '/certificate', 'att-1', true, ['attachments' => [['sub' => 'certificates', 'name' => 'MB1.pdf', 'as' => 'certificate.pdf', 'type' => 'application/pdf']], 'ics' => "BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n"]);
$sent = [];
Outbox::send($now->modify('+1 minute'));
T::ok(isset($sent[0]) && str_contains($sent[0][2], 'filename="certificate.pdf"') && str_contains($sent[0][2], base64_encode('%PDF-1.4 test')), 'attachment is included');
T::ok(str_contains($sent[0][2], 'filename="invite.ics"') && str_contains($sent[0][2], 'text/calendar'), 'calendar invite is included');

// retry with back-off, then give up
Mailer::useTransport(static function (): void {
    throw new RuntimeException('421 try later');
});
Notify::email('retry@example.org', 'Retry', 'x', '', 'retry-1');
$t = $now->modify('+2 minutes');
T::eq(1, Outbox::send($t)['failed'], 'a failure is counted');
T::eq(0, Outbox::send($t->modify('+1 minute'))['failed'], 'it waits before trying again');
for ($i = 0; $i < 8; $i++) {
    $t = $t->modify('+13 hours');
    Outbox::send($t);
}
T::eq(Outbox::MAX_ATTEMPTS, (int) Db::val("SELECT attempts FROM lms_email_outbox WHERE dedupe_key = 'retry-1'"), 'it stops after the maximum number of attempts');
T::eq(1, Outbox::health()['failed'], 'failed mail is visible to staff');

// stale messages are dropped, not flooded out when email is first switched on
Notify::email('old@example.org', 'Old', 'x', '', 'old-1');
$sent = [];
Mailer::useTransport(static function (string $f, string $to, string $raw) use (&$sent): void {
    $sent[] = $to;
});
Outbox::send($now->modify('+9 days'));
T::ok(!in_array('old@example.org', $sent, true), 'a week-old message is not sent');

Config::set('LMS_MAIL_HOURLY_CAP', 2);
foreach (range(1, 5) as $i) {
    Notify::email("cap$i@example.org", 'Cap', 'x', '', "cap-$i");
}
$later = new DateTimeImmutable('now', $utc);
Db::exec('UPDATE lms_email_outbox SET sent_at = ? WHERE sent_at IS NOT NULL', ['2020-01-01 00:00:00']);
T::eq(2, Outbox::send($later->modify('+1 second'))['sent'], 'the hourly cap of the host is respected');
Config::set('LMS_MAIL_HOURLY_CAP', 200);

// log transport
Mailer::useTransport(null);
Config::set('LMS_MAIL_TRANSPORT', 'log');
Outbox::send($later->modify('+2 seconds'));
T::ok(count(glob("$tmp/mail/*.eml") ?: []) >= 3, 'the log transport writes .eml files');
Config::set('LMS_MAIL_TRANSPORT', '');

// Friday reminder, digest, retention
ReleaseWeeks::run($at('2027-02-08 00:00:00'));
$friday = $at('2027-02-12 06:00:00');
$res = Reminders::dueSoon($friday);
T::eq(1, $res['reminded'], 'unfinished week is reminded on Friday');
Reminders::dueSoon($friday);
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_email_outbox WHERE dedupe_key LIKE 'due-%'"), 'only one reminder email a day');

Notify::user($l['user'], 'mention', 'Someone mentioned you', 'hi', '/chat', 'm-1', false);
T::eq(0, (int) Db::val("SELECT COUNT(*) FROM lms_email_outbox WHERE dedupe_key = 'm-1'"), 'a mention is not emailed straight away on the daily setting');
Db::exec('UPDATE lms_notifications SET read_at = ? WHERE emailed_at IS NOT NULL', [Db::now()]);
T::eq(1, Reminders::digest(new DateTimeImmutable('now', $utc))['digests'], 'it arrives in the daily digest');
T::eq(0, Reminders::digest(new DateTimeImmutable('now', $utc))['digests'], 'and only once');
Db::exec("UPDATE lms_users SET email_digest = 'instant' WHERE id = ?", [$l['user']]);
Notify::user($l['user'], 'mention', 'Mentioned again', 'hi', '/chat', 'm-2', false);
T::eq(1, (int) Db::val("SELECT COUNT(*) FROM lms_email_outbox WHERE dedupe_key = 'm-2'"), 'instant setting emails a mention');

Chat::ensureChannels($cohort);
$general = (int) Db::val("SELECT id FROM lms_channels WHERE cohort_id = ? AND kind = 'general'", [$cohort]);
Chat::post($l['user'], $general, 'hello');
T::eq(0, Reminders::cleanup(new DateTimeImmutable('now', $utc))['chat_messages'], 'chat of a running cohort is kept');
Db::exec("UPDATE lms_cohorts SET closed_at = '2027-04-01 00:00:00' WHERE id = ?", [$cohort]);
T::eq(0, Reminders::cleanup($at('2027-05-01 00:00:00'))['chat_messages'], 'chat is kept for 90 days after closing');
T::eq(1, Reminders::cleanup($at('2027-07-15 00:00:00'))['chat_messages'], 'and deleted after that');

Mailer::useTransport(null);
exec('rm -rf ' . escapeshellarg($tmp));
Config::reset();
