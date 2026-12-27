<?php
declare(strict_types=1);

namespace Lms\Tests;

use Lms\Cohorts;
use Lms\Db;
use Lms\Seeder;

/** Synthetic data builders for tests. No real learner data, ever. */
final class Fixtures
{
    /** Fresh in-memory database with the schema and approved seeds. @return int curriculum version id */
    public static function database(): int
    {
        SqliteSchema::install();
        Seeder::all(true);
        return (int) Db::val("SELECT id FROM lms_curriculum_versions WHERE label = '2026-12.1'");
    }

    /** Deletes a temporary folder made by a test. */
    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir) || !str_starts_with($dir, sys_get_temp_dir() . '/lms-')) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }

    public static function user(string $subject, string $email = '', string $kind = 'learner'): int
    {
        return Db::insert('lms_users', [
            'issuer' => 'https://clerk.test', 'subject' => $subject, 'kind' => $kind,
            'email' => $email, 'full_name' => 'Test ' . $subject, 'created_at' => Db::now(),
        ]);
    }

    /** A running cohort that started on Monday 8 Feb 2027 with the given tracks. @param string[] $tracks */
    public static function cohort(int $versionId, array $tracks = ['medicine'], string $start = '2027-02-08', string $name = 'Feb 2027 Cohort'): int
    {
        $id = Cohorts::create($name, $versionId, $start, $tracks);
        Cohorts::setStatus($id, 'enrolling');
        Cohorts::setStatus($id, 'running');
        return $id;
    }

    /** Verified payment + enrolment + a signed-in learner linked to it. @return array{user:int,enrolment:int} */
    public static function learner(int $cohortId, string $track, string $email, string $subject): array
    {
        $staff = (int) (Db::val("SELECT id FROM lms_users WHERE subject = 'staff-fixture'") ?: self::user('staff-fixture', 'staff@example.org', 'staff'));
        $pay = Cohorts::recordPayment('Test ' . $subject, $email, [$track]);
        Cohorts::verifyPayment($pay, $staff);
        $enrol = Cohorts::enrol($cohortId, $track, $pay);
        $user = self::user($subject, $email);
        Cohorts::claimInvitations($user, $email);
        return ['user' => $user, 'enrolment' => $enrol];
    }
}
