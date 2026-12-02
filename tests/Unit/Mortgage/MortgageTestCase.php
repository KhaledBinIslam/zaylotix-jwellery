<?php

namespace Tests\Unit\Mortgage;

use App\Support\Math\Decimal;
use App\Support\Mortgage\AllocationOrder;
use App\Support\Mortgage\DayCount;
use App\Support\Mortgage\InterestMethod;
use App\Support\Mortgage\InterestPolicy;
use App\Support\Mortgage\MortgageAccount;
use App\Support\Mortgage\MortgageEvent;
use App\Support\Mortgage\Statement;
use PHPUnit\Framework\TestCase;

/**
 * Shared helpers. Conventions used by every fixture unless a test says otherwise:
 *
 *   policy   simple_on_outstanding, 2% per month, thirty_day_month, interest_first
 *   account  principal 50000.00, 2026-01-01 -> 2026-07-01
 *
 * Calendar facts the hand-calculations rely on (2026 is not a leap year; start 1 Jan inclusive):
 *   1 Jan -> 31 Jan = 30 days   -> 1 Feb = 31   -> 15 Feb = 45   -> 1 Mar = 59   -> 2 Mar = 60
 *   -> 1 Apr = 90   -> 1 May = 120   -> 1 Jun = 151   -> 1 Jul = 181
 */
abstract class MortgageTestCase extends TestCase
{
    /**
     * @param  mixed  ...$overrides  any InterestPolicy constructor argument, by name
     */
    protected static function policy(mixed ...$overrides): InterestPolicy
    {
        $args = array_merge([
            'method' => InterestMethod::SimpleOnOutstanding,
            'dayCount' => DayCount::ThirtyDayMonth,
            'allocation' => AllocationOrder::InterestFirst,
            'monthlyRatePercent' => '2',
        ], $overrides);

        if ($args['method'] === InterestMethod::FixedPerMonth && ! array_key_exists('fixedMonthlyAmount', $args)) {
            $args['fixedMonthlyAmount'] = '1000';
        }

        return new InterestPolicy(...$args);
    }

    /** @param  list<MortgageEvent>  $events */
    protected static function account(?InterestPolicy $policy = null, string $principal = '50000', string $start = '2026-01-01', string $maturity = '2026-07-01', array $events = []): MortgageAccount
    {
        return new MortgageAccount($principal, $start, $maturity, $policy ?? self::policy(), $events);
    }

    protected static function money(Decimal $value): string
    {
        return $value->toScale(2);
    }

    /**
     * Assert the five headline balances, all spelled out by hand in the calling test.
     */
    protected function assertBalances(Statement $s, string $principal, string $accrued, string $paid, string $due, string $payable, string $context = ''): void
    {
        $this->assertSame($principal, self::money($s->principalOutstanding), trim("{$context} principalOutstanding"));
        $this->assertSame($accrued, self::money($s->interestAccrued), trim("{$context} interestAccrued"));
        $this->assertSame($paid, self::money($s->interestPaid), trim("{$context} interestPaid"));
        $this->assertSame($due, self::money($s->interestDue), trim("{$context} interestDue"));
        $this->assertSame($payable, self::money($s->totalPayableToRedeem), trim("{$context} totalPayableToRedeem"));
    }
}
