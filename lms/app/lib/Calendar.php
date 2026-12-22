<?php
declare(strict_types=1);

namespace Lms;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Pure date maths for cohorts. Everything is stored in UTC; the programme runs on Africa/Addis_Ababa (UTC+3, no DST).
 * Weeks open Monday 00:00 EAT and are due Sunday 23:59 EAT (SOP §8.1).
 */
final class Calendar
{
    public const TZ = 'Africa/Addis_Ababa';
    public const CURRICULUM_WEEKS = 7;
    public const COHORT_WEEKS = 8;

    public static function eat(): DateTimeZone
    {
        return new DateTimeZone(self::TZ);
    }

    public static function utc(): DateTimeZone
    {
        return new DateTimeZone('UTC');
    }

    /** @return DateTimeImmutable a UTC database string as an immutable UTC time */
    public static function fromDb(string $utc): DateTimeImmutable
    {
        return new DateTimeImmutable($utc, self::utc());
    }

    public static function toDb(DateTimeImmutable $t): string
    {
        return $t->setTimezone(self::utc())->format('Y-m-d H:i:s');
    }

    /** True when the date (Y-m-d) is a Monday. */
    public static function isMonday(string $date): bool
    {
        return (new DateTimeImmutable($date, self::eat()))->format('N') === '1';
    }

    /** Monday 00:00 EAT of the given week (1-based) of a cohort that starts on $startsOn (a Monday). */
    public static function weekOpens(string $startsOn, int $week): DateTimeImmutable
    {
        return (new DateTimeImmutable($startsOn . ' 00:00:00', self::eat()))->modify('+' . (($week - 1) * 7) . ' days');
    }

    /** Sunday 23:59 EAT of the given week. */
    public static function weekDue(string $startsOn, int $week): DateTimeImmutable
    {
        return self::weekOpens($startsOn, $week)->modify('+6 days')->setTime(23, 59, 0);
    }

    /** Saturday 23:59 EAT of the given week: the default training end date is the Saturday of Week 7. */
    public static function weekSaturday(string $startsOn, int $week): DateTimeImmutable
    {
        return self::weekOpens($startsOn, $week)->modify('+5 days')->setTime(23, 59, 0);
    }

    /** @return array<int,array{week:int,opens_at:string,due_at:string}> UTC strings for weeks 1..8 */
    public static function cohortWeeks(string $startsOn): array
    {
        $rows = [];
        for ($w = 1; $w <= self::COHORT_WEEKS; $w++) {
            $rows[$w] = [
                'week' => $w,
                'opens_at' => self::toDb(self::weekOpens($startsOn, $w)),
                'due_at' => self::toDb(self::weekDue($startsOn, $w)),
            ];
        }
        return $rows;
    }

    /** Which cohort week (1-based; 0 before the start; 9 after Week 8) a moment falls in. */
    public static function weekAt(string $startsOn, DateTimeImmutable $now): int
    {
        $start = self::weekOpens($startsOn, 1);
        if ($now < $start) {
            return 0;
        }
        $days = (int) floor(($now->getTimestamp() - $start->getTimestamp()) / 86400);
        return min(9, intdiv($days, 7) + 1);
    }

    /**
     * Fortnightly catch-up sessions ("bi-monthly" = every 2 weeks, decided 5 Dec 2026): the first lands at the end
     * (Saturday) of $firstWeek, then every $intervalDays, never after the end of $lastWeek.
     * Defaults give Saturdays at the end of Weeks 2, 4 and 6.
     * @return array<int,array{n:int,date:string,target_week:int}> date is the Saturday (Y-m-d, EAT)
     */
    public static function catchupPlan(string $startsOn, int $firstWeek = 2, int $lastWeek = 6, int $intervalDays = 14): array
    {
        $intervalDays = max(7, $intervalDays);
        $plan = [];
        $day = self::weekOpens($startsOn, $firstWeek)->modify('+5 days');
        $limit = self::weekOpens($startsOn, $lastWeek)->modify('+6 days');
        $n = 1;
        while ($day <= $limit) {
            $plan[] = [
                'n' => $n++,
                'date' => $day->format('Y-m-d'),
                'target_week' => self::weekAt($startsOn, $day),
            ];
            $day = $day->modify("+$intervalDays days");
        }
        return $plan;
    }

    /**
     * New due date for the one-time self-service extension.
     * Starts from the later of the current due date and now (so an already-overdue learner still gets the full
     * period), adds $days, and never goes past $cap (Sunday 23:59 of Week 7). Returns null when the extension would
     * add less than one day, so the UI can explain and offer the request form instead.
     */
    public static function selfExtensionDue(DateTimeImmutable $currentDue, DateTimeImmutable $now, int $days, DateTimeImmutable $cap): ?DateTimeImmutable
    {
        $base = $currentDue > $now ? $currentDue : $now;
        $candidate = $base->modify("+$days days");
        if ($candidate > $cap) {
            $candidate = $cap;
        }
        $gain = $candidate->getTimestamp() - $currentDue->getTimestamp();
        return $gain >= 86400 ? $candidate : null;
    }

    /**
     * Whole weeks between the Week 1 Monday and the training end date, as printed on the certificate
     * (Jun 22 to Aug 08 = 7). Computed, so the sentence can never contradict the dates beside it.
     */
    public static function trainingWeeks(string $start, string $end): int
    {
        $s = new DateTimeImmutable($start, self::eat());
        $e = new DateTimeImmutable($end, self::eat());
        $days = (int) round(($e->getTimestamp() - $s->getTimestamp()) / 86400) + 1;
        return max(1, (int) ceil($days / 7));
    }

    /** @param array<int,array{est_minutes?:int|string,tier?:string}> $items core hours, rounded to 0.1 */
    public static function coreHours(array $items): float
    {
        $minutes = 0;
        foreach ($items as $it) {
            if (($it['tier'] ?? 'core') === 'core') {
                $minutes += (int) ($it['est_minutes'] ?? 0);
            }
        }
        return round($minutes / 60, 1);
    }
}
