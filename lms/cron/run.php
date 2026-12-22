<?php
declare(strict_types=1);

/**
 * Command line entry point (cPanel cron and manual use). Never reachable from the web: it refuses to run under a web SAPI.
 *
 *   php cron/run.php migrate                 apply db/schema.sql and db/migrations/*.sql
 *   php cron/run.php seed [--approve]        load curriculum, FAQ and certificate templates (approval is a separate, deliberate step)
 *   php cron/run.php run                     run the due jobs: weeks, reminders, email, certificates, clean-up (cron: every 5 minutes)
 *   php cron/run.php check                   check this server has what the LMS needs
 *   php cron/run.php mail-test EMAIL         send one test message now
 *   php cron/run.php vapid                   print a key pair for browser notifications
 *   php cron/run.php grant-role EMAIL ROLE   give a staff account a role (they must have tried to sign in once)
 *   php cron/run.php status                  show database, migrations and job state
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = getenv('LMS_APP_ROOT') ?: dirname(__DIR__);
require $root . '/app/bootstrap.php';

use Lms\Audit;
use Lms\Catchups;
use Lms\Certificates;
use Lms\Config;
use Lms\Db;
use Lms\Engagement;
use Lms\Mailer;
use Lms\Migrator;
use Lms\Outbox;
use Lms\Preflight;
use Lms\Push;
use Lms\ReleaseWeeks;
use Lms\Reminders;
use Lms\Seeder;
use Lms\StaffTasks;

$cmd = $argv[1] ?? 'help';

/** Runs one job at most once per run key; failures are recorded and do not stop the other jobs. */
function job(string $name, string $key, callable $fn): void
{
    if (Db::insertIgnore('lms_job_runs', ['job' => $name, 'run_key' => $key, 'started_at' => Db::now()]) === false) {
        return; // already ran for this key
    }
    try {
        $out = $fn();
        Db::exec('UPDATE lms_job_runs SET finished_at = ?, result = ? WHERE job = ? AND run_key = ?', [Db::now(), mb_substr(json_encode($out) ?: '', 0, 200), $name, $key]);
        echo "$name: " . json_encode($out) . "\n";
    } catch (Throwable $e) {
        Db::exec('UPDATE lms_job_runs SET finished_at = ?, result = ? WHERE job = ? AND run_key = ?', [Db::now(), 'ERROR ' . mb_substr($e->getMessage(), 0, 190), $name, $key]);
        fwrite(STDERR, "$name failed: {$e->getMessage()}\n");
    }
}

switch ($cmd) {
    case 'migrate':
        foreach (Migrator::apply() as $line) {
            echo $line, "\n";
        }
        break;

    case 'seed':
        $result = Seeder::all(in_array('--approve', $argv, true));
        echo json_encode($result, JSON_PRETTY_PRINT), "\n";
        break;

    case 'run':
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        // Release is idempotent and cheap, so it runs on every call under a per-minute key (a missed run is caught up by the next).
        job('release_weeks', $now->format('Y-m-d H:i'), static fn() => ReleaseWeeks::run($now));
        job('staff_tasks', $now->format('Y-m-d H'), static fn() => ['created' => StaffTasks::generate($now)]);
        // Catch-ups: poll closing, reminders (24 h and 1 h), after-session tasks. Deduplicated inside, so a per-minute key is safe.
        if (Config::feature('catchups')) {
            job('catchups', $now->format('Y-m-d H:i'), static fn() => Catchups::cronTick($now));
        }
        // Certificates approved by the Education Lead are drawn in small batches so no single request runs long.
        if (Config::feature('certificates')) {
            job('certificates', $now->format('Y-m-d H:i'), static fn() => Certificates::renderPending(10, $now));
        }
        // Timed messages follow the Addis Ababa clock.
        $eat = $now->setTimezone(new DateTimeZone('Africa/Addis_Ababa'));
        $day = $eat->format('Y-m-d');
        $hour = (int) $eat->format('G');
        if ($hour >= 8 && $eat->format('N') === '5') {
            job('due_soon', $day, static fn() => Reminders::dueSoon($now));
        }
        if ($hour >= 7) {
            job('staff_summary', $day, static fn() => Reminders::staffSummary($now));
            job('inactive_flags', $day, static fn() => ['created' => Engagement::flag($now)]);
        }
        if ($hour >= 18) {
            job('digest', $day, static fn() => Reminders::digest($now));
        }
        if ($hour >= 2) {
            job('cleanup', $day, static fn() => Reminders::cleanup($now));
        }
        job('review_requests', $now->format('Y-m-d H'), static fn() => Reminders::reviewRequests($now));
        // Last, so that everything queued above leaves in the same run.
        job('send_email', $now->format('Y-m-d H:i'), static fn() => Outbox::send($now));
        job('push', $now->format('Y-m-d H:i'), static fn() => Push::run());
        break;

    case 'check':
        $bad = 0;
        foreach (Preflight::run() as [$level, $label, $detail]) {
            echo str_pad($level, 5), $label, $detail !== '' ? ": $detail" : '', "\n";
            $bad += $level === 'FAIL' ? 1 : 0;
        }
        exit($bad ? 1 : 0);

    case 'mail-test':
        $to = trim($argv[2] ?? '');
        if ($to === '' || !Mailer::configured()) {
            fwrite(STDERR, "Usage: php cron/run.php mail-test EMAIL (and set the LMS_SMTP_* values in config.php first)\n");
            exit(2);
        }
        try {
            Mailer::send(['to' => $to, 'subject' => 'Ethioware Learning test message', 'text' => 'If you can read this, the LMS can send email.', 'html' => '<p>If you can read this, the LMS can send email.</p>']);
            echo "Sent with transport: ", Mailer::mode(), "\n";
        } catch (Throwable $e) {
            fwrite(STDERR, 'Not sent: ' . $e->getMessage() . "\n");
            exit(1);
        }
        break;

    case 'vapid':
        $k = Push::generateKeys();
        echo "define('LMS_VAPID_PUBLIC_KEY', '{$k['public']}');\ndefine('LMS_VAPID_PRIVATE_KEY', '{$k['private']}');\n";
        break;

    case 'grant-role':
        $email = strtolower(trim($argv[2] ?? ''));
        $role = $argv[3] ?? '';
        if (!in_array($role, ['program_lead', 'education_lead', 'operations', 'admin'], true) || $email === '') {
            fwrite(STDERR, "Usage: php cron/run.php grant-role EMAIL program_lead|education_lead|operations|admin\n");
            exit(2);
        }
        $u = Db::one("SELECT id FROM lms_users WHERE email = ? AND kind = 'staff'", [$email]);
        if ($u === null) {
            fwrite(STDERR, "No staff account with that email has signed in yet. Ask them to open /staff/signin once, then run this again.\n");
            exit(1);
        }
        Db::insertIgnore('lms_staff_roles', ['user_id' => (int) $u['id'], 'role' => $role, 'granted_at' => Db::now()]);
        Audit::log(null, 'staff.grant_role', 'user', (int) $u['id'], ['role' => $role]);
        echo "Granted $role to $email\n";
        break;

    case 'status':
        echo 'Database driver: ', Db::driver(), "\n";
        foreach (Db::all('SELECT name, applied_at FROM lms_migrations ORDER BY name') as $m) {
            echo 'migration ', $m['name'], ' ', $m['applied_at'], "\n";
        }
        foreach (Db::all('SELECT job, run_key, finished_at, result FROM lms_job_runs ORDER BY started_at DESC LIMIT 5') as $j) {
            echo 'job ', $j['job'], ' ', $j['run_key'], ' ', $j['result'], "\n";
        }
        $m = Outbox::health();
        echo "email (" . Mailer::mode() . "): {$m['waiting']} waiting, {$m['failed']} failed\n";
        break;

    default:
        echo "Commands: migrate | seed [--approve] | run | check | mail-test EMAIL | vapid | grant-role EMAIL ROLE | status\n";
        exit($cmd === 'help' ? 0 : 2);
}
