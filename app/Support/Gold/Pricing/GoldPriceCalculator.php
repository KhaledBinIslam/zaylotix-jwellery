<?php

declare(strict_types=1);

namespace App\Support\Gold\Pricing;

use App\Support\Gold\Weight;
use App\Support\Math\Decimal;
use App\Support\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Prices one piece of jewellery. A pure function: no database, no HTTP, no framework,
 * no config. Every number is a Decimal; there is no float and no PHP arithmetic anywhere.
 *
 * Rates are taka PER BHORI (11.664 g) for the piece's own purity.
 *
 * THE FORMULAS (each money component is rounded ONCE, from its exact value, to the
 * policy's money scale and mode — never through an intermediate rounded figure):
 *
 *   net           = gross − stone
 *   wastageWt     = none: 0 | percent p: net × p / 100 | grams g: g        (exact, never rounded)
 *   billableWt    = net + wastageWt
 *   fineWt        = net × fineness, rounded to 5 decimals                  (Purity::fineWeight)
 *
 *   goldValue     = round( net_g × rate / 11.664 )
 *   wastageValue  = round( wastageWt_g × rate / 11.664 )
 *   making        = none:               0
 *                   per_gram a:         round( net_g × a )                 — NET weight, wastage excluded
 *                   per_bhori a:        round( net_g × a / 11.664 )        — NET weight, exact bhori fraction
 *                   fixed f:            round( f )
 *                   percent_of_gold p:  round( goldValue × p / 100 )       — of the printed (rounded) goldValue line
 *   stone         = round( stoneCharge )
 *
 *   subtotal      = goldValue + wastageValue + making + stone               (sum of the rounded lines)
 *   discount      = none: 0 | fixed f: round(f) | percent p: round( subtotal × p / 100 )
 *                   and it must not exceed the subtotal
 *
 *   TAX. The discount is spread PROPORTIONALLY over the whole subtotal, so the part of the bill a
 *   tax applies to is that part's share of (subtotal − discount):
 *
 *   taxableBase   = all:                 subtotal − discount
 *                   making_and_wastage:  round( (making + wastageValue) × (subtotal − discount) / subtotal )
 *                   making_only:         round( making × (subtotal − discount) / subtotal )
 *                   (the second and third are  C × (1 − discount/subtotal)  with C the making [+ wastage];
 *                   it uses the discount amount actually granted, i.e. the rounded one)
 *   tax           = round( taxableBase × rate / 100 )                       — added on top (exclusive)
 *
 *   totalBeforeRounding = subtotal − discount + tax
 *   grandTotal          = totalBeforeRounding, or — with a final step — rounded to the nearest multiple
 *                         of the step (its own mode)
 *   roundOff            = grandTotal − totalBeforeRounding                  (negative when rounded down)
 *
 * So  subtotal − discount + tax + roundOff = grandTotal  holds exactly, and a printed invoice adds up.
 * Because each line is rounded on its own, goldValue + wastageValue can differ by a smallest unit from
 * the value of (net + wastage) priced in one go; the printed lines are the truth.
 */
final class GoldPriceCalculator
{
    /** Decimals of the informational price per gram. */
    private const EFFECTIVE_PRICE_SCALE = 4;

    private function __construct()
    {
    }

    /**
     * @throws InvalidArgumentException if the discount exceeds the subtotal
     */
    public static function quote(PriceRequest $request): PriceBreakdown
    {
        $round = $request->roundingPolicy;
        $net = $request->netWeight;
        $rate = $request->ratePerBhori;

        // 1. weights
        $wastageWeight = self::wastageWeight($request->wastage, $net);
        $billableWeight = $net->add($wastageWeight);

        // 2. gold and wastage value — from the exact weights
        $goldValue = self::valueOfWeight($net, $rate, $round);
        $wastageValue = self::valueOfWeight($wastageWeight, $rate, $round);

        // 3. making, 4. stone
        $making = self::makingCharge($request->makingCharge, $net, $goldValue, $round);
        $stone = self::money($request->stoneCharge, $round);

        // 5. subtotal — a sum of the rounded lines
        $subtotal = $goldValue->add($wastageValue)->add($making)->add($stone);

        // 6. discount
        $discount = self::discount($request->discount, $subtotal, $round);
        $afterDiscount = $subtotal->sub($discount);

        // 7. tax
        $taxPolicy = $request->taxPolicy;
        $taxableBase = self::taxableBase($taxPolicy->base, $subtotal, $afterDiscount, $making, $wastageValue, $round);
        $tax = $taxableBase->percent($taxPolicy->ratePercent, $round->moneyScale, $round->moneyMode);

        // 8. total, 9. final rounding
        $totalBeforeRounding = $afterDiscount->add($tax);
        $grandTotal = $round->step === null
            ? $totalBeforeRounding
            : $totalBeforeRounding->roundToMultiple($round->step, $round->stepMode);
        $roundOff = $grandTotal->sub($totalBeforeRounding);

        return new PriceBreakdown(
            purity: $request->purity,
            ratePerBhori: $rate,
            grossWeight: $request->grossWeight,
            stoneWeight: $request->stoneWeight,
            netWeight: $net,
            wastageWeight: $wastageWeight,
            billableWeight: $billableWeight,
            fineWeight: $request->purity->fineWeight($net),
            goldValue: $goldValue,
            wastageValue: $wastageValue,
            makingCharge: $making,
            stoneCharge: $stone,
            subtotal: $subtotal,
            discount: $discount,
            taxRatePercent: $taxPolicy->ratePercent,
            taxBase: $taxPolicy->base,
            taxableBase: $taxableBase,
            tax: $tax,
            totalBeforeRounding: $totalBeforeRounding,
            roundOff: $roundOff,
            grandTotal: $grandTotal,
            effectivePricePerGram: $net->isZero()
                ? null
                : $grandTotal->div($net->grams(), self::EFFECTIVE_PRICE_SCALE, RoundingMode::HalfUp),
            moneyScale: $round->moneyScale,
        );
    }

    // ------------------------------------------------------------------ weights

    /** The extra billable weight. Exact: a percentage of a weight is never rounded. */
    private static function wastageWeight(Wastage $wastage, Weight $net): Weight
    {
        return match ($wastage->type) {
            WastageType::None => Weight::zero(),
            WastageType::Percent => $net->mul($wastage->value->mul('0.01')),
            WastageType::Grams => Weight::fromGrams($wastage->value),
        };
    }

    // ------------------------------------------------------------------ money

    /** weight × rate-per-bhori, as taka, rounded once from the exact quotient (Decimal::div rounds from the exact remainder). */
    private static function valueOfWeight(Weight $weight, Decimal $ratePerBhori, RoundingPolicy $round): Decimal
    {
        return $weight->grams()->mul($ratePerBhori)->div(Weight::GRAMS_PER_BHORI, $round->moneyScale, $round->moneyMode);
    }

    private static function money(Decimal $amount, RoundingPolicy $round): Decimal
    {
        return $amount->round($round->moneyScale, $round->moneyMode);
    }

    private static function makingCharge(MakingCharge $making, Weight $net, Decimal $goldValue, RoundingPolicy $round): Decimal
    {
        $netGrams = $net->grams();

        return match ($making->type) {
            MakingChargeType::None => Decimal::zero(),
            MakingChargeType::PerGram => self::money($netGrams->mul($making->value), $round),
            MakingChargeType::PerBhori => $netGrams->mul($making->value)->div(Weight::GRAMS_PER_BHORI, $round->moneyScale, $round->moneyMode),
            MakingChargeType::Fixed => self::money($making->value, $round),
            MakingChargeType::PercentOfGold => $goldValue->percent($making->value, $round->moneyScale, $round->moneyMode),
        };
    }

    private static function discount(Discount $discount, Decimal $subtotal, RoundingPolicy $round): Decimal
    {
        $amount = match ($discount->type) {
            DiscountType::None => Decimal::zero(),
            DiscountType::Fixed => self::money($discount->value, $round),
            DiscountType::Percent => $subtotal->percent($discount->value, $round->moneyScale, $round->moneyMode),
        };

        if ($amount->gt($subtotal)) {
            throw new InvalidArgumentException("Discount ({$amount}) cannot exceed the subtotal ({$subtotal}).");
        }

        return $amount;
    }

    /**
     * The part of the bill the tax rate applies to, with the discount spread proportionally:
     * a component C of the subtotal S carries C × (S − D) / S, i.e. C × (1 − D/S).
     */
    private static function taxableBase(
        TaxBase $base,
        Decimal $subtotal,
        Decimal $afterDiscount,
        Decimal $making,
        Decimal $wastageValue,
        RoundingPolicy $round,
    ): Decimal {
        $component = match ($base) {
            TaxBase::All => null,
            TaxBase::MakingAndWastage => $making->add($wastageValue),
            TaxBase::MakingOnly => $making,
        };

        if ($component === null) {
            return $afterDiscount;
        }

        if ($subtotal->isZero()) {
            return Decimal::zero(); // nothing was sold, so nothing is taxable (and no discount is possible)
        }

        return $component->mul($afterDiscount)->div($subtotal, $round->moneyScale, $round->moneyMode);
    }
}
