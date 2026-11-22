<?php
declare(strict_types=1);

/**
 * Test runner: php lms/tests/run.php [filter]
 * Fast path runs on in-memory SQLite. CI also runs it on MariaDB: TEST_DB=mysql TEST_MYSQL_HOST=... php lms/tests/run.php
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');
set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
    throw new ErrorException($str, 0, $no, $file, $line);
});

putenv('LMS_CONFIG=/nonexistent');
require dirname(__DIR__) . '/app/bootstrap.php';
require __DIR__ . '/lib/T.php';
require __DIR__ . '/lib/SqliteSchema.php';
require __DIR__ . '/lib/Fixtures.php';

use Lms\Tests\T;

// Anything a test writes (week PDFs, uploads) goes to a throwaway folder, never into the repository's lms/storage.
$store = sys_get_temp_dir() . '/lms-test-storage-' . getmypid();
putenv("LMS_STORAGE=$store");
register_shutdown_function(static fn() => is_dir($store) && \Lms\Tests\Fixtures::removeDir($store));

$filter = $argv[1] ?? '';
$files = glob(__DIR__ . '/cases/*Test.php') ?: [];
sort($files);
foreach ($files as $file) {
    if ($filter !== '' && stripos(basename($file), $filter) === false) {
        continue;
    }
    \Lms\Config::reset();
    require $file;
}
exit(T::summary());
