<?php

declare(strict_types=1);

namespace App\Support\Gold\Pricing;

/** How the making charge (মজুরি) is expressed. */
enum MakingChargeType: string
{
    case None = 'none';

    /** taka per gram of NET weight. */
    case PerGram = 'per_gram';

    /** taka per bhori of NET weight (exact fraction of a bhori, not rounded to whole bhori). */
    case PerBhori = 'per_bhori';

    /** A flat amount in taka. */
    case Fixed = 'fixed';

    /** A percentage of the gold value of the NET weight (the printed gold-value line). */
    case PercentOfGold = 'percent_of_gold';
}
