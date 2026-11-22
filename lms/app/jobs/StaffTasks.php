<?php
declare(strict_types=1);

namespace Lms;

use DateTimeImmutable;

/**
 * Generates the Program Lead's Today list from the SOP weekly rhythm (plan §8.1). Every task has a dedupe key, so
 * running this hourly (or twice) never duplicates a task.
 */
final class StaffTasks
{
    /** @return int tasks created */
    public static function generate(?DateTimeImmutable $now = null): int
    {
        $now ??= new DateTimeImmutable('now', Calendar::utc());
        $created = 0;
        $cohorts = Db::all("SELECT id, name, starts_on, interim_standings_weeks FROM lms_cohorts WHERE status IN ('enrolling','running','graduation')");
        foreach ($cohorts as $c) {
            $cid = (int) $c['id'];
            $start = (string) $c['starts_on'];
            $week = Calendar::weekAt($start, $now);

            // Day 0: assign the cohort's core units in Khan until each track is ticked off
            foreach (Db::all('SELECT ct.track_id, t.title FROM lms_cohort_tracks ct JOIN lms_tracks t ON t.id = ct.track_id WHERE ct.cohort_id = ? AND ct.ka_setup_done_at IS NULL', [$cid]) as $ct) {
                $created += self::task($cid, 'program_lead', 'ka_brief', "Assign {$c['name']} · {$ct['title']} in Khan (setup sheet)", "/lead/cohorts/$cid/khan", Calendar::toDb(Calendar::weekOpens($start, 1)), "ka-brief-$cid-{$ct['track_id']}");
            }

            // This week and next: the SOP rhythm
            foreach ([$week, $week + 1] as $w) {
                if ($w < 1 || $w > Calendar::COHORT_WEEKS) {
                    continue;
                }
                $monday = Calendar::weekOpens($start, $w);
                if ($w >= 2 && $w <= 7) {
                    $created += self::task($cid, 'program_lead', 'nudge_inactive', "Week $w: nudge inactive learners", "/lead/cohorts/$cid/nudges", Calendar::toDb($monday->modify('+3 days')->setTime(9, 0)), "nudge-$cid-$w");
                }
                if ($w >= 2 && $w <= 8) {
                    $created += self::task($cid, 'program_lead', 'ka_import', "Week $w: import Khan CSV for each track", "/lead/cohorts/$cid/khan/import", Calendar::toDb($monday->modify('+4 days')->setTime(9, 0)), "ka-import-$cid-$w");
                }
                if (in_array((string) $w, explode(',', (string) $c['interim_standings_weeks']), true)) {
                    $created += self::task($cid, 'program_lead', 'standings', "Week $w: publish interim standings", "/lead/cohorts/$cid/scores", Calendar::toDb(Calendar::weekSaturday($start, $w)), "standings-$cid-$w");
                }
                if ($w === 6) {
                    $created += self::task($cid, 'program_lead', 'cert_names', 'Remind learners to confirm their certificate name', "/lead/cohorts/$cid", Calendar::toDb($monday->modify('+1 day')->setTime(9, 0)), "certnames-$cid");
                }
                if ($w === 8) {
                    $created += self::task($cid, 'program_lead', 'certificates', 'Review draft certificates', '/lead/certificates', Calendar::toDb($monday->modify('+5 days')->setTime(9, 0)), "certs-$cid");
                    $created += self::task($cid, 'education_lead', 'approve_scores', 'Approve the final score run', "/lead/cohorts/$cid/scores", Calendar::toDb($monday->modify('+5 days')->setTime(9, 0)), "approve-scores-$cid");
                }
            }

            // Clusters of extension use: suggest a cohort-wide extension (SOP §12.2.4)
            foreach (Extensions::clusteredWeeks($cid) as $cl) {
                $created += self::task($cid, 'program_lead', 'extension_queue', "Week {$cl['week_no']}: {$cl['learners']} learners needed more time. Consider a cohort-wide extension or lighter work.", '/lead/extensions', Calendar::toDb($now), "cluster-$cid-{$cl['track_id']}-{$cl['week_no']}");
            }

            // Friday batch for the optional Khan due-date edits after self-service extensions
            if ($week >= 1 && $week <= 7) {
                $since = Calendar::toDb(Calendar::weekOpens($start, $week));
                $n = (int) Db::val("SELECT COUNT(*) FROM lms_extension_requests r JOIN lms_enrollments e ON e.id = r.enrollment_id WHERE e.cohort_id = ? AND r.source = 'self_service' AND r.decided_at >= ?", [$cid, $since]);
                if ($n > 0) {
                    $friday = Calendar::weekOpens($start, $week)->modify('+4 days')->setTime(8, 0);
                    $created += self::task($cid, 'program_lead', 'ka_due_date_batch', "Week $week: $n learners used their self-service extension. Update their due dates in Khan if you wish (optional, cosmetic).", '/lead/extensions', Calendar::toDb($friday), "ka-due-batch-$cid-$week-$n");
                }
            }
        }
        return $created;
    }

    public static function task(?int $cohortId, string $role, string $kind, string $title, string $url, string $dueUtc, string $key): int
    {
        return Db::insertIgnore('lms_staff_tasks', [
            'cohort_id' => $cohortId, 'role' => $role, 'kind' => $kind, 'title' => mb_substr($title, 0, 200),
            'url' => $url, 'due_at' => $dueUtc, 'dedupe_key' => mb_substr($key, 0, 120), 'created_at' => Db::now(),
        ]) ? 1 : 0;
    }
}
