<?php

namespace App\Support\Mortgage;

use App\Support\Math\Decimal;
use DateTimeImmutable;

/**
 * One line of the expected-interest schedule: the interest expected to accrue between
 * periodStart (inclusive) and dueDate (exclusive) IF NOTHING FURTHER HAPPENS to the account.
 *
 * expectedInterest is the DIFFERENCE of two cumulative, once-rounded accruals, so the rows
 * always add up exactly to what the statement will show at the end of the schedule; an
 * individual row can therefore differ by 0.01 from rounding that month on its own.
 *
 * It is the RAW accrual: the policy's minimum-charge adjustment is not spread over the rows
 * (it appears on the Statement as minimumChargeAdjustment).
 */
final readonly class ScheduleRow
{
    /**
     * @param  Decimal  $cumulativeInterest  sum of expectedInterest from the first row to this one
     * @param  Decimal  $capitalised  unpaid interest that would be folded into the principal on dueDate (always 0 unless capitalization = monthly)
     * @param  Decimal  $principalOutstanding  principal on dueDate, after any capitalisation on that date
     * @param  bool  $isMaturity  true for the row that ends on the maturity date
     */
    public function __construct(
        public DateTimeImmutable $dueDate,
        public DateTimeImmutable $periodStart,
        public int $days,
        public Decimal $expectedInterest,
        public Decimal $cumulativeInterest,
        public Decimal $capitalised,
        public Decimal $principalOutstanding,
        public bool $isMaturity,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(int $scale): array
    {
        return [
            'due_date' => Dates::format($this->dueDate),
            'period_start' => Dates::format($this->periodStart),
            'days' => $this->days,
            'expected_interest' => $this->expectedInterest->toScale($scale),
            'cumulative_interest' => $this->cumulativeInterest->toScale($scale),
            'capitalised' => $this->capitalised->toScale($scale),
            'principal_outstanding' => $this->principalOutstanding->toScale($scale),
            'is_maturity' => $this->isMaturity,
        ];
    }
}
