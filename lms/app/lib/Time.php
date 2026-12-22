<?php
declare(strict_types=1);

namespace Lms;

/** Rendering of UTC database times for people (Africa/Addis_Ababa). */
final class Time
{
    public static function eat(string $utc): \DateTimeImmutable
    {
        return Calendar::fromDb($utc)->setTimezone(Calendar::eat());
    }

    /** "Sun 14 Feb, 23:59" */
    public static function due(string $utc): string
    {
        return self::eat($utc)->format('D j M, H:i');
    }

    /** "Sun 14 Feb 2027" */
    public static function day(string $utc): string
    {
        return self::eat($utc)->format('D j M Y');
    }

    /** "Mon 8 Feb 2027, 14:30" */
    public static function dateTime(string $utc): string
    {
        return self::eat($utc)->format('D j M Y, H:i');
    }

    /** Human countdown from $now to $utc: "3 days", "5 hours", "overdue by 2 days". */
    public static function countdown(string $utc, ?\DateTimeImmutable $now = null): string
    {
        $now ??= new \DateTimeImmutable('now', Calendar::utc());
        $secs = Calendar::fromDb($utc)->getTimestamp() - $now->getTimestamp();
        $abs = abs($secs);
        $text = $abs >= 86400 ? intdiv($abs, 86400) . ' day' . (intdiv($abs, 86400) === 1 ? '' : 's')
            : ($abs >= 3600 ? intdiv($abs, 3600) . ' hour' . (intdiv($abs, 3600) === 1 ? '' : 's') : max(1, intdiv($abs, 60)) . ' min');
        return $secs >= 0 ? "in $text" : "overdue by $text";
    }
}
