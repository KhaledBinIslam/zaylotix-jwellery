<?php

declare(strict_types=1);

namespace App\Support\Gold\Pricing;

enum DiscountType: string
{
    case None = 'none';

    /** A flat amount in taka. */
    case Fixed = 'fixed';

    /** A percentage of the subtotal. */
    case Percent = 'percent';
}
