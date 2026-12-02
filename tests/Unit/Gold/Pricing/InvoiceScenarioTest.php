<?php

namespace Tests\Unit\Gold\Pricing;

use App\Support\Gold\Pricing\Discount;
use App\Support\Gold\Pricing\MakingCharge;
use App\Support\Gold\Pricing\RoundingPolicy;
use App\Support\Gold\Pricing\TaxBase;
use App\Support\Gold\Pricing\TaxPolicy;
use App\Support\Gold\Pricing\Wastage;
use App\Support\Gold\Purity;
use PHPUnit\Framework\TestCase;

/**
 * Whole invoices, line by line, every figure worked out by hand.
 */
class InvoiceScenarioTest extends TestCase
{
    use BuildsPriceRequests;

    public function test_a_22k_necklace_with_stones_wastage_making_discount_and_tax(): void
    {
        // gross 25.000 g, stones 1.500 g → net 23.500 g; 22K at 118,000 per bhori
        //
        //   gold        = 23.5 × 118,000 / 11.664 = 2,773,000 / 11.664
        //                 11.664 × 237,740 = 2,772,999.36; remainder 0.64 → 0.64 / 11.664 = 0.0549
        //                 = 237,740.0549                                            → 237,740.05
        //   wastage 6%  = 23.5 × 6 / 100 = 1.41 g;  1.41 × 118,000 / 11.664 = 166,380 / 11.664
        //                 11.664 × 14,264 = 166,375.296; remainder 4.704 → 0.4033
        //                 = 14,264.4033                                             → 14,264.40
        //   making      = 23.5 g × 450 per gram                                      = 10,575.00
        //   stones      =                                                              3,250.00
        //   subtotal    = 237,740.05 + 14,264.40 + 10,575.00 + 3,250.00             = 265,829.45
        //   discount    = 2,000.00 flat                       → after discount        263,829.45
        //   taxable     = (making + wastage) × 263,829.45 / 265,829.45, where making + wastage = 24,839.40
        //                 = 24,839.40 − 24,839.40 × 2,000 / 265,829.45 = 24,839.40 − 186.8822 = 24,652.5178 → 24,652.52
        //   tax 5%      = 24,652.52 × 0.05 = 1,232.626                                → 1,232.63
        //   total       = 263,829.45 + 1,232.63                                      = 265,062.08
        $q = $this->quote([
            'gross' => '25', 'stone' => '1.5', 'rate' => '118000',
            'wastage' => Wastage::percent('6'),
            'making' => MakingCharge::perGram('450'),
            'stoneCharge' => '3250',
            'discount' => Discount::fixed('2000'),
            'tax' => TaxPolicy::exclusive('5', TaxBase::MakingAndWastage),
        ]);

        $this->assertWeights([
            'gross' => '25', 'stone' => '1.5', 'net' => '23.5',
            'wastage' => '1.41', 'billable' => '24.91',
            // 23.5 × 0.9166666667 = 21.54166666745 → 21.54167
            'fine' => '21.54167',
        ], $q);
        $this->assertAmounts([
            'gold_value' => '237740.05',
            'wastage_value' => '14264.40',
            'making_charge' => '10575.00',
            'stone_charge' => '3250.00',
            'subtotal' => '265829.45',
            'discount' => '2000.00',
            'taxable_base' => '24652.52',
            'tax' => '1232.63',
            'total_before_rounding' => '265062.08',
            'round_off' => '0',
            'grand_total' => '265062.08',
        ], $q);
        // 265,062.08 / 23.5 g: 23.5 × 11,279 = 265,056.5; remainder 5.58 → 0.2374 → 11,279.2374
        $this->assertSame('11279.2374', $q->effectivePricePerGram->toString());
    }

    public function test_a_21k_bangle_with_a_final_rounding_step(): void
    {
        // 2 bhori = 1,920 point = 23.328 g of 21K at 112,320 per bhori = exactly 117.00 per point
        //
        //   gold        = 1,920 × 117                                                = 224,640.00
        //   wastage 5%  = 1.1664 g = 96 point × 117                                  =  11,232.00
        //   making      = 23.328 g × 380 per gram = 8,864.64                         =   8,864.64
        //   subtotal    = 224,640.00 + 11,232.00 + 8,864.64                          = 244,736.64
        //   discount    = 1,000.00 flat                          → after discount      243,736.64
        //   taxable     = (11,232.00 + 8,864.64) × 243,736.64 / 244,736.64
        //                 = 20,096.64 − 20,096.64 × 1,000 / 244,736.64 = 20,096.64 − 82.1154 = 20,014.5246 → 20,014.52
        //   tax 7.5%    = 20,014.52 × 0.075 = 1,501.089                              → 1,501.09
        //   total       = 243,736.64 + 1,501.09                                      = 245,237.73
        //   nearest 10  = 24,523.773 → 24,524 → 245,240.00                           round-off +2.27
        $q = $this->quote([
            'gross' => '23.328', 'rate' => '112320', 'purity' => Purity::karat(21),
            'wastage' => Wastage::percent('5'),
            'making' => MakingCharge::perGram('380'),
            'discount' => Discount::fixed('1000'),
            'tax' => TaxPolicy::exclusive('7.5', TaxBase::MakingAndWastage),
            'rounding' => new RoundingPolicy(step: '10'),
        ]);

        // fine weight: 23.328 × 0.875 = 20.412
        $this->assertWeights(['net' => '23.328', 'wastage' => '1.1664', 'billable' => '24.4944', 'fine' => '20.412'], $q);
        $this->assertAmounts([
            'gold_value' => '224640.00',
            'wastage_value' => '11232.00',
            'making_charge' => '8864.64',
            'subtotal' => '244736.64',
            'discount' => '1000.00',
            'taxable_base' => '20014.52',
            'tax' => '1501.09',
            'total_before_rounding' => '245237.73',
            'round_off' => '2.27',
            'grand_total' => '245240.00',
        ], $q);
        // 245,240 / 23.328 g: 23.328 × 10,512 = 245,223.936; remainder 16.064 → 0.6886 → 10,512.6886
        $this->assertSame('10512.6886', $q->effectivePricePerGram->toString());
    }

    public function test_a_silver_ring_the_calculator_is_metal_agnostic_the_rate_is_the_rates_of_that_purity(): void
    {
        // 3.888 g = exactly 1/3 bhori of sterling silver at 1,500 per bhori
        //   silver      = 1,500 / 3                         = 500.00
        //   making      = 300.00 flat
        //   subtotal    = 800.00;  10% off = 80.00;  total = 720.00
        //   fine silver = 3.888 × 0.925 = 3.5964 g
        $q = $this->quote([
            'gross' => '3.888', 'rate' => '1500', 'purity' => Purity::silver('0.925'),
            'making' => MakingCharge::fixed('300'),
            'discount' => Discount::percent('10'),
        ]);

        $this->assertWeights(['net' => '3.888', 'fine' => '3.5964'], $q);
        $this->assertAmounts(['gold_value' => '500.00', 'making_charge' => '300.00', 'subtotal' => '800.00', 'discount' => '80.00', 'grand_total' => '720.00'], $q);
        $this->assertSame('silver', $q->purity->metal);
        // 720 / 3.888 = 185.185185… → 185.1852
        $this->assertSame('185.1852', $q->effectivePricePerGram->toString());
    }

    public function test_a_labour_only_repair_job(): void
    {
        // nothing to weigh; a flat 1,234.56 job charge rounded to the nearest 5 → 1,235.00
        $q = $this->quote([
            'gross' => '0', 'making' => MakingCharge::fixed('1234.56'),
            'rounding' => new RoundingPolicy(step: '5'),
        ]);

        $this->assertAmounts(['subtotal' => '1234.56', 'round_off' => '0.44', 'grand_total' => '1235.00'], $q);
        $this->assertNull($q->effectivePricePerGram);
    }
}
