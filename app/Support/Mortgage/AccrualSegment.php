<?php

namespace App\Support\Mortgage;

use App\Support\Math\Decimal;
use DateTimeImmutable;

/**
 * One stretch of time over which the accrual base did not change, and the interest it earned.
 *
 *   interest = round( base × rate × days )     — rounded ONCE, for the whole segment
 *
 * A segment is closed (and a new one opened) only when the base changes: a payment that
 * reduces the principal under simple_on_outstanding, a top-up, a renewal that re-bases a
 * flat account, a monthly capitalisation, or the principal reaching zero. Events that do not
 * change the base (an extension, an interest-only payment, ANY payment under flat or fixed
 * while principal remains) do not split a segment, so they cannot perturb the rounding.
 */
final readonly class AccrualSegment
{
    /**
     * @param  DateTimeImmutable  $from  first day charged (inclusive)
     * @param  DateTimeImmutable  $to  first day NOT charged (exclusive)
     * @param  int  $days  whole calendar days in [from, to), always >= 1
     * @param  Decimal  $base  what the rate was applied to: the outstanding principal (simple), the flat base (flat), or the fixed monthly amount (fixed_per_month)
     * @param  Decimal  $interest  already rounded
     */
    public function __construct(
        public DateTimeImmutable $from,
        public DateTimeImmutable $to,
        public int $days,
        public Decimal $base,
        public Decimal $interest,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(int $scale): array
    {
        return [
            'from' => Dates::format($this->from),
            'to' => Dates::format($this->to),
            'days' => $this->days,
            'base' => $this->base->toScale($scale),
            'interest' => $this->interest->toScale($scale),
        ];
    }
}
