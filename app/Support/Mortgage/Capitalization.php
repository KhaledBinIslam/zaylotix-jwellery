<?php

namespace App\Support\Mortgage;

/**
 * Whether UNPAID interest is ever folded into the principal.
 *
 * ############################################################################
 *  LEGALLY SENSITIVE.  Charging interest on interest ("compounding") is
 *  restricted or prohibited for some lenders and contracts, and in many places
 *  must be disclosed to the borrower in advance. The default is None and the
 *  engine NEVER capitalises unless a policy explicitly says Monthly. A legal /
 *  business reviewer must approve before any shop is allowed to switch it on.
 * ############################################################################
 */
enum Capitalization: string
{
    /** Principal and interest are tracked separately for ever. (The default.) */
    case None = 'none';

    /**
     * At each monthly anniversary of the term start (clamped to month-end), the interest
     * that is still unpaid is added to the principal outstanding, so the next month's
     * interest is charged on it too. Payments made ON the anniversary date are applied
     * first. See MortgageAccount for the exact rules.
     */
    case Monthly = 'monthly';
}
