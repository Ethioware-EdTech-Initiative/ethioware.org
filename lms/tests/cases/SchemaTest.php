<?php
declare(strict_types=1);

use Lms\Db;
use Lms\Migrator;
use Lms\Tests\SqliteSchema;
use Lms\Tests\T;

T::suite('Schema and migrator');

$sql = (string) file_get_contents(LMS_ROOT . '/db/schema.sql');
$stmts = Migrator::split($sql);
$creates = array_filter($stmts, static fn($s) => stripos($s, 'CREATE TABLE') === 0);
T::eq(56, count($creates), 'schema defines 56 tables');
T::ok(count(array_filter($stmts, static fn($s) => str_contains($s, '--'))) === 0, 'comments are stripped from statements');
T::eq(['a', "'b; c'", 'd'], Migrator::split("a; 'b; c'; -- note; here\nd"), 'splitter respects quotes and comments');

SqliteSchema::install();
$tables = Db::driver() === 'mysql'
    ? Db::run("SHOW TABLES LIKE 'lms\\_%'")->fetchAll(PDO::FETCH_COLUMN)
    : array_column(Db::all("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'lms_%' ORDER BY name"), 'name');
T::eq(56, count($tables), 'all 56 tables created on the test database');
T::ok(in_array('lms_recommendation_requests', $tables, true) && in_array('lms_certificates', $tables, true), 'new tables present');

// foreign keys are enforced in the test database: a progress row for a missing enrolment must fail
T::throws(static fn() => Db::insert('lms_progress', ['enrollment_id' => 999, 'item_id' => 999, 'due_at' => '2027-01-01 00:00:00']), PDOException::class, 'foreign keys are enforced');

// the one-self-service-extension guarantee is a database constraint
Db::exec("INSERT INTO lms_users (id, issuer, subject) VALUES (1, 'i', 's')");
Db::exec("INSERT INTO lms_tracks (id, slug, title, cert_prefix) VALUES (1, 'law', 'Law', 'LB')");
Db::exec("INSERT INTO lms_curriculum_versions (id, label) VALUES (1, 'v')");
Db::exec("INSERT INTO lms_cohorts (id, name, version_id, starts_on) VALUES (1, 'C', 1, '2027-02-08')");
Db::exec("INSERT INTO lms_payments (id, source, learner_name, learner_email, track_slugs, status) VALUES (1, 'manual', 'A', 'a@example.org', 'law', 'verified')");
Db::exec("INSERT INTO lms_enrollments (id, cohort_id, track_id, invite_email, payment_id) VALUES (1, 1, 1, 'a@example.org', 1)");
$ext = ['enrollment_id' => 1, 'scope' => 'week', 'week_no' => 2, 'days_requested' => 5, 'status' => 'approved', 'source' => 'self_service', 'self_service_key' => 1];
Db::insert('lms_extension_requests', $ext);
try {
    Db::insert('lms_extension_requests', $ext);
    T::ok(false, 'a second self-service row for one enrolment is rejected');
} catch (PDOException $e) {
    T::ok(Db::isUniqueViolation($e), 'a second self-service row for one enrolment is rejected');
}
Db::insert('lms_extension_requests', ['enrollment_id' => 1, 'scope' => 'week', 'week_no' => 3, 'days_requested' => 3, 'source' => 'learner_request']);
Db::insert('lms_extension_requests', ['enrollment_id' => 1, 'scope' => 'week', 'week_no' => 4, 'days_requested' => 3, 'source' => 'learner_request']);
T::eq(3, (int) Db::val('SELECT COUNT(*) FROM lms_extension_requests WHERE enrollment_id = 1'), 'ordinary requests are not limited by that key');
