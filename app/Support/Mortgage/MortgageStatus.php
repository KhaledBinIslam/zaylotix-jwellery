<?php

namespace App\Support\Mortgage;

/** Where an account stands on a given date. */
enum MortgageStatus: string
{
    /** Open, maturity is not near. */
    case Active = 'active';

    /** Open, and maturity is within the caller's "due soon" window (but not reached yet). */
    case DueSoon = 'due_soon';

    /** On or after maturity but not later than maturity + graceDays. */
    case Matured = 'matured';

    /** Later than maturity + graceDays and still open. */
    case Overdue = 'overdue';

    /** Fully settled: no principal and no interest left. Terminal. */
    case Redeemed = 'redeemed';
}
