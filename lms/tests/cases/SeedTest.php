<?php
declare(strict_types=1);

use Lms\Db;
use Lms\DomainError;
use Lms\Seeder;
use Lms\Tests\SqliteSchema;
use Lms\Tests\T;

T::suite('Seeds');

SqliteSchema::install();
$r = Seeder::all();
T::eq(4, $r['curriculum']['tracks'], 'four tracks seeded');
T::eq(4, (int) Db::val('SELECT COUNT(*) FROM lms_tracks'), 'tracks in database');
T::eq(20, $r['faq']['entries'], 'twenty FAQ entries');
T::eq(4, $r['certificates']['templates'], 'four certificate templates');

$versionId = (int) Db::val("SELECT id FROM lms_curriculum_versions WHERE label = '2026-12.1'");
T::ok($versionId > 0, 'curriculum version 2026-12.1 created');
T::eq(null, Db::val('SELECT approved_at FROM lms_curriculum_versions WHERE id = ?', [$versionId]), 'seeding does not approve the curriculum');
T::eq(0, (int) Db::val('SELECT COUNT(*) FROM lms_certificate_templates WHERE is_active = 1'), 'seeding does not activate certificate templates');

// idempotent
$before = (int) Db::val('SELECT COUNT(*) FROM lms_curriculum_items');
Seeder::all();
T::eq($before, (int) Db::val('SELECT COUNT(*) FROM lms_curriculum_items'), 're-seeding does not duplicate items');
T::eq(20, (int) Db::val('SELECT COUNT(*) FROM lms_faq_entries'), 're-seeding does not duplicate FAQ entries');

// the rebalancing rules hold in the stored data
$over = Db::all("
    SELECT t.slug, i.week_no, SUM(i.est_minutes) AS m
    FROM lms_curriculum_items i JOIN lms_tracks t ON t.id = i.track_id
    WHERE i.tier = 'core' GROUP BY t.slug, i.week_no HAVING SUM(i.est_minutes) > 480");
T::eq(0, count($over), 'no track-week has more than 8 core Khan hours');
$wk6 = (int) Db::val("SELECT COUNT(*) FROM lms_curriculum_items WHERE week_no = 6 AND tier = 'core'");
T::eq(0, $wk6, 'Week 6 carries no core items in any track');
T::eq(4, (int) Db::val('SELECT COUNT(*) FROM lms_week_themes WHERE week_no = 6 AND is_catch_up = 1'), 'Week 6 is a catch-up week in all four tracks');
T::eq(4, (int) Db::val('SELECT COUNT(*) FROM lms_week_themes WHERE week_no = 7 AND is_capstone = 1'), 'Week 7 is the capstone in all four tracks');
$med3 = (int) Db::val("SELECT SUM(i.est_minutes) FROM lms_curriculum_items i JOIN lms_tracks t ON t.id = i.track_id WHERE t.slug = 'medicine' AND i.week_no = 3 AND i.tier = 'core'");
T::eq(330, $med3, 'Medicine Week 3 is 5.5 core hours (was about 10)');
T::eq(0, (int) Db::val("SELECT COUNT(*) FROM lms_curriculum_items WHERE ka_assign_mode = 'unit_mission' AND subject = 'Intro to CS - Python'"), 'Python is never a unit mission (Khan disables them)');
T::ok((int) Db::val("SELECT COUNT(*) FROM lms_curriculum_items WHERE lessons_json IS NOT NULL AND subject = 'Intro to CS - Python'") >= 1, 'Python items carry their lesson list');
T::eq(0, (int) Db::val("SELECT COUNT(*) FROM lms_curriculum_items WHERE counts_toward = 'ka' AND tier = 'stretch'"), 'stretch items never count toward the Khan score');

// FAQ placements all reference real slots used by the UI
$slots = [];
foreach (Db::all('SELECT placements FROM lms_faq_entries') as $row) {
    foreach (explode(',', $row['placements']) as $p) {
        $slots[explode(':', $p)[0]] = true;
    }
}
T::ok(isset($slots['extension.self_service_confirm'], $slots['certificate.card'], $slots['progress.rec_letter']), 'new placements are present');

// certificate wording fixes
$tpl = Db::all('SELECT t.slug, c.body_en, c.body_fr FROM lms_certificate_templates c JOIN lms_tracks t ON t.id = c.track_id');
$all = implode("\n", array_map(static fn($r) => $r['body_en'] . "\n" . $r['body_fr'], $tpl));
T::ok(!str_contains($all, 'anecdotal'), 'certificate text no longer says "anecdotal training"');
T::ok(!str_contains($all, 'Physics'), 'certificate text no longer mentions AP Physics');
T::ok(!str_contains($all, 'US. Government'), 'Law typo fixed');
T::ok(preg_match('/\bil\b/u', implode("\n", array_column($tpl, 'body_fr'))) === 0, 'French text has no masculine "il"');
T::ok(!str_contains(implode("\n", array_column($tpl, 'body_fr')), 'le titulaire'), 'French text has no masculine "le titulaire"');
T::ok(!preg_match('/seven-week|sept semaines/', $all), 'week count is a token, not typed');
T::ok(substr_count($all, '{{weeks_en}}') === 4 && substr_count($all, '{{weeks_fr}}') === 4, 'week-count tokens in every paragraph');

// a version used by a cohort is frozen
Db::exec("INSERT INTO lms_cohorts (name, version_id, starts_on) VALUES ('Feb 2027 Cohort', ?, '2027-02-08')", [$versionId]);
T::throws(static fn() => Seeder::all(), DomainError::class, 'a curriculum version used by a cohort cannot be re-seeded', 'version_in_use');

// approval path
SqliteSchema::install();
Seeder::all(true);
T::ok(Db::val('SELECT approved_at FROM lms_curriculum_versions WHERE label = ?', ['2026-12.1']) !== null, '--approve approves the curriculum');
T::eq(4, (int) Db::val('SELECT COUNT(*) FROM lms_certificate_templates WHERE is_active = 1'), '--approve activates the templates');
