<?php

namespace App\Support\Mortgage;

/**
 * How a MONTHLY quote is turned into a DAILY one. Whole days are always counted on the
 * calendar (start inclusive, end exclusive — see Dates), so the two conventions differ
 * only in the daily rate:
 *
 *   thirty_day_month  daily rate = monthly% / 30
 *                     (a 31-day calendar month therefore accrues 31/30 of the monthly
 *                      amount, a 28-day February 28/30)
 *   actual_365        daily rate = monthly% × 12 / 365
 */
enum DayCount: string
{
    case ThirtyDayMonth = 'thirty_day_month';
    case Actual365 = 'actual_365';
}
