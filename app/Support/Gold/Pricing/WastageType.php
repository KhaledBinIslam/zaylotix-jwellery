<?php

declare(strict_types=1);

namespace App\Support\Gold\Pricing;

/** How wastage (ক্ষয়) — gold the shop bills on top of the net weight — is expressed. */
enum WastageType: string
{
    case None = 'none';

    /** Extra billable weight = net weight × percent / 100. */
    case Percent = 'percent';

    /** A fixed extra billable weight (given in grams, or as any Weight). */
    case Grams = 'grams';
}
