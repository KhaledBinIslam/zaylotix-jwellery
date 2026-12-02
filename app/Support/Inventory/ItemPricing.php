<?php

namespace App\Support\Inventory;

use App\Models\Item;
use App\Models\Purity as PurityModel;
use App\Models\Shop;
use App\Support\Gold\Pricing\GoldPriceCalculator;
use App\Support\Gold\Pricing\MakingCharge;
use App\Support\Gold\Pricing\PriceRequest;
use App\Support\Gold\Pricing\Wastage;
use App\Support\Gold\RateBook;
use App\Support\Gold\ShopPricing;
use App\Support\Gold\ShopPricingException;
use App\Support\Gold\Weight;
use App\Support\Tenancy;
use InvalidArgumentException;

/**
 * An ESTIMATE of what a piece would sell for at today's approved rate — never an invoice (the invoice snapshots its own
 * rate). Uses the shop's own VAT/rounding settings, the current APPROVED rate of the piece's purity for the branch that
 * holds it, and the pricing library. A rate is NEVER guessed: with none, `breakdown` is null and `reason` says why.
 *
 * `reason`: null | 'purity_missing' | 'purity_not_configured' | 'no_rate' | 'tax_not_configured' | 'invalid'
 * Weights are returned whenever the purity is usable, even with no rate.
 */
final class ItemPricing
{
    /** @return array{breakdown: ?array, reason: ?string, rate: ?array, weights: ?array, message: ?string} */
    public static function estimate(Item $item): array
    {
        $out = ['breakdown' => null, 'reason' => null, 'rate' => null, 'weights' => null, 'message' => null];
        $shop = Tenancy::shop();

        $purity = PurityModel::find($item->purity_id);
        if (! $purity) {
            return [...$out, 'reason' => 'purity_missing'];
        }
        if (! $purity->isConfigured()) {
            return [...$out, 'reason' => 'purity_not_configured'];
        }

        try {
            $gross = (string) $item->gross_weight;
            $stone = (string) ($item->stone_weight ?? '0');
            $w = ItemWeights::compute($gross, $stone, $purity->fineness);
            // a stored piece shows the fine weight it was stocked with (the snapshot), not today's fineness
            $fine = $item->exists ? (string) $item->fine_weight : $w['fine'];
            $out['weights'] = [
                'gross' => WeightView::of($w['gross']), 'stone' => WeightView::of($w['stone']),
                'net' => WeightView::of($w['net']), 'fine' => WeightView::of($fine),
            ];
        } catch (InvalidWeightException) {
            return [...$out, 'reason' => 'invalid'];
        }

        $holder = $item->exists ? Shop::withoutGlobalScopes()->find($item->shop_id) : $shop;
        $rate = RateBook::current($purity, $holder?->isBranch() ? $holder->id : null);
        if (! $rate) {
            return [...$out, 'reason' => 'no_rate'];
        }

        try {
            $price = GoldPriceCalculator::quote(new PriceRequest(
                grossWeight: Weight::fromGrams($w['gross']),
                purity: $purity->toValue(),
                ratePerBhori: $rate->rate_per_bhori,
                stoneWeight: Weight::fromGrams($w['stone']),
                wastage: match ($item->wastage_type) {
                    'percent' => Wastage::percent($item->wastage_value),
                    'grams' => Wastage::grams($item->wastage_value),
                    default => Wastage::none(),
                },
                makingCharge: match ($item->making_type) {
                    'per_gram' => MakingCharge::perGram($item->making_value),
                    'per_bhori' => MakingCharge::perBhori($item->making_value),
                    'fixed' => MakingCharge::fixed($item->making_value),
                    'percent_of_gold' => MakingCharge::percentOfGold($item->making_value),
                    default => MakingCharge::none(),
                },
                stoneCharge: (string) ($item->stone_charge ?? '0'),
                taxPolicy: ShopPricing::taxPolicy($shop),
                roundingPolicy: ShopPricing::rounding($shop),
            ));
        } catch (ShopPricingException $e) {
            return [...$out, 'reason' => 'tax_not_configured', 'message' => $e->getMessage()];
        } catch (InvalidArgumentException) {
            return [...$out, 'reason' => 'invalid'];
        }

        return [...$out, 'breakdown' => $price->toArray(), 'rate' => [
            'per_bhori' => $rate->rate_per_bhori, 'per_gram' => RateBook::perGram($rate->rate_per_bhori),
            'effective_at' => $rate->effective_at->format('d M Y, h:i A'), 'branch_id' => $rate->branch_id,
        ]];
    }
}
