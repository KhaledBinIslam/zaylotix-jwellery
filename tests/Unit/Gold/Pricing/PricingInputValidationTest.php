<?php

namespace Tests\Unit\Gold\Pricing;

use App\Support\Gold\Pricing\Discount;
use App\Support\Gold\Pricing\DiscountType;
use App\Support\Gold\Pricing\MakingCharge;
use App\Support\Gold\Pricing\MakingChargeType;
use App\Support\Gold\Pricing\PriceRequest;
use App\Support\Gold\Pricing\RoundingPolicy;
use App\Support\Gold\Pricing\TaxBase;
use App\Support\Gold\Pricing\TaxPolicy;
use App\Support\Gold\Pricing\Wastage;
use App\Support\Gold\Pricing\WastageType;
use App\Support\Gold\Purity;
use App\Support\Gold\Weight;
use App\Support\Math\Decimal;
use App\Support\Math\RoundingMode;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What may and may not be put into a price request. Invalid input must fail loudly at construction:
 * money software that "fixes" a negative making charge or a float rate is hiding a bug.
 */
class PricingInputValidationTest extends TestCase
{
    use BuildsPriceRequests;

    public static function rejectedInputs(): array
    {
        $w = fn (string $g) => Weight::fromGrams($g);
        $request = fn (array $o = []) => new PriceRequest(...($o + ['grossWeight' => $w('10'), 'purity' => Purity::karat(22), 'ratePerBhori' => '118000']));

        return [
            // wastage
            'wastage percent: negative' => [fn () => Wastage::percent('-0.01')],
            'wastage percent: float' => [fn () => Wastage::percent(2.5)],
            'wastage percent: garbage' => [fn () => Wastage::percent('abc')],
            'wastage grams: negative' => [fn () => Wastage::grams('-0.001')],
            'wastage grams: a negative Weight' => [fn () => Wastage::grams($w('-1'))],
            'wastage grams: float' => [fn () => Wastage::grams(0.5)],
            // making charge: every type refuses a negative or a float
            'making per gram: negative' => [fn () => MakingCharge::perGram('-1')],
            'making per bhori: negative' => [fn () => MakingCharge::perBhori('-1')],
            'making fixed: negative' => [fn () => MakingCharge::fixed('-1')],
            'making percent of gold: negative' => [fn () => MakingCharge::percentOfGold('-1')],
            'making per gram: float' => [fn () => MakingCharge::perGram(450.5)],
            'making per bhori: float' => [fn () => MakingCharge::perBhori(6000.0)],
            'making fixed: float' => [fn () => MakingCharge::fixed(7500.0)],
            'making percent of gold: float' => [fn () => MakingCharge::percentOfGold(12.5)],
            // discount
            'discount fixed: negative' => [fn () => Discount::fixed('-1')],
            'discount fixed: float' => [fn () => Discount::fixed(100.0)],
            'discount percent: negative' => [fn () => Discount::percent('-1')],
            'discount percent: above 100' => [fn () => Discount::percent('100.01')],
            'discount percent: float' => [fn () => Discount::percent(5.0)],
            // tax
            'tax rate: negative' => [fn () => TaxPolicy::exclusive('-5')],
            'tax rate: float' => [fn () => TaxPolicy::exclusive(7.5)],
            'tax rate: garbage' => [fn () => TaxPolicy::exclusive('five percent')],
            // rounding policy
            'rounding: negative scale' => [fn () => new RoundingPolicy(moneyScale: -1)],
            'rounding: scale above the ceiling' => [fn () => new RoundingPolicy(moneyScale: 9)],
            'rounding: zero step' => [fn () => new RoundingPolicy(step: 0)],
            'rounding: negative step' => [fn () => new RoundingPolicy(step: '-5')],
            'rounding: float step' => [fn () => new RoundingPolicy(step: 10.0)],
            'rounding: step finer than the money scale' => [fn () => new RoundingPolicy(moneyScale: 2, step: '0.005')],
            'rounding: fractional step with a scale of zero' => [fn () => new RoundingPolicy(moneyScale: 0, step: '0.5')],
            // the request
            'request: negative gross weight' => [fn () => $request(['grossWeight' => $w('-1')])],
            'request: negative stone weight' => [fn () => $request(['stoneWeight' => $w('-0.1')])],
            'request: stone heavier than gross' => [fn () => $request(['stoneWeight' => $w('10.00001')])],
            'request: zero rate' => [fn () => $request(['ratePerBhori' => '0'])],
            'request: negative rate' => [fn () => $request(['ratePerBhori' => '-118000'])],
            'request: float rate' => [fn () => $request(['ratePerBhori' => 118000.0])],
            'request: garbage rate' => [fn () => $request(['ratePerBhori' => '118,000'])],
            'request: blank rate' => [fn () => $request(['ratePerBhori' => ''])],
            'request: null rate' => [fn () => $request(['ratePerBhori' => null])],
            'request: negative stone charge' => [fn () => $request(['stoneCharge' => '-1'])],
            'request: float stone charge' => [fn () => $request(['stoneCharge' => 3250.5])],
        ];
    }

    #[DataProvider('rejectedInputs')]
    public function test_invalid_input_is_rejected_with_an_invalid_argument_exception(Closure $build): void
    {
        $this->expectException(InvalidArgumentException::class);
        $build();
    }

    // ------------------------------------------------------------------ accepted boundary values

    public function test_zero_is_a_valid_amount_everywhere(): void
    {
        $this->assertTrue(Wastage::percent('0')->value->isZero());
        $this->assertTrue(Wastage::grams('0')->value->isZero());
        $this->assertTrue(MakingCharge::perGram('0')->value->isZero());
        $this->assertTrue(MakingCharge::fixed('0')->value->isZero());
        $this->assertTrue(Discount::fixed('0')->value->isZero());
        $this->assertTrue(Discount::percent('0')->value->isZero());
        $this->assertTrue(TaxPolicy::exclusive('0')->isZeroRated());
        $this->assertSame('0', $this->request(['stoneCharge' => '0'])->stoneCharge->toString());
    }

    public function test_a_discount_of_exactly_100_percent_is_valid(): void
    {
        $this->assertSame('100', Discount::percent('100')->value->toString());
        $this->assertSame('100', Discount::percent(100)->value->toString());
    }

    public function test_money_and_percentages_are_accepted_as_strings_ints_or_decimals(): void
    {
        $this->assertSame('118000', $this->request(['rate' => '118000'])->ratePerBhori->toString());
        $this->assertSame('118000', $this->request(['rate' => 118000])->ratePerBhori->toString());
        $this->assertSame('118000.5', $this->request(['rate' => Decimal::of('118000.50')])->ratePerBhori->toString());
        $this->assertSame('7.5', Wastage::percent(Decimal::of('7.50'))->value->toString());
        $this->assertSame('5', TaxPolicy::exclusive(5)->ratePercent->toString());
    }

    public function test_a_tax_rate_has_no_built_in_upper_limit(): void
    {
        // the rate is a per-shop setting; this library does not decide what a "sane" rate is
        $this->assertSame('250', TaxPolicy::exclusive('250')->ratePercent->toString());
    }

    public function test_a_stone_exactly_as_heavy_as_the_piece_is_valid_at_the_request_level(): void
    {
        $r = $this->request(['gross' => '5', 'stone' => '5']);

        $this->assertTrue($r->netWeight->isZero());
    }

    // ------------------------------------------------------------------ defaults and derived values

    public function test_a_request_with_only_the_required_parts_prices_just_the_gold(): void
    {
        $r = new PriceRequest(Weight::fromBhori(1), Purity::karat(22), '118000');

        $this->assertTrue($r->stoneWeight->isZero());
        $this->assertSame(WastageType::None, $r->wastage->type);
        $this->assertSame(MakingChargeType::None, $r->makingCharge->type);
        $this->assertTrue($r->stoneCharge->isZero());
        $this->assertSame(DiscountType::None, $r->discount->type);
        $this->assertTrue($r->taxPolicy->isZeroRated(), 'there is no default tax rate');
        $this->assertSame(2, $r->roundingPolicy->moneyScale);
        $this->assertSame(RoundingMode::HalfUp, $r->roundingPolicy->moneyMode);
        $this->assertNull($r->roundingPolicy->step);
    }

    public function test_the_net_weight_of_a_request_is_gross_minus_stone(): void
    {
        $r = $this->request(['gross' => '25', 'stone' => '1.5']);

        $this->assertSame('23.5', $r->netWeight->grams()->toString());
    }

    public function test_value_objects_remember_their_type_and_value(): void
    {
        $this->assertSame(WastageType::Percent, Wastage::percent('8')->type);
        $this->assertSame('8', Wastage::percent('8')->value->toString());
        $this->assertSame(WastageType::Grams, Wastage::grams('0.5')->type);
        $this->assertSame('0.729', Wastage::grams(Weight::fromAna(1))->value->toString(), 'a Weight is taken in grams');

        $this->assertSame(MakingChargeType::PerGram, MakingCharge::perGram('450')->type);
        $this->assertSame(MakingChargeType::PerBhori, MakingCharge::perBhori('6000')->type);
        $this->assertSame(MakingChargeType::Fixed, MakingCharge::fixed('7500')->type);
        $this->assertSame(MakingChargeType::PercentOfGold, MakingCharge::percentOfGold('12')->type);
        $this->assertSame(MakingChargeType::None, MakingCharge::none()->type);

        $this->assertSame(DiscountType::Fixed, Discount::fixed('100')->type);
        $this->assertSame(DiscountType::Percent, Discount::percent('5')->type);
        $this->assertSame(DiscountType::None, Discount::none()->type);

        $tax = TaxPolicy::exclusive('7.5', TaxBase::MakingOnly);
        $this->assertSame('7.5', $tax->ratePercent->toString());
        $this->assertSame(TaxBase::MakingOnly, $tax->base);
        $this->assertSame(TaxBase::All, TaxPolicy::exclusive('5')->base, 'the base defaults to everything');
    }

    public function test_the_enum_values_are_the_stable_names_used_for_storage_and_json(): void
    {
        $this->assertSame(['none', 'percent', 'grams'], array_column(WastageType::cases(), 'value'));
        $this->assertSame(['none', 'per_gram', 'per_bhori', 'fixed', 'percent_of_gold'], array_column(MakingChargeType::cases(), 'value'));
        $this->assertSame(['none', 'fixed', 'percent'], array_column(DiscountType::cases(), 'value'));
        $this->assertSame(['all', 'making_and_wastage', 'making_only'], array_column(TaxBase::cases(), 'value'));
    }

    public function test_rounding_policy_accepts_a_step_given_as_int_string_or_decimal(): void
    {
        $this->assertSame('10', (new RoundingPolicy(step: 10))->step->toString());
        $this->assertSame('0.5', (new RoundingPolicy(step: '0.50'))->step->toString());
        $this->assertSame('5', (new RoundingPolicy(step: Decimal::of(5)))->step->toString());
        $this->assertSame('0.05', (new RoundingPolicy(moneyScale: 2, step: '0.05'))->step->toString());
        $this->assertSame('0.005', (new RoundingPolicy(moneyScale: 3, step: '0.005'))->step->toString());
    }

    public function test_the_rounding_policy_default_matches_the_documented_defaults(): void
    {
        $p = RoundingPolicy::default();

        $this->assertSame(2, $p->moneyScale);
        $this->assertSame(RoundingMode::HalfUp, $p->moneyMode);
        $this->assertNull($p->step);
        $this->assertSame(RoundingMode::HalfUp, $p->stepMode);
    }
}
