<?php

namespace Tests\Unit\Mortgage;

use App\Support\Math\Decimal;
use App\Support\Math\RoundingMode;
use App\Support\Mortgage\AllocationOrder;
use App\Support\Mortgage\Capitalization;
use App\Support\Mortgage\DayCount;
use App\Support\Mortgage\InterestMethod;
use App\Support\Mortgage\InterestPolicy;
use Error;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

class InterestPolicyTest extends MortgageTestCase
{
    // ------------------------------------------------------------------ the two day-count formulas

    public static function formulas(): array
    {
        $simple = [InterestMethod::SimpleOnOutstanding, '2', null];
        $flat = [InterestMethod::FlatOnOriginal, '2', null];
        $fixed = [InterestMethod::FixedPerMonth, null, '1000'];

        return [
            // thirty_day_month: base × m × days / 3000
            'thirty: 50000 @2% x 45d = 50000×2×45/3000 = 4,500,000/3000 = 1500' => [...$simple, DayCount::ThirtyDayMonth, '50000', 45, '1500.00'],
            'thirty: 50000 @2% x 30d = 3,000,000/3000 = 1000' => [...$simple, DayCount::ThirtyDayMonth, '50000', 30, '1000.00'],
            'thirty: one day = 100,000/3000 = 33.3333 -> 33.33' => [...$simple, DayCount::ThirtyDayMonth, '50000', 1, '33.33'],
            'thirty: flat uses the same formula on its base' => [...$flat, DayCount::ThirtyDayMonth, '50000', 45, '1500.00'],
            'thirty: fractional rate 10000 @2.5% x 30d = 750,000/3000 = 250' => [InterestMethod::SimpleOnOutstanding, '2.5', null, DayCount::ThirtyDayMonth, '10000', 30, '250.00'],
            'thirty: fixed 1000/month x 45d = 1000×45/30 = 1500' => [...$fixed, DayCount::ThirtyDayMonth, '1000', 45, '1500.00'],
            'thirty: a year of 365 days = 50000×2×365/3000 = 36,500,000/3000 = 12166.667 -> 12166.67' => [...$simple, DayCount::ThirtyDayMonth, '50000', 365, '12166.67'],

            // actual_365: base × m × 12 × days / 36500
            'actual: 50000 @2% x 45d = 50000×2×12×45/36500 = 54,000,000/36500 = 1479.452 -> 1479.45' => [...$simple, DayCount::Actual365, '50000', 45, '1479.45'],
            'actual: fixed 1000/month x 45d = 1000×12×45/365 = 540,000/365 = 1479.452 -> 1479.45' => [...$fixed, DayCount::Actual365, '1000', 45, '1479.45'],
            'actual: 365 days = exactly 12 months = 50000×2×12×365/36500 = 12000' => [...$simple, DayCount::Actual365, '50000', 365, '12000.00'],

            // degenerate inputs
            'zero days earns nothing' => [...$simple, DayCount::ThirtyDayMonth, '50000', 0, '0.00'],
            'negative days earn nothing' => [...$simple, DayCount::ThirtyDayMonth, '50000', -3, '0.00'],
            'zero base earns nothing' => [...$simple, DayCount::ThirtyDayMonth, '0', 30, '0.00'],
        ];
    }

    #[DataProvider('formulas')]
    public function test_interest_for_follows_the_documented_formulas(InterestMethod $method, ?string $rate, ?string $fixed, DayCount $dayCount, string $base, int $days, string $expected): void
    {
        $overrides = ['method' => $method, 'dayCount' => $dayCount, 'monthlyRatePercent' => $rate, 'fixedMonthlyAmount' => $fixed];
        $policy = self::policy(...array_filter($overrides, fn ($v) => $v !== null));

        $this->assertSame($expected, $policy->interestFor(Decimal::of($base), $days)->toScale(2));
    }

    // ------------------------------------------------------------------ rounding

    public static function ties(): array
    {
        // 5 @1% for 3 days = 5×1×3/3000 = 15/3000 = 0.005 exactly: a tie at 2 decimals
        return [
            'half up goes away from zero' => [RoundingMode::HalfUp, '0.01'],
            'half even goes to the even neighbour (0.00)' => [RoundingMode::HalfEven, '0.00'],
            'half down goes toward zero' => [RoundingMode::HalfDown, '0.00'],
            'down truncates' => [RoundingMode::Down, '0.00'],
            'up rounds any remainder up' => [RoundingMode::Up, '0.01'],
            'floor' => [RoundingMode::Floor, '0.00'],
            'ceiling' => [RoundingMode::Ceiling, '0.01'],
        ];
    }

    #[DataProvider('ties')]
    public function test_every_rounding_mode_on_an_exact_half_paisa(RoundingMode $mode, string $expected): void
    {
        $policy = self::policy(monthlyRatePercent: '1', roundingMode: $mode);

        $this->assertSame($expected, $policy->interestFor(Decimal::of('5'), 3)->toScale(2));
    }

    public function test_rounding_is_half_up_at_two_decimals_by_default(): void
    {
        $policy = self::policy(monthlyRatePercent: '1');

        $this->assertSame(RoundingMode::HalfUp, $policy->roundingMode);
        $this->assertSame(2, $policy->roundingScale);
        // 5 @1% for 2 days = 10/3000 = 0.00333 -> below the half paisa -> 0.00 ; for 3 days the tie goes up
        $this->assertSame('0.00', $policy->interestFor(Decimal::of('5'), 2)->toScale(2));
        $this->assertSame('0.01', $policy->interestFor(Decimal::of('5'), 3)->toScale(2));
    }

    public function test_rounding_scale_is_a_parameter(): void
    {
        // 50000 @2% for 1 day = 100,000/3000 = 33.3333...
        $this->assertSame('33', self::policy(roundingScale: 0)->interestFor(Decimal::of('50000'), 1)->toScale(0));
        $this->assertSame('34', self::policy(roundingScale: 0, roundingMode: RoundingMode::Up)->interestFor(Decimal::of('50000'), 1)->toScale(0));
        $this->assertSame('33.333', self::policy(roundingScale: 3)->interestFor(Decimal::of('50000'), 1)->toScale(3));
    }

    // ------------------------------------------------------------------ defaults and validation

    public function test_only_the_neutral_settings_have_defaults(): void
    {
        $policy = self::policy();

        $this->assertSame(Capitalization::None, $policy->capitalization, 'capitalisation must be OFF unless asked for');
        $this->assertSame(0, $policy->minimumChargeDays);
        $this->assertSame(0, $policy->graceDays);
        $this->assertSame(2, $policy->roundingScale);
        $this->assertSame(RoundingMode::HalfUp, $policy->roundingMode);
    }

    public function test_method_day_count_and_allocation_have_no_default(): void
    {
        // the commercial terms must be stated: leaving out the allocation order is an error, not a guess
        $this->expectException(\ArgumentCountError::class);
        new InterestPolicy(method: InterestMethod::SimpleOnOutstanding, dayCount: DayCount::ThirtyDayMonth, monthlyRatePercent: '2'); // @phpstan-ignore-line
    }

    public function test_the_interest_rate_has_no_default(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InterestPolicy(InterestMethod::SimpleOnOutstanding, DayCount::ThirtyDayMonth, AllocationOrder::InterestFirst);
    }

    public static function invalidPolicies(): array
    {
        $base = ['method' => InterestMethod::SimpleOnOutstanding, 'dayCount' => DayCount::ThirtyDayMonth, 'allocation' => AllocationOrder::InterestFirst, 'monthlyRatePercent' => '2'];

        return [
            'simple without a rate' => [array_merge($base, ['monthlyRatePercent' => null])],
            'flat without a rate' => [array_merge($base, ['method' => InterestMethod::FlatOnOriginal, 'monthlyRatePercent' => null])],
            'fixed without an amount' => [array_merge($base, ['method' => InterestMethod::FixedPerMonth, 'monthlyRatePercent' => null])],
            'negative rate' => [array_merge($base, ['monthlyRatePercent' => '-1'])],
            'negative fixed amount' => [array_merge($base, ['method' => InterestMethod::FixedPerMonth, 'monthlyRatePercent' => null, 'fixedMonthlyAmount' => '-5'])],
            'a float rate is refused, as everywhere' => [array_merge($base, ['monthlyRatePercent' => 2.5])],
            'a garbage rate' => [array_merge($base, ['monthlyRatePercent' => 'two percent'])],
            'negative minimum charge days' => [array_merge($base, ['minimumChargeDays' => -1])],
            'negative grace days' => [array_merge($base, ['graceDays' => -1])],
            'rounding scale above 8' => [array_merge($base, ['roundingScale' => 9])],
            'negative rounding scale' => [array_merge($base, ['roundingScale' => -1])],
        ];
    }

    #[DataProvider('invalidPolicies')]
    public function test_invalid_policies_are_rejected(array $args): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InterestPolicy(...$args);
    }

    public function test_the_parameter_a_method_does_not_use_is_dropped(): void
    {
        $fixed = self::policy(method: InterestMethod::FixedPerMonth, monthlyRatePercent: '9', fixedMonthlyAmount: '1500');
        $this->assertNull($fixed->monthlyRatePercent);
        $this->assertSame('1500', $fixed->fixedMonthlyAmount->toString());

        $simple = self::policy(method: InterestMethod::SimpleOnOutstanding, fixedMonthlyAmount: '1500');
        $this->assertNull($simple->fixedMonthlyAmount);
        $this->assertSame('2', $simple->monthlyRatePercent->toString());
    }

    public function test_a_policy_is_immutable(): void
    {
        $policy = self::policy();

        $this->expectException(Error::class);
        $policy->graceDays = 10; // @phpstan-ignore-line
    }

    // ------------------------------------------------------------------ which amount the interest is charged on

    public function test_accrual_base_per_method(): void
    {
        $outstanding = Decimal::of('30000');
        $flatBase = Decimal::of('50000');

        $this->assertSame('30000', self::policy()->accrualBase($outstanding, $flatBase)->toString(), 'simple follows the outstanding principal');
        $this->assertSame('50000', self::policy(method: InterestMethod::FlatOnOriginal)->accrualBase($outstanding, $flatBase)->toString(), 'flat ignores repayments');
        $this->assertSame('1000', self::policy(method: InterestMethod::FixedPerMonth)->accrualBase($outstanding, $flatBase)->toString(), 'fixed ignores the principal');

        foreach ([InterestMethod::SimpleOnOutstanding, InterestMethod::FlatOnOriginal, InterestMethod::FixedPerMonth] as $method) {
            $this->assertTrue(self::policy(method: $method)->accrualBase(Decimal::zero(), $flatBase)->isZero(), "{$method->value}: nothing outstanding means nothing accrues");
        }
    }

    // ------------------------------------------------------------------ persistence round trip

    public function test_policy_survives_an_array_round_trip(): void
    {
        $policies = [
            self::policy(),
            self::policy(method: InterestMethod::FlatOnOriginal, monthlyRatePercent: '3.5', dayCount: DayCount::Actual365, allocation: AllocationOrder::PrincipalFirst, minimumChargeDays: 15, graceDays: 7, capitalization: Capitalization::Monthly, roundingScale: 0, roundingMode: RoundingMode::HalfEven),
            self::policy(method: InterestMethod::FixedPerMonth, fixedMonthlyAmount: '1234.50'),
        ];

        foreach ($policies as $policy) {
            $copy = InterestPolicy::fromArray($policy->toArray());
            $this->assertEquals($policy, $copy);
            $this->assertSame($policy->toArray(), $copy->toArray());
            $this->assertSame($policy->toArray(), InterestPolicy::fromArray(json_decode(json_encode($policy->toArray()), true))->toArray(), 'JSON round trip');
        }
    }

    public function test_from_array_uses_neutral_defaults_for_optional_keys_only(): void
    {
        $policy = InterestPolicy::fromArray(['method' => 'simple_on_outstanding', 'day_count' => 'actual_365', 'allocation' => 'principal_first', 'monthly_rate_percent' => '2']);

        $this->assertSame(Capitalization::None, $policy->capitalization);
        $this->assertSame(0, $policy->minimumChargeDays);
        $this->assertSame(0, $policy->graceDays);
        $this->assertSame(2, $policy->roundingScale);
        $this->assertSame(RoundingMode::HalfUp, $policy->roundingMode);
    }

    public static function brokenArrays(): array
    {
        $ok = ['method' => 'simple_on_outstanding', 'day_count' => 'thirty_day_month', 'allocation' => 'interest_first', 'monthly_rate_percent' => '2'];

        return [
            'method missing' => [array_diff_key($ok, ['method' => 1])],
            'day_count missing' => [array_diff_key($ok, ['day_count' => 1])],
            'allocation missing' => [array_diff_key($ok, ['allocation' => 1])],
            'unknown method' => [array_merge($ok, ['method' => 'compound_daily'])],
            'unknown capitalization' => [array_merge($ok, ['capitalization' => 'weekly'])],
            'rate missing for a rate method' => [array_diff_key($ok, ['monthly_rate_percent' => 1])],
            'non-numeric grace days' => [array_merge($ok, ['grace_days' => 'a few'])],
            'fractional rounding scale' => [array_merge($ok, ['rounding_scale' => '2.5'])],
        ];
    }

    #[DataProvider('brokenArrays')]
    public function test_from_array_rejects_incomplete_or_invalid_data(array $data): void
    {
        $this->expectException(InvalidArgumentException::class);
        InterestPolicy::fromArray($data);
    }
}
