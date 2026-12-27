<?php
declare(strict_types=1);

namespace Lms;

final class WeekSheet
{
    /** PDF of one released week for one learner, or null when the week is not open to them. */
    public static function pdf(int $enrolmentId, int $week): ?string
    {
        $e = Db::one(
            'SELECT e.id, e.cohort_id, e.track_id, c.name, c.version_id, t.title AS track FROM lms_enrollments e JOIN lms_cohorts c ON c.id = e.cohort_id JOIN lms_tracks t ON t.id = e.track_id WHERE e.id = ?',
            [$enrolmentId]
        );
        if ($e === null || Db::val('SELECT released_at FROM lms_cohort_weeks WHERE cohort_id = ? AND week_no = ?', [$e['cohort_id'], $week]) === null) {
            return null;
        }
        $theme = (string) Db::val('SELECT theme FROM lms_week_themes WHERE version_id = ? AND track_id = ? AND week_no = ?', [$e['version_id'], $e['track_id'], $week]);
        $lines = [$theme !== '' ? $theme : 'This week'];
        $items = Progress::weekItems($enrolmentId, $week);
        foreach (['core' => 'Required', 'stretch' => 'Optional (not scored)'] as $tier => $heading) {
            $set = array_filter($items, static fn($i) => $i['tier'] === $tier);
            if (!$set) {
                continue;
            }
            $lines[] = '';
            $lines[] = strtoupper($heading);
            foreach ($set as $i) {
                $lines[] = '[  ] ' . $i['title'] . ((int) $i['est_minutes'] ? ' (' . hours_label((int) $i['est_minutes']) . ')' : '')
                    . ($i['due_at'] ? '. Due ' . Time::due((string) $i['due_at']) . '.' : '');
                if (ka_url((string) $i['ka_path']) !== '') {
                    $lines[] = ka_url((string) $i['ka_path']);
                }
            }
        }
        return Pdf::letter(
            ["Week $week: {$e['track']}", "{$e['name']} · Ethioware pre-training"],
            $lines,
            ['Times are Addis Ababa time. Your latest due dates and progress are at ' . Config::baseUrl() . "/week/$week"],
            "Week $week"
        );
    }
}
