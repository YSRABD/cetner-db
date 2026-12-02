<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Days of the business: "today", the start of a day and of the next one, in config('hr.timezone')
 * (Damascus). Instants are stored in UTC; only the calendar is local (D-012).
 */
final class BusinessDay
{
    public static function timezone(): string
    {
        return (string) config('hr.timezone', 'Asia/Damascus');
    }

    /** The current business day, at its start, in the business zone. */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone())->startOfDay();
    }

    /** The start (00:00 local) of the day after the given instant's business day, as a UTC instant. */
    public static function startOfNext(?DateTimeInterface $at = null): CarbonImmutable
    {
        $local = CarbonImmutable::instance($at ?? now())->setTimezone(self::timezone());

        return $local->startOfDay()->addDay()->utc();
    }

    /**
     * Whole calendar days from one date to another, negative when `to` is earlier. A stored date is read as midnight
     * UTC and "today" is midnight in Damascus, three hours apart: counting their instants cut a day off on some days
     * (an age one year short on the birthday, a contract ended yesterday shown as ending today). Only their calendar
     * dates are compared here (D-056).
     */
    public static function daysBetween(DateTimeInterface|string $from, DateTimeInterface|string $to): int
    {
        return (int) self::calendar($from)->diffInDays(self::calendar($to), false);
    }

    /** Whole years from one date to another (an age), by their calendar dates, as daysBetween. */
    public static function yearsBetween(DateTimeInterface|string $from, DateTimeInterface|string $to): int
    {
        return (int) self::calendar($from)->diffInYears(self::calendar($to), false);
    }

    /** A date's calendar day, as given (in its own zone), at midnight UTC, where every day has 24 hours. */
    private static function calendar(DateTimeInterface|string $date): CarbonImmutable
    {
        $day = is_string($date) ? substr($date, 0, 10) : $date->format('Y-m-d');

        return CarbonImmutable::createFromFormat('!Y-m-d', $day, 'UTC');
    }

    /** The UTC instants [start, end) of a business day given as Y-m-d. */
    public static function bounds(string $date): array
    {
        $start = CarbonImmutable::createFromFormat('Y-m-d', $date, self::timezone())->startOfDay();

        return [$start->utc(), $start->addDay()->utc()];
    }
}
