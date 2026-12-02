<?php

namespace Tests\Unit\Inventory;

use App\Support\Gold\Pricing\MakingChargeType;
use App\Support\Gold\Pricing\WastageType;
use App\Support\Gold\ShopPricing;
use App\Support\Inventory\InvalidWeightException;
use App\Support\Inventory\ItemWeights;
use App\Support\Inventory\TagNumbers;
use App\Support\Inventory\WeightView;
use PHPUnit\Framework\TestCase;

/** Pure arithmetic; every expected figure is worked out by hand beside it. */
class ItemWeightsTest extends TestCase
{
    public function test_one_bhori_of_22k(): void
    {
        // 11.664 × 0.9166666667 = 10.6920000003888 → 10.69200
        $this->assertSame(['gross' => '11.66400', 'stone' => '0.00000', 'net' => '11.66400', 'fine' => '10.69200'], ItemWeights::compute('11.664', '0', '0.9166666667'));
    }

    public function test_stone_is_deducted_before_the_fineness(): void
    {
        // 25 − 1.25 = 23.75 ; × 0.875 = 20.78125 (exact)
        $this->assertSame('20.78125', ItemWeights::compute('25', '1.25', '0.8750000000')['fine']);
        // 10 − 2.5 = 7.5 ; 18K 0.75 → 5.625
        $this->assertSame(['10.00000', '2.50000', '7.50000', '5.62500'], array_values(ItemWeights::compute('10', '2.5', '0.75')));
    }

    public function test_the_fine_weight_rounds_half_up_at_the_fifth_decimal(): void
    {
        // net 0.00001 × 0.5 = 0.000005 → tie → up → 0.00001 ; net 0.00003 × 0.5 = 0.000015 → 0.00002
        $this->assertSame('0.00001', ItemWeights::compute('0.00002', '0.00001', '0.5')['fine']);
        $this->assertSame('0.00002', ItemWeights::compute('0.00004', '0.00001', '0.5')['fine']);
        // 24K keeps the net exactly
        $this->assertSame('3.14159', ItemWeights::compute('3.14159', '0', '1')['fine']);
    }

    public function test_traditional_units_convert_exactly_to_stored_grams(): void
    {
        // 1 bhori 2 ana 3 ratti 4 point = 11.664 + 1.458 + 0.3645 + 0.0486 = 13.5351 g
        $w = ShopPricing::weight(['mode' => 'traditional', 'bhori' => '1', 'ana' => '2', 'ratti' => '3', 'point' => '4']);
        $this->assertSame('13.53510', $w->toDatabase());
        $this->assertSame('13.53510', ItemWeights::compute($w->toDatabase(), '0', '0.9166666667')['gross']);
        // 2 bhori = 23.328 g ; 2 bhori 3 ana 4 ratti = 26.001 g
        $this->assertSame('26.00100', ShopPricing::weight(['mode' => 'traditional', 'bhori' => '2', 'ana' => '3', 'ratti' => '4'])->toDatabase());
    }

    public function test_refused_weights_name_the_field_and_the_reason(): void
    {
        $cases = [
            [['5', '5', '0.9'], 'stone_weight', 'stone_not_less_than_gross'],
            [['5', '6', '0.9'], 'stone_weight', 'stone_not_less_than_gross'],
            [['0', '0', '0.9'], 'gross_weight', 'gross_not_positive'],
            [['-1', '0', '0.9'], 'gross_weight', 'negative'],
            [['1.123456', '0', '0.9'], 'gross_weight', 'too_many_decimals'],
            [['abc', '0', '0.9'], 'gross_weight', 'not_a_number'],
            [['1e3', '0', '0.9'], 'gross_weight', 'not_a_number'],
            [['100000', '0', '0.9'], 'gross_weight', 'too_large'],
            [['5', '-1', '0.9'], 'stone_weight', 'negative'],
            [['5', '0', '1.5'], 'fineness', 'bad_fineness'],
            [['5', '0', '0'], 'fineness', 'bad_fineness'],
        ];
        foreach ($cases as [[$g, $s, $f], $field, $reason]) {
            try {
                ItemWeights::compute($g, $s, $f);
                $this->fail("{$g}/{$s}/{$f} should be refused");
            } catch (InvalidWeightException $e) {
                $this->assertSame([$field, $reason], [$e->field, $e->reason], "{$g}/{$s}/{$f}");
            }
        }
    }

    public function test_floats_are_never_accepted(): void
    {
        $this->expectException(InvalidWeightException::class);
        ItemWeights::compute(11.664, '0', '0.9');
    }

    public function test_weight_view_gives_exact_grams_and_the_jewellers_words(): void
    {
        $v = WeightView::of('23.32800');
        $this->assertSame('23.328', $v['grams']);
        $this->assertSame('2 bhori', $v['text_en']);
        $this->assertSame('2 ভরি', $v['text_bn']);
    }

    public function test_tag_numbers_are_zero_padded_to_six_digits_after_the_prefix(): void
    {
        $this->assertSame('000007', TagNumbers::format(7));
        $this->assertSame('RJ-000123', TagNumbers::format(123, 'RJ-'));
        $this->assertSame('1234567', TagNumbers::format(1234567));
    }

    public function test_the_library_enums_are_what_the_database_accepts(): void
    {
        $this->assertSame(['none', 'per_gram', 'per_bhori', 'fixed', 'percent_of_gold'], array_map(fn ($c) => $c->value, MakingChargeType::cases()));
        $this->assertSame(['none', 'percent', 'grams'], array_map(fn ($c) => $c->value, WastageType::cases()));
    }
}
