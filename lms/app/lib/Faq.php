<?php
declare(strict_types=1);

namespace Lms;

/**
 * The FAQ is shown where the question arises (plan §7). Entries live in lms_faq_entries; each lists the UI slots it
 * belongs to. {{tokens}} are filled per cohort and learner so answers are specific, not generic.
 */
final class Faq
{
    public const CATCH_UP_TEXT = 'Week 6 is a catch-up week for every track: no new required Khan work, only optional bonus units. Use it to finish anything unfinished. Catch-up sessions run every 2 weeks.';

    /**
     * @param array<string,mixed> $ctx optional: seat (Auth::seat row), week (int)
     * @return array<int,array{slug:string,question:string,answer_html:string}>
     */
    public static function forSlot(string $slot, array $ctx = []): array
    {
        $week = isset($ctx['week']) ? (int) $ctx['week'] : null;
        $out = [];
        foreach (Db::all('SELECT slug, question, answer_md, placements FROM lms_faq_entries WHERE is_published = 1 ORDER BY id') as $e) {
            foreach (explode(',', (string) $e['placements']) as $p) {
                $p = trim($p);
                [$name, $only] = array_pad(explode(':', $p, 2), 2, null);
                if ($name !== $slot) {
                    continue;
                }
                if ($only !== null && (int) $only !== $week) {
                    continue; // e.g. week.header:6 appears only on the Week 6 page
                }
                $out[] = ['slug' => $e['slug'], 'question' => $e['question'], 'answer_html' => Md::render(self::fill((string) $e['answer_md'], $ctx))];
                break;
            }
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    public static function find(string $slug, array $ctx = []): ?array
    {
        $e = Db::one('SELECT slug, bucket, question, answer_md FROM lms_faq_entries WHERE slug = ? AND is_published = 1', [$slug]);
        return $e === null ? null : $e + ['answer_html' => Md::render(self::fill((string) $e['answer_md'], $ctx))];
    }

    /** @param array<string,mixed> $ctx */
    public static function fill(string $md, array $ctx = []): string
    {
        $tokens = self::tokens($ctx);
        return (string) preg_replace_callback('/\{\{(\w+)\}\}/', static fn(array $m) => $tokens[$m[1]] ?? '', $md);
    }

    /** @param array<string,mixed> $ctx @return array<string,string> */
    public static function tokens(array $ctx): array
    {
        $seat = $ctx['seat'] ?? null;
        $week = isset($ctx['week']) ? (int) $ctx['week'] : null;
        $t = [
            'week_due' => 'Sunday 23:59 (Addis Ababa time) of that week',
            'graduation_date' => 'announced by your Program Lead',
            'catch_up_text' => self::CATCH_UP_TEXT,
            'rec_letter_guidance' => '',
            'lead_name' => (string) (Db::val("SELECT v FROM lms_settings WHERE k = 'program_lead_name'") ?: 'Your Program Lead'),
            'ka_join_link' => 'the link in your welcome email',
            'standings_weeks' => 'the end of Week 3 and Week 6',
            'self_extension_days' => '4',
            'self_extension_weeks' => 'Weeks 2–6',
            'self_extension_status' => '',
            'catchup_interval' => 'every 2 weeks',
        ];
        if (!is_array($seat)) {
            return $t;
        }
        $t['self_extension_days'] = (string) (int) ($seat['self_extension_days'] ?? 4);
        $first = (int) ($seat['self_extension_first_week'] ?? 2);
        $last = (int) ($seat['self_extension_last_week'] ?? 6);
        $t['self_extension_weeks'] = $first === $last ? 'Week ' . $first : 'Weeks ' . $first . '–' . $last;
        $t['self_extension_status'] = ($seat['self_extension_used_at'] ?? null) === null
            ? 'You still have your one extension.'
            : 'You used your extension on ' . Time::day((string) $seat['self_extension_used_at']) . '.';
        if (!empty($seat['graduation_at'])) {
            $t['graduation_date'] = Time::dateTime((string) $seat['graduation_at']);
        }
        if (!empty($seat['rec_letter_guidance_json'])) {
            $g = json_decode((string) $seat['rec_letter_guidance_json'], true);
            $t['rec_letter_guidance'] = is_array($g) ? (string) ($g['note'] ?? '') : '';
        }
        $w = $week ?? Calendar::weekAt((string) $seat['starts_on'], new \DateTimeImmutable('now', Calendar::utc()));
        $due = Db::val('SELECT due_at FROM lms_cohort_weeks WHERE cohort_id = ? AND week_no = ?', [$seat['cohort_id'], max(1, min(8, $w))]);
        if ($due !== null) {
            $t['week_due'] = Time::due((string) $due) . ' (Addis Ababa time)';
        }
        $code = Cohorts::kaClassCode((int) $seat['cohort_id'], (int) $seat['track_id']);
        if ($code !== '') {
            $t['ka_join_link'] = 'https://www.khanacademy.org/join/' . $code;
        }
        return $t;
    }

    /** Renders the FAQ block for a slot (empty string when nothing is placed there). @param array<string,mixed> $ctx */
    public static function block(string $slot, array $ctx = [], string $heading = 'Common questions'): string
    {
        $entries = self::forSlot($slot, $ctx);
        return $entries ? View::render('partials/faq', ['entries' => $entries, 'heading' => $heading, 'slot' => $slot]) : '';
    }
}
