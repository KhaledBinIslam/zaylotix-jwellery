<?php

namespace App\Support\Mortgage;

/** How a payment is split between interest and principal. */
enum AllocationOrder: string
{
    /** Interest due first; only what is left reduces the principal. */
    case InterestFirst = 'interest_first';

    /** Principal first; only what is left pays interest. */
    case PrincipalFirst = 'principal_first';
}
