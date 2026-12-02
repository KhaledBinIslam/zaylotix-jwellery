<?php

declare(strict_types=1);

namespace App\Support\Gold\Pricing;

/**
 * Which part of the bill a tax applies to. Which one a shop uses is a tenant
 * setting (it depends on how that shop is registered), so the calculator
 * hard-codes none of them as "the" rule.
 *
 * In every case the discount is first SPREAD PROPORTIONALLY over the whole
 * subtotal; see GoldPriceCalculator for the exact formula.
 */
enum TaxBase: string
{
    /** Everything after discount: subtotal − discount. */
    case All = 'all';

    /** The making charge and the wastage value (after their share of the discount). */
    case MakingAndWastage = 'making_and_wastage';

    /** The making charge only (after its share of the discount). */
    case MakingOnly = 'making_only';
}
