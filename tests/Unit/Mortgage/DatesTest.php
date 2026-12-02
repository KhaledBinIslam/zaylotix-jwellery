<?php

namespace Tests\Unit\Mortgage;

use App\Support\Mortgage\Dates;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The day-counting and month-anniversary conventions everything else rests on.
 */
class DatesTest extends TestCase
{
    // ------------------------------------------------------------------ day counts: start inclusive, end exclusive

    public static function dayCounts(): array
    {
        return [
            'same day is zero days' => ['2026-01-01', '2026-01-01', 0],
            'next day is one day' => ['2026-01-01', '2026-01-02', 1],
            // 1 Jan counts, 1 Feb does not: January has 31 days
            '1 Jan to 1 Feb is 31 days' => ['2026-01-01', '2026-02-01', 31],
            // February 2026 has 28 days
            'February in a common year' => ['2026-02-01', '2026-03-01', 28],
            // February 2024 is a leap February: 29 days
            'February in a leap year' => ['2024-02-01', '2024-03-01', 29],
            'across a year boundary' => ['2025-12-31', '2026-01-01', 1],
            'a common year is 365 days' => ['2026-01-01', '2027-01-01', 365],
            'a leap year is 366 days' => ['2024-01-01', '2025-01-01', 366],
            // 31 Jan -> 1 Feb = 1 day, 1 Feb -> 1 Mar = 28 days, total 29
            'from a month end across February' => ['2026-01-31', '2026-03-01', 29],
            // 1 Jan -> 2 Mar = 31 + 28 + 1 = 60 days, reversed is negative
            'reversed is negative' => ['2026-03-02', '2026-01-01', -60],
        ];
    }

    #[DataProvider('dayCounts')]
    public function test_day_counts_are_start_inclusive_end_exclusive(string $from, string $to, int $expected): void
    {
        $this->assertSame($expected, Dates::daysBetween(Dates::from($from), Dates::from($to)));
    }

    public function test_daylight_saving_never_changes_a_day_count(): void
    {
        // US clocks went forward on 2026-03-08: 7 Mar 00:00 -> 9 Mar 00:00 is only 47 clock hours,
        // but it is still exactly 2 calendar days.
        $a = new DateTimeImmutable('2026-03-07 00:00:00', new DateTimeZone('America/New_York'));
        $b = new DateTimeImmutable('2026-03-09 00:00:00', new DateTimeZone('America/New_York'));

        $this->assertSame(2, Dates::daysBetween(Dates::from($a), Dates::from($b)));
    }

    // ------------------------------------------------------------------ month anniversaries, clamped to month end

    public static function anniversaries(): array
    {
        return [
            // anchor, months to add, expected
            '31 Jan + 1 month, common year' => ['2026-01-31', 1, '2026-02-28'],
            '31 Jan + 1 month, leap year' => ['2024-01-31', 1, '2024-02-29'],
            '31 Jan + 2 months does not drift (31 Mar, not 28 Mar)' => ['2026-01-31', 2, '2026-03-31'],
            '31 Jan + 3 months' => ['2026-01-31', 3, '2026-04-30'],
            '30 Jan + 1 month' => ['2026-01-30', 1, '2026-02-28'],
            '29 Jan + 1 month, common year' => ['2026-01-29', 1, '2026-02-28'],
            '29 Jan + 1 month, leap year' => ['2024-01-29', 1, '2024-02-29'],
            '31 Aug + 1 month' => ['2026-08-31', 1, '2026-09-30'],
            '31 Dec + 2 months crosses the year' => ['2026-12-31', 2, '2027-02-28'],
            '15 Nov + 3 months crosses the year' => ['2026-11-15', 3, '2027-02-15'],
            'leap day + 12 months' => ['2024-02-29', 12, '2025-02-28'],
            'leap day + 48 months' => ['2024-02-29', 48, '2028-02-29'],
            '0 months is the anchor itself' => ['2026-01-15', 0, '2026-01-15'],
            '31 Jan + 12 months' => ['2026-01-31', 12, '2027-01-31'],
        ];
    }

    #[DataProvider('anniversaries')]
    public function test_month_anniversaries_clamp_to_month_end_without_drifting(string $anchor, int $months, string $expected): void
    {
        $this->assertSame($expected, Dates::format(Dates::addMonthsClamped(Dates::from($anchor), $months)));
    }

    public function test_negative_months_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Dates::addMonthsClamped(Dates::from('2026-01-31'), -1);
    }

    public function test_add_days_handles_zero_negative_and_month_boundaries(): void
    {
        $d = Dates::from('2026-01-31');
        $this->assertSame('2026-01-31', Dates::format(Dates::addDays($d, 0)));
        $this->assertSame('2026-02-15', Dates::format(Dates::addDays($d, 15)));   // 31 Jan + 15 = 15 Feb
        $this->assertSame('2026-01-16', Dates::format(Dates::addDays($d, -15)));  // 31 Jan - 15 = 16 Jan
        $this->assertSame('2027-01-31', Dates::format(Dates::addDays($d, 365)));
    }

    // ------------------------------------------------------------------ input normalisation

    public static function invalidDates(): array
    {
        return [
            'february 30th' => ['2026-02-30'],
            'february 29th in a common year' => ['2026-02-29'],
            'month 13' => ['2026-13-01'],
            'month 0' => ['2026-00-10'],
            'day-first' => ['01-02-2026'],
            'unpadded' => ['2026-1-5'],
            'with a time' => ['2026-01-01 10:00'],
            'leading space' => [' 2026-01-01'],
            'empty' => [''],
            'word' => ['tomorrow'],
            'slashes' => ['2026/01/01'],
        ];
    }

    #[DataProvider('invalidDates')]
    public function test_malformed_or_impossible_date_strings_are_rejected(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        Dates::from($input);
    }

    public function test_a_leap_day_string_is_accepted_in_a_leap_year(): void
    {
        // (the same day in 2026 is in the invalid provider above)
        $this->assertSame('2024-02-29', Dates::format(Dates::from('2024-02-29')));
    }

    public function test_date_objects_contribute_only_their_own_calendar_day(): void
    {
        // Dhaka is UTC+6: 02:00 on 6 March in Dhaka is 20:00 on 5 March in UTC. The shop's day is 6 March.
        $dhaka = new DateTimeImmutable('2026-03-06 02:00:00', new DateTimeZone('Asia/Dhaka'));
        $this->assertSame('2026-03-06', Dates::format(Dates::from($dhaka)));

        $lateEvening = new DateTime('2026-03-05 23:59:59', new DateTimeZone('Asia/Dhaka'));
        $this->assertSame('2026-03-05', Dates::format(Dates::from($lateEvening)));

        // and the result is always midnight UTC, whatever came in
        $this->assertSame('2026-03-06 00:00:00 UTC', Dates::from($dhaka)->format('Y-m-d H:i:s T'));
    }
}
