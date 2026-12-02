<?php

namespace App\Support\Mortgage;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Calendar helpers for the mortgage engine.
 *
 * Every date inside the engine is a WHOLE CALENDAR DAY held as a DateTimeImmutable at
 * 00:00:00 UTC. That removes time-of-day and daylight-saving from the picture (a day is
 * always a day) and means day counts come from PHP's own calendar (DateTimeImmutable::diff),
 * never from dividing seconds.
 *
 * ---------------------------------------------------------------------------------
 *  DAY-COUNT CONVENTION  (used by every calculation in this namespace)
 * ---------------------------------------------------------------------------------
 *  A period [from, to) INCLUDES its first day and EXCLUDES its last day.
 *  days(from, to) = number of midnights crossed = calendar difference.
 *
 *      1 Jan -> 1 Feb          = 31 days   (1 Jan counts, 1 Feb does not)
 *      1 Feb -> 1 Mar (2026)   = 28 days   (29 in a leap year)
 *      day X -> day X          = 0 days
 *
 *  Consequence: money paid / received ON a date settles interest up to the END of the
 *  previous day; the day it is paid starts a new accrual period. Interest for the day of
 *  redemption itself is not charged (a loan opened and redeemed on the same day accrues
 *  0 days — use the policy's minimumChargeDays if the shop wants a minimum).
 *
 * ---------------------------------------------------------------------------------
 *  MONTH ANNIVERSARIES
 * ---------------------------------------------------------------------------------
 *  anniversary k of an anchor date = anchor + k calendar months, always computed from
 *  the ANCHOR (never from the previous anniversary, so there is no drift), with the day
 *  clamped to the last day of the target month:
 *
 *      anchor 31 Jan 2026:  28 Feb, 31 Mar, 30 Apr, 31 May ...
 *      anchor 31 Jan 2024:  29 Feb (leap year), 31 Mar ...
 *
 * @internal  Public so the unit tests can pin the conventions down; not part of the domain API.
 */
final class Dates
{
    private static ?DateTimeZone $utc = null;

    private static function utc(): DateTimeZone
    {
        return self::$utc ??= new DateTimeZone('UTC');
    }

    /**
     * Normalise to a calendar day. A DateTimeInterface contributes only its OWN calendar
     * date (Y-m-d as it reads in its own timezone — no conversion, no time of day);
     * a string must be exactly YYYY-MM-DD and a real date ("2026-02-30" is rejected).
     */
    public static function from(DateTimeInterface|string $value): DateTimeImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return new DateTimeImmutable($value->format('Y-m-d'), self::utc());
        }

        $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, self::utc())
            : false;

        // createFromFormat silently rolls 2026-02-30 over to 2026-03-02 — the round trip catches that.
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException("'{$value}' is not a valid calendar date (expected YYYY-MM-DD).");
        }

        return $parsed;
    }

    /** Signed whole days from $from to $to (negative when $to is earlier). Both must be normalised dates. */
    public static function daysBetween(DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        $days = (int) $from->diff($to)->days;

        return $to < $from ? -$days : $days;
    }

    public static function addDays(DateTimeImmutable $date, int $days): DateTimeImmutable
    {
        $interval = new DateInterval('P'.abs($days).'D');

        return $days >= 0 ? $date->add($interval) : $date->sub($interval);
    }

    /** anchor + $months calendar months, day clamped to the end of the target month (see class docblock). */
    public static function addMonthsClamped(DateTimeImmutable $anchor, int $months): DateTimeImmutable
    {
        if ($months < 0) {
            throw new InvalidArgumentException('Months to add must not be negative.');
        }

        $index = ((int) $anchor->format('Y')) * 12 + ((int) $anchor->format('n') - 1) + $months;
        $year = intdiv($index, 12);
        $month = $index % 12 + 1;

        $firstOfMonth = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), self::utc());
        $day = min((int) $anchor->format('j'), (int) $firstOfMonth->format('t'));

        return $firstOfMonth->setDate($year, $month, $day);
    }

    /** YYYY-MM-DD */
    public static function format(DateTimeInterface $date): string
    {
        return $date->format('Y-m-d');
    }
}
