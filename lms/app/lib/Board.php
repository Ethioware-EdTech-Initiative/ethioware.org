<?php
declare(strict_types=1);

namespace Lms;

use DateTimeImmutable;

/** The cohort board: one row per learner, one cell per week (required work only). */
final class Board
{
    public const FILTERS = ['all' => 'Everyone', 'inactive' => 'Quiet this week', 'overdue' => 'Has overdue work', 'extension' => 'Used an extension', 'nokhan' => 'Not in Khan class', 'notonboarded' => 'Not onboarded'];

    /** @return array<int,array<string,mixed>> */
    public static function rows(int $cohortId, int $trackId = 0, string $filter = 'all', ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', Calendar::utc());
        $nowDb = Calendar::toDb($now);
        $cells = [];
        foreach (Db::all(
            "SELECT p.enrollment_id AS e, i.week_no AS w, i.kind, p.status, p.due_at, p.watch_pct, p.score_pct
             FROM lms_progress p JOIN lms_curriculum_items i ON i.id = p.item_id JOIN lms_enrollments en ON en.id = p.enrollment_id
             WHERE en.cohort_id = ? AND i.tier = 'core' AND i.kind <> 'capstone'",
            [$cohortId]
        ) as $p) {
            $c = &$cells[(int) $p['e']][(int) $p['w']];
            $c ??= ['total' => 0, 'done' => 0, 'late' => 0, 'quiz' => null, 'video' => null, 'ka_done' => 0, 'ka_total' => 0];
            $done = $p['status'] === 'completed';
            $c['total']++;
            $c['done'] += $done ? 1 : 0;
            $c['late'] += !$done && (string) $p['due_at'] < $nowDb ? 1 : 0;
            if ($p['kind'] === 'quiz') {
                $c['quiz'] = $done;
            } elseif ($p['kind'] === 'expert_video') {
                $c['video'] = $done;
            } elseif (str_starts_with((string) $p['kind'], 'ka_')) {
                $c['ka_total']++;
                $c['ka_done'] += $done ? 1 : 0;
            }
            unset($c);
        }
        $quiet = array_column(Engagement::quietThisWeek($cohortId, $now), 'id');
        $quiet = array_flip(array_map('intval', $quiet));
        $out = [];
        foreach (Engagement::seats($cohortId, $now) as $s) {
            $id = (int) $s['id'];
            if ($trackId > 0 && (int) $s['track_id'] !== $trackId) {
                continue;
            }
            $s['weeks'] = $cells[$id] ?? [];
            $s['overdue'] = array_sum(array_column($s['weeks'], 'late'));
            $s['quiet'] = isset($quiet[$id]);
            $keep = match ($filter) {
                'inactive' => $s['quiet'],
                'overdue' => $s['overdue'] > 0,
                'extension' => $s['self_extension_used_at'] !== null,
                'nokhan' => $s['ka_joined_at'] === null,
                'notonboarded' => $s['onboarding_done_at'] === null,
                default => true,
            };
            if ($keep) {
                $out[] = $s;
            }
        }
        return $out;
    }
}
