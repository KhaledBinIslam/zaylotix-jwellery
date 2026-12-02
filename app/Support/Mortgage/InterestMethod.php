<?php

namespace App\Support\Mortgage;

/**
 * What the interest is charged ON. The rate itself (or the fixed amount) lives in
 * the InterestPolicy — nothing here is a default.
 */
enum InterestMethod: string
{
    /**
     * Interest accrues on the CURRENT outstanding principal: it falls when principal is
     * repaid and rises when the loan is topped up.
     */
    case SimpleOnOutstanding = 'simple_on_outstanding';

    /**
     * Interest accrues on the ORIGINAL principal of the current term for as long as any
     * principal is outstanding, whatever has been repaid in the meantime.
     *
     * "Original" is: the opening principal, plus top-ups (money lent later is charged from
     * the day it is lent), plus capitalised interest, and it is RE-BASED to the outstanding
     * principal when a renewal starts a new term. It stops accruing once the principal is
     * fully repaid.
     */
    case FlatOnOriginal = 'flat_on_original';

    /** A fixed taka amount per month (policy fixedMonthlyAmount), independent of the principal. */
    case FixedPerMonth = 'fixed_per_month';
}
