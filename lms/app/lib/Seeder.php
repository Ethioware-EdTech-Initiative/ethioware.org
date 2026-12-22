<?php
declare(strict_types=1);

namespace Lms;

/**
 * Loads db/seed/*.json into the database. Idempotent.
 *  - A curriculum version that a cohort already uses is frozen: re-seeding it is refused (a running cohort is pinned).
 *  - Nothing is approved by seeding. The Education Lead approves a curriculum version and each certificate template
 *    (or an operator passes --approve on a staging database).
 */
final class Seeder
{
    private const BUCKETS = ['deadlines', 'khan_academy', 'assessment', 'capstone_graduation', 'access', 'learning'];

    /** @return array<string,mixed> counts */
    public static function all(bool $approve = false, ?string $seedDir = null): array
    {
        $dir = $seedDir ?? LMS_ROOT . '/db/seed';
        return [
            'curriculum' => self::curriculum(self::read($dir . '/curriculum.json'), $approve),
            'faq' => self::faq(self::read($dir . '/faq.json')),
            'certificates' => self::certificateTemplates(self::read($dir . '/certificate_templates.json'), $approve),
        ];
    }

    /** @return array<string,mixed> */
    private static function read(string $file): array
    {
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            throw new \RuntimeException("Seed file is not valid JSON: $file");
        }
        return $data;
    }

    /** @param array<string,mixed> $c @return array{version:int,tracks:int,items:int} */
    public static function curriculum(array $c, bool $approve = false): array
    {
        $label = (string) $c['version'];
        $existing = Db::one('SELECT id FROM lms_curriculum_versions WHERE label = ?', [$label]);
        if ($existing !== null && (int) Db::val('SELECT COUNT(*) FROM lms_cohorts WHERE version_id = ?', [$existing['id']]) > 0) {
            throw new DomainError('version_in_use', "Curriculum version $label is used by a cohort and cannot be re-seeded. Bump the version label.");
        }

        return Db::tx(static function () use ($c, $label, $existing, $approve): array {
            if ($existing === null) {
                $versionId = Db::insert('lms_curriculum_versions', [
                    'label' => $label,
                    'notes' => substr((string) ($c['_about'] ?? ''), 0, 5000),
                ]);
            } else {
                $versionId = (int) $existing['id'];
                // Expert sessions and quizzes are placed by staff inside the LMS, not by the seed file: keep them.
                Db::exec("DELETE FROM lms_curriculum_items WHERE version_id = ? AND kind NOT IN ('expert_video','quiz')", [$versionId]);
                Db::exec('DELETE FROM lms_week_themes WHERE version_id = ?', [$versionId]);
            }
            if ($approve) {
                Db::exec('UPDATE lms_curriculum_versions SET approved_at = ? WHERE id = ? AND approved_at IS NULL', [Db::now(), $versionId]);
            }

            $items = 0;
            foreach ($c['tracks'] as $order => $t) {
                Db::upsert('lms_tracks', [
                    'slug' => $t['key'], 'title' => $t['title'], 'focus' => $t['focus'] ?? '',
                    'cert_prefix' => $t['cert_prefix'], 'is_published' => 1, 'sort_order' => $order,
                ], ['slug']);
                $trackId = (int) Db::val('SELECT id FROM lms_tracks WHERE slug = ?', [$t['key']]);
                foreach ($t['weeks'] as $w) {
                    $items += self::week($c, $versionId, $trackId, $w);
                }
            }
            return ['version' => $versionId, 'tracks' => count($c['tracks']), 'items' => $items];
        });
    }

    /** @param array<string,mixed> $c @param array<string,mixed> $w */
    private static function week(array $c, int $versionId, int $trackId, array $w): int
    {
        $weekNo = (int) $w['week'];
        $isFoundation = isset($w['ref']);
        $theme = $isFoundation ? (string) $c['shared_foundation']['title'] : (string) $w['theme'];
        Db::insert('lms_week_themes', [
            'version_id' => $versionId, 'track_id' => $trackId, 'week_no' => $weekNo, 'theme' => $theme,
            'is_catch_up' => empty($w['catch_up']) ? 0 : 1,
            'is_capstone' => empty($w['capstone']) ? 0 : 1,
            'load_warning' => substr((string) ($w['load_warning'] ?? ''), 0, 255),
        ]);

        $base = ['version_id' => $versionId, 'track_id' => $trackId, 'week_no' => $weekNo];
        $n = 0;
        if ($isFoundation) {
            $f = $c['shared_foundation'];
            Db::insert('lms_curriculum_items', $base + [
                'kind' => 'ka_unit', 'title' => 'Online data security', 'subject' => 'Internet safety',
                'ka_path' => $f['ka_unit_path'], 'ka_assign_mode' => 'unit_mission',
                'lessons_json' => json_encode(array_column($f['items'], 'syllabus'), JSON_UNESCAPED_UNICODE),
                'est_minutes' => (int) round(((float) $f['est_hours']) * 60), 'est_source' => $f['est_source'],
                'counts_toward' => 'ka', 'tier' => 'core', 'mapping_assumed' => 0, 'sort_order' => 0,
            ]);
            return 1;
        }
        if (!empty($w['capstone'])) {
            Db::insert('lms_curriculum_items', $base + [
                'kind' => 'capstone', 'title' => 'Capstone project', 'ka_assign_mode' => 'none',
                'counts_toward' => 'capstone', 'tier' => 'core', 'sort_order' => 0,
            ]);
            return 1;
        }
        foreach ($w['items'] as $i => $it) {
            $tier = $it['tier'] ?? 'core';
            Db::insert('lms_curriculum_items', $base + [
                'kind' => ($it['assign_mode'] === 'unit_mission') ? 'ka_unit' : 'ka_lesson',
                'title' => $it['title'], 'subject' => $it['subject'] ?? '',
                'ka_path' => $it['ka_path'], 'ka_assign_mode' => $it['assign_mode'],
                'lessons_json' => isset($it['lessons']) ? json_encode($it['lessons'], JSON_UNESCAPED_UNICODE) : null,
                'est_minutes' => (int) round(((float) $it['est_hours']) * 60), 'est_source' => $it['est_source'] ?? 'estimate',
                'counts_toward' => $tier === 'core' ? 'ka' : 'none', 'tier' => $tier,
                'mapping_assumed' => (!empty($it['mapping_assumed']) || !empty($it['ka_path_unverified'])) ? 1 : 0,
                'sort_order' => $i,
            ]);
            $n++;
        }
        return $n;
    }

    /** @param array<string,mixed> $f @return array{entries:int} */
    public static function faq(array $f): array
    {
        foreach ($f['entries'] as $e) {
            if (!in_array($e['bucket'], self::BUCKETS, true)) {
                throw new \RuntimeException("FAQ {$e['slug']}: unknown bucket {$e['bucket']}");
            }
            if (Db::val('SELECT 1 FROM lms_faq_entries WHERE slug = ? AND edited_by IS NOT NULL', [$e['slug']]) !== null) {
                continue; // edited in the LMS: the staff wording wins
            }
            Db::upsert('lms_faq_entries', [
                'slug' => $e['slug'], 'bucket' => $e['bucket'], 'question' => $e['question'],
                'answer_md' => $e['answer_md'], 'placements' => $e['placements'],
                'sop_ref' => $e['sop_ref'] ?? '', 'is_published' => 1, 'updated_at' => Db::now(),
            ], ['slug']);
        }
        return ['entries' => count($f['entries'])];
    }

    /** @param array<string,mixed> $c @return array{templates:int} */
    public static function certificateTemplates(array $c, bool $approve = false): array
    {
        $n = 0;
        foreach ($c['tracks'] as $slug => $t) {
            $trackId = Db::val('SELECT id FROM lms_tracks WHERE slug = ?', [$slug]);
            if ($trackId === null) {
                continue; // tracks come from the curriculum seed; seed that first
            }
            $layout = json_encode([
                'layout' => $c['layout'], 'shared_text' => $c['shared_text'],
                'code_format' => $c['code_format'], 'date_tokens' => $c['date_tokens'],
                'logo_strip' => $t['logo_strip'] ?? '',
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $row = [
                'track_id' => (int) $trackId, 'version' => (string) $c['version'],
                'body_en' => $t['body_en'], 'body_fr' => $t['body_fr'],
                'from_label' => $t['from_label'], 'layout_json' => $layout,
            ];
            if ($approve) {
                $row['approved_at'] = Db::now();
                $row['is_active'] = 1;
            }
            Db::upsert('lms_certificate_templates', $row, ['track_id', 'version']);
            $n++;
        }
        return ['templates' => $n];
    }
}
