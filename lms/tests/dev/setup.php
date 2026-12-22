<?php
declare(strict_types=1);

// Builds a fresh local database with synthetic data. LOCAL TESTING ONLY. See tests/dev/local-config.php.
if (PHP_SAPI !== 'cli') {
    exit;
}
$dev = getenv('LMS_DEV_DIR') ?: sys_get_temp_dir() . '/lms-dev';
foreach (['lms.sqlite', 'lms.sqlite-wal', 'lms.sqlite-shm'] as $f) {
    if (is_file("$dev/$f")) {
        unlink("$dev/$f");
    }
}
require dirname(__DIR__, 2) . '/app/bootstrap.php';
require dirname(__DIR__) . '/lib/SqliteSchema.php';
require dirname(__DIR__) . '/lib/Fixtures.php';

use Lms\Config;
use Lms\Db;
use Lms\ReleaseWeeks;
use Lms\Seeder;
use Lms\Tests\Fixtures;
use Lms\Tests\SqliteSchema;

if (!Config::isLocal() || Db::driver() !== 'sqlite') {
    fwrite(STDERR, "Refusing to run: set LMS_CONFIG to tests/dev/local-config.php first.\n");
    exit(1);
}
foreach (SqliteSchema::convert((string) file_get_contents(LMS_ROOT . '/db/schema.sql')) as $sql) {
    Db::pdo()->exec($sql);
}
Db::exec('CREATE TABLE IF NOT EXISTS lms_migrations (name VARCHAR(120) PRIMARY KEY, applied_at DATETIME NOT NULL)');
Seeder::all(true);
$v = (int) Db::val('SELECT id FROM lms_curriculum_versions ORDER BY id DESC LIMIT 1');
$monday = new DateTimeImmutable('monday this week', new DateTimeZone('UTC'));
$tracks = ['software', 'medicine', 'engineering', 'law'];
$cohort = Fixtures::cohort($v, $tracks, $monday->modify('-14 days')->format('Y-m-d'), 'Local Test Cohort');
Lms\Cohorts::create('Next Test Cohort', $v, $monday->modify('+70 days')->format('Y-m-d'), $tracks);

$people = [];
foreach ([['amy', 'Amy Test', 'medicine'], ['ben', 'Ben Test', 'software'], ['sara', 'Sara Test', 'engineering'], ['omar', 'Omar Test', 'law']] as [$s, $name, $track]) {
    $l = Fixtures::learner($cohort, $track, "$s@example.org", $s);
    Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', [$name, $l['user']]);
    $people[$s] = $l;
}
Db::exec('UPDATE lms_enrollments SET onboarding_done_at = ?, ka_joined_at = ?, ka_display_name = ? WHERE id <> ?', [Db::now(), Db::now(), 'Test', $people['omar']['enrolment']]);
Db::exec("UPDATE lms_users SET full_name = 'Test Staff' WHERE subject = 'staff-fixture'");
foreach ([['lead', 'Lead Test', ['program_lead']], ['edu', 'Educator Test', ['education_lead']], ['admin', 'Admin Test', ['admin', 'operations']]] as [$s, $name, $roles]) {
    $id = Fixtures::user($s, "$s@example.org", 'staff');
    Db::exec('UPDATE lms_users SET full_name = ? WHERE id = ?', [$name, $id]);
    foreach ($roles as $role) {
        Db::insert('lms_staff_roles', ['user_id' => $id, 'role' => $role, 'granted_at' => Db::now()]);
    }
    $people[$s] = ['user' => $id];
}
// A cohort in its last week, for the capstone, score and certificate screens.
$grad = Fixtures::cohort($v, ['medicine'], $monday->modify('-49 days')->format('Y-m-d'), 'Graduating Test Cohort');
$gia = Fixtures::learner($grad, 'medicine', 'gia@example.org', 'gia');
Db::exec("UPDATE lms_users SET full_name = 'Gia Test' WHERE id = ?", [$gia['user']]);
Db::exec('UPDATE lms_enrollments SET onboarding_done_at = ?, ka_joined_at = ?, ka_display_name = ? WHERE id = ?', [Db::now(), Db::now(), 'Gia', $gia['enrolment']]);
ReleaseWeeks::run();
echo "Cohort $cohort ready. Sign in at /_dev/login?as=amy (or ben, sara, omar, lead, edu, admin).\n";
