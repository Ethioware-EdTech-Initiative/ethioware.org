<?php
declare(strict_types=1);

/**
 * Application bootstrap. Loaded by public/index.php, cron/run.php and the tests.
 * No Composer on the host: a tiny autoloader maps Lms\Foo to app/{lib,controllers,jobs}/Foo.php.
 */

define('LMS_ROOT', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    if (strpos($class, 'Lms\\') !== 0) {
        return;
    }
    $rel = str_replace('\\', '/', substr($class, 4));
    foreach (['lib', 'controllers', 'jobs'] as $dir) {
        $file = LMS_ROOT . "/app/$dir/$rel.php";
        if (is_file($file)) {
            require $file;
            return;
        }
    }
});

require_once LMS_ROOT . '/app/lib/functions.php';

// Server config (never in Git). LMS_CONFIG overrides the path, used by tests and CI.
$lmsConfig = getenv('LMS_CONFIG') ?: LMS_ROOT . '/config.php';
if (is_file($lmsConfig)) {
    require_once $lmsConfig;
}

date_default_timezone_set('UTC'); // everything is stored and computed in UTC; Lms\Time renders Africa/Addis_Ababa
mb_internal_encoding('UTF-8');
