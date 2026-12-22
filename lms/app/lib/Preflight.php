<?php
declare(strict_types=1);

namespace Lms;

/** `php cron/run.php check`: what the server and config.php still lack. Prints no secret values. */
final class Preflight
{
    /** @return array<int,array{0:string,1:string,2:string}> [OK|WARN|FAIL, label, detail] */
    public static function run(): array
    {
        $out = [];
        $add = static function (bool $ok, string $label, string $detail = '', string $else = 'FAIL') use (&$out): void {
            $out[] = [$ok ? 'OK' : $else, $label, $ok ? '' : $detail];
        };
        $add(PHP_VERSION_ID >= 80100, 'PHP ' . PHP_VERSION, 'PHP 8.1 or newer is required');
        foreach (['pdo_mysql', 'mbstring', 'openssl', 'json', 'gd', 'fileinfo', 'curl'] as $ext) {
            $add(extension_loaded($ext), "extension $ext", 'enable it in cPanel, Select PHP Version');
        }
        $gd = function_exists('gd_info') ? gd_info() : [];
        $add(!empty($gd['FreeType Support']), 'gd FreeType support', 'needed to draw certificates');
        $add(!empty($gd['WebP Support']), 'gd WebP support', 'needed for WebP artwork', 'WARN');
        $size = static function (string $v): int {
            $n = (int) $v;
            return $n * match (strtoupper(substr(trim($v), -1))) { 'G' => 1 << 30, 'M' => 1 << 20, 'K' => 1 << 10, default => 1 };
        };
        foreach (['upload_max_filesize', 'post_max_size'] as $ini) {
            $add($size((string) ini_get($ini)) >= 8 * (1 << 20), "$ini " . ini_get($ini) . ' (command line)', 'set at least 8M for the web PHP', 'WARN');
        }
        $add(Config::string('LMS_BASE_URL') !== '', 'LMS_BASE_URL', 'not set in config.php');
        $add(Config::isLocal() || str_starts_with(Config::baseUrl(), 'https://'), 'LMS_BASE_URL uses https', 'sign-in cookies need https');
        $add(strlen(Config::string('LMS_APP_SECRET')) >= 32, 'LMS_APP_SECRET', 'set 64 random characters');
        $storage = Config::string('LMS_STORAGE');
        $add($storage !== '' && is_dir($storage) && is_writable($storage), 'LMS_STORAGE folder', 'create it outside every document root, writable by PHP');
        if ($storage !== '' && is_dir($storage)) {
            $add((fileperms($storage) & 0077) === 0, 'LMS_STORAGE is private (mode 0700)', 'run chmod 700 on it', 'WARN');
        }
        $add(Clerk::instance('learner') !== null, 'learner sign-in keys (LMS_CLERK_*)', 'publishable key missing or malformed');
        $add(Clerk::instance('staff') !== null, 'staff sign-in keys (LMS_STAFF_CLERK_*)', 'publishable key missing or malformed');
        $add(Config::string('LMS_CLERK_SECRET_KEY') !== '' && Config::string('LMS_STAFF_CLERK_SECRET_KEY') !== '', 'Clerk secret keys', 'needed to read the signed-in email address');
        $add(Mailer::mode() !== 'off' && Mailer::mode() !== 'log', 'email transport (' . Mailer::mode() . ')', 'set LMS_SMTP_HOST, LMS_SMTP_USER and LMS_SMTP_PASS');
        try {
            Db::val('SELECT COUNT(*) FROM lms_tracks');
            $add(true, 'database and schema');
            $add((int) Db::val('SELECT COUNT(*) FROM lms_tracks') > 0, 'curriculum loaded', 'run: php cron/run.php seed', 'WARN');
            $add(Db::val('SELECT 1 FROM lms_curriculum_versions WHERE approved_at IS NOT NULL LIMIT 1') !== null, 'curriculum approved', 'approve it at /staff/curriculum', 'WARN');
            $add(Db::val("SELECT 1 FROM lms_staff_roles WHERE role = 'admin' LIMIT 1") !== null, 'an admin account', 'run: php cron/run.php grant-role EMAIL admin', 'WARN');
            $last = Db::val('SELECT MAX(started_at) FROM lms_job_runs');
            $add($last !== null && strtotime($last . ' UTC') > time() - 900, 'cron ran in the last 15 minutes', 'add the cron job', 'WARN');
        } catch (\Throwable $e) {
            $add(false, 'database and schema', 'cannot connect or not migrated (php cron/run.php migrate)');
        }
        return $out;
    }
}
