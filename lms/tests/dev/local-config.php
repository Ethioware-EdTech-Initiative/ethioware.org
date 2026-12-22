<?php
// LOCAL TESTING ONLY (never deployed: tests/ stays in the repository). SQLite, synthetic people, no real email.
// Not named config.php on purpose: the repository ignores and rejects files of that name.
//   export LMS_CONFIG="$PWD/tests/dev/local-config.php" LMS_DEV_DIR=/tmp/lms-dev
//   php tests/dev/setup.php && php -S 127.0.0.1:8080 -t public tests/dev/router.php
$dev = getenv('LMS_DEV_DIR') ?: sys_get_temp_dir() . '/lms-dev';
if (!is_dir("$dev/storage")) {
    mkdir("$dev/storage", 0700, true);
}
define('LMS_ENV', 'local');
define('LMS_BASE_URL', 'http://127.0.0.1:' . (getenv('LMS_DEV_PORT') ?: '8080'));
define('LMS_APP_SECRET', str_repeat('local-dev-only-', 4));
define('LMS_STORAGE', "$dev/storage");
define('LMS_MAIL_TRANSPORT', getenv('LMS_DEV_SMTP_PORT') ? 'smtp' : 'log');
define('LMS_SMTP_HOST', '127.0.0.1');
define('LMS_SMTP_PORT', (int) (getenv('LMS_DEV_SMTP_PORT') ?: 2525));
define('LMS_SMTP_SECURE', 'none');
define('LMS_MAIL_FROM', 'learn@example.org');

$pdo = new PDO("sqlite:$dev/lms.sqlite");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA journal_mode = WAL');
$pdo->exec('PRAGMA busy_timeout = 5000');
\Lms\Db::use($pdo);
