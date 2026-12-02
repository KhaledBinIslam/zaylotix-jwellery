<?php

namespace Tests\Unit\Mortgage;

use App\Support\Math\Decimal;
use App\Support\Mortgage\AllocationOrder;
use App\Support\Mortgage\DayCount;
use App\Support\Mortgage\InterestMethod;
use App\Support\Mortgage\InvalidEventException;
use App\Support\Mortgage\MortgageAccount;
use App\Support\Mortgage\MortgageStatus;
use App\Support\Mortgage\OverpaymentException;
use App\Support\Mortgage\PaymentEvent;
use App\Support\Mortgage\PrincipalIncreaseEvent;
use App\Support\Mortgage\RenewalEvent;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * minimumChargeDays: "if interest is computed for fewer days it is charged as this many days".
 *
 * Fixtures: 50000 @2% a month (thirty-day), 1 Jan 2026, minimum 15 days.
 *   a day of interest      = 50000×2/3000 = 33.3333
 *   the minimum (15 days)  = 50000×2×15/3000 = 1,500,000/3000 = 500.00
 * Inside the first 15 days the accrued interest is the larger of what has accrued and 500.00; the
 * window ends on 16 Jan (1 Jan + 15 days, exclusive).
 */
class MinimumChargeTest extends MortgageTestCase
{
    private static function minimum15(mixed ...$overrides): MortgageAccount
    {
        return self::account(self::policy(...array_merge(['minimumChargeDays' => 15], $overrides)));
    }

    public static function aroundTheWindow(): array
    {
        return [
            // date, days, accrued, of which minimum-charge adjustment
            'the start date: nothing accrued, the full minimum is shown' => ['2026-01-01', 0, '500.00', '500.00'],
            // 3 days = 50000×2×3/3000 = 100.00 ; 500.00 − 100.00 = 400.00
            'day 3' => ['2026-01-04', 3, '500.00', '400.00'],
            // 14 days = 1,400,000/3000 = 466.667 -> 466.67 ; 500.00 − 466.67 = 33.33
            'day 14, the last day inside' => ['2026-01-15', 14, '500.00', '33.33'],
            // 15 days = 1,500,000/3000 = 500.00 : exactly the minimum, no adjustment
            'day 15, exactly the minimum' => ['2026-01-16', 15, '500.00', '0.00'],
            // 16 days = 1,600,000/3000 = 533.333 -> 533.33
            'day 16, the first day beyond' => ['2026-01-17', 16, '533.33', '0.00'],
            // 20 days = 2,000,000/3000 = 666.667 -> 666.67
            'day 20' => ['2026-01-21', 20, '666.67', '0.00'],
        ];
    }

    #[DataProvider('aroundTheWindow')]
    public function test_interest_is_floored_at_the_minimum_inside_the_window_only(string $asOf, int $days, string $accrued, string $adjustment): void
    {
        $s = self::minimum15()->statement($asOf);

        $this->assertSame($days, $s->daysElapsed);
        $this->assertSame($accrued, self::money($s->interestAccrued));
        $this->assertSame($adjustment, self::money($s->minimumChargeAdjustment));
        $this->assertSame($accrued, self::money($s->interestDue));
        // payable = 50000 principal + the interest due
        $this->assertSame(self::money(Decimal::of('50000')->add($accrued)), self::money($s->totalPayableToRedeem));
    }

    public function test_the_adjustment_is_part_of_accrued_interest_and_is_not_a_segment(): void
    {
        // day 3: one real segment of 3 days = 100.00 ; the adjustment is 400.00 ; accrued = 100.00 + 400.00
        $s = self::minimum15()->statement('2026-01-04');

        $this->assertCount(1, $s->segments);
        $this->assertSame('100.00', self::money($s->segments[0]->interest));
        $this->assertSame('500.00', self::money($s->segments[0]->interest->add($s->minimumChargeAdjustment)));
        $this->assertSame('500.00', self::money($s->interestAccrued));
    }

    public function test_no_minimum_by_default(): void
    {
        $s = self::account()->statement('2026-01-04');

        $this->assertSame('100.00', self::money($s->interestAccrued));
        $this->assertSame('0.00', self::money($s->minimumChargeAdjustment));
    }

    public static function everyMethod(): array
    {
        return [
            // simple / flat: 3d = 100.00, minimum 500.00
            'simple' => [InterestMethod::SimpleOnOutstanding, DayCount::ThirtyDayMonth, '100.00', '500.00', '400.00'],
            'flat' => [InterestMethod::FlatOnOriginal, DayCount::ThirtyDayMonth, '100.00', '500.00', '400.00'],
            // fixed 1000 a month: 3d = 1000×3/30 = 100.00 ; minimum 15d = 1000×15/30 = 500.00
            'fixed' => [InterestMethod::FixedPerMonth, DayCount::ThirtyDayMonth, '100.00', '500.00', '400.00'],
            // actual/365: 3d = 50000×2×12×3/36500 = 3,600,000/36500 = 98.630 -> 98.63
            //             15d = 50000×2×12×15/36500 = 18,000,000/36500 = 493.151 -> 493.15 ; adjustment 493.15 − 98.63 = 394.52
            'simple, actual/365' => [InterestMethod::SimpleOnOutstanding, DayCount::Actual365, '98.63', '493.15', '394.52'],
        ];
    }

    #[DataProvider('everyMethod')]
    public function test_the_minimum_applies_to_every_method_and_day_count(InterestMethod $method, DayCount $dayCount, string $raw, string $accrued, string $adjustment): void
    {
        $s = self::account(self::policy(method: $method, dayCount: $dayCount, minimumChargeDays: 15))->statement('2026-01-04');

        $this->assertSame($raw, self::money($s->segments[0]->interest));
        $this->assertSame($accrued, self::money($s->interestAccrued));
        $this->assertSame($adjustment, self::money($s->minimumChargeAdjustment));
    }

    // ------------------------------------------------------------------ redeeming and paying inside the window

    public function test_redeeming_inside_the_window_costs_the_minimum_and_balances_exactly(): void
    {
        // day 3: payable = 50000 + 500.00 (minimum) = 50500.00
        $account = self::minimum15();
        $this->assertSame('50500.00', self::money($account->redemptionAmount('2026-01-04')));

        $redeemed = $account->withEvent(PaymentEvent::on('2026-01-04', '50500'));

        foreach (['2026-01-04', '2026-01-10', '2026-01-16', '2026-03-01'] as $asOf) {
            $s = $redeemed->statement($asOf);
            $this->assertBalances($s, '0.00', '500.00', '500.00', '0.00', '0.00', $asOf);
            $this->assertSame(MortgageStatus::Redeemed, $s->status, $asOf);
        }
    }

    public function test_paying_one_paisa_more_than_the_minimum_payable_is_an_overpayment(): void
    {
        $this->expectException(OverpaymentException::class);
        self::minimum15()->withEvent(PaymentEvent::on('2026-01-04', '50500.01'));
    }

    public function test_an_interest_payment_inside_the_window_and_the_accrual_after_it(): void
    {
        // day 3: pay the 500.00 minimum. Day 20 (2026-01-21): accrued 20d = 666.67 ; paid 500.00 ; due 166.67 ; payable 50166.67
        $account = self::minimum15()->withEvent(PaymentEvent::on('2026-01-04', '500'));

        $this->assertBalances($account->statement('2026-01-04'), '50000.00', '500.00', '500.00', '0.00', '50000.00', 'day 3');
        $this->assertBalances($account->statement('2026-01-21'), '50000.00', '666.67', '500.00', '166.67', '50166.67', 'day 20');
    }

    public function test_a_part_payment_inside_the_window_leaves_the_rest_of_the_minimum_due(): void
    {
        // day 3: pay 200.00 of the 500.00 -> 300.00 due. Day 14 the accrued is still 500.00 -> 300.00 due.
        $account = self::minimum15()->withEvent(PaymentEvent::on('2026-01-04', '200'));

        $this->assertBalances($account->statement('2026-01-04'), '50000.00', '500.00', '200.00', '300.00', '50300.00');
        $this->assertBalances($account->statement('2026-01-15'), '50000.00', '500.00', '200.00', '300.00', '50300.00');
    }

    public function test_an_interest_settled_renewal_inside_the_window_needs_the_minimum_paid(): void
    {
        // the 500.00 shortfall is real interest due: a renewal that asserts "settled" is refused until it is paid
        $settled = RenewalEvent::on('2026-01-04', '2026-09-01', interestSettled: true);

        try {
            self::minimum15()->withEvent($settled);
            $this->fail('500.00 is still due');
        } catch (InvalidEventException $e) {
            $this->assertStringContainsString('500', $e->getMessage());
        }

        $ok = self::minimum15()->withEvent(PaymentEvent::on('2026-01-04', '500'))->withEvent($settled);
        $this->assertSame(1, $ok->statement('2026-01-04')->renewalCount);
    }

    // ------------------------------------------------------------------ repayments of principal inside the window

    public function test_the_shortfall_survives_a_principal_repayment_made_inside_the_window(): void
    {
        // Day 3 (4 Jan): 10000 paid, interest first. Due that day is the 500.00 minimum, so 500.00 interest and 9500.00 principal -> 40500.00 left.
        // 3d @50000 = 100.00 is closed at the payment. After that 40500 accrues: 2×40500/100/30 = 27/day.
        //   day 10 (11 Jan): raw = 100.00 + 7d @40500 (40500×2×7/3000 = 189.00) = 289.00  -> accrued is floored at 500.00 (adjustment 211.00), due 0.00
        //   day 15 (16 Jan): raw = 100.00 + 12d @40500 (972,000/3000 = 324.00) = 424.00    -> accrued 500.00 (adjustment 76.00)
        //   day 20 (21 Jan): raw = 100.00 + 17d @40500 (1,377,000/3000 = 459.00) = 559.00, plus the shortfall fixed at the window's end
        //                    (500.00 − 424.00 = 76.00) = 635.00 ; paid 500.00 ; due 135.00 ; payable 40500 + 135 = 40635.00
        $account = self::minimum15()->withEvent(PaymentEvent::on('2026-01-04', '10000'));

        $entry = $account->statement('2026-01-04')->entries[0];
        $this->assertSame('500.00', self::money($entry->interestPaid));
        $this->assertSame('9500.00', self::money($entry->principalPaid));

        $day10 = $account->statement('2026-01-11');
        $this->assertBalances($day10, '40500.00', '500.00', '500.00', '0.00', '40500.00', 'day 10');
        $this->assertSame('211.00', self::money($day10->minimumChargeAdjustment));

        $day15 = $account->statement('2026-01-16');
        $this->assertBalances($day15, '40500.00', '500.00', '500.00', '0.00', '40500.00', 'day 15');
        $this->assertSame('76.00', self::money($day15->minimumChargeAdjustment));

        $day20 = $account->statement('2026-01-21');
        $this->assertBalances($day20, '40500.00', '635.00', '500.00', '135.00', '40635.00', 'day 20');
        $this->assertSame('76.00', self::money($day20->minimumChargeAdjustment));
    }

    public function test_a_near_total_repayment_inside_the_window_keeps_the_minimum_and_then_accrues_on_the_remainder(): void
    {
        // Day 3: pay 50400 (interest first): 500.00 interest + 49900.00 principal -> 100.00 left.
        //   raw at the payment: 3d @50000 = 100.00. Afterwards 100.00 accrues at 100×2/3000 = 0.0667/day.
        //   day 15: raw = 100.00 + 12d @100 (100×2×12/3000 = 0.80) = 100.80 -> shortfall fixed at 500.00 − 100.80 = 399.20
        //   day 20: raw = 100.00 + 17d @100 (100×2×17/3000 = 1.1333 -> 1.13) = 101.13 ; accrued 101.13 + 399.20 = 500.33 ; paid 500.00 ; due 0.33
        $account = self::minimum15()->withEvent(PaymentEvent::on('2026-01-04', '50400'));

        $this->assertBalances($account->statement('2026-01-21'), '100.00', '500.33', '500.00', '0.33', '100.33');
    }

    public function test_a_top_up_inside_the_window_counts_once_it_outgrows_the_minimum(): void
    {
        // The minimum is on the OPENING principal (500.00) and is a floor, not an extra.
        // Top-up 10000 on day 3 (4 Jan): 3d @50000 = 100.00, then @60000 = 60000×2/3000 = 40/day.
        //   day 5 (6 Jan): raw = 100.00 + 2d × 40 = 180.00 -> still below the floor: accrued 500.00 (adjustment 320.00)
        //   day 20 (21 Jan): raw = 100.00 + 17d @60000 (60000×2×17/3000 = 680.00) = 780.00 -> above the floor: accrued 780.00, adjustment 0.00
        $account = self::minimum15()->withEvent(PrincipalIncreaseEvent::on('2026-01-04', '10000'));

        $day5 = $account->statement('2026-01-06');
        $this->assertSame('500.00', self::money($day5->interestAccrued));
        $this->assertSame('320.00', self::money($day5->minimumChargeAdjustment));

        $day20 = $account->statement('2026-01-21');
        $this->assertSame('780.00', self::money($day20->interestAccrued));
        $this->assertSame('0.00', self::money($day20->minimumChargeAdjustment));
    }

    public function test_the_minimum_is_for_the_first_term_only(): void
    {
        // a renewal on day 40 (10 Feb) starts a new term but does not bring a new minimum: by day 15 the raw interest already equalled 500.00
        $account = self::minimum15()->withEvent(RenewalEvent::on('2026-02-10', '2026-08-10'));

        $s = $account->statement('2026-02-11');

        // 41 days = 50000×2×41/3000 = 4,100,000/3000 = 1366.667 -> 1366.67, no adjustment
        $this->assertSame('1366.67', self::money($s->interestAccrued));
        $this->assertSame('0.00', self::money($s->minimumChargeAdjustment));
    }

    public function test_principal_first_payments_inside_the_window_also_owe_the_minimum_as_interest(): void
    {
        // principal-first: 10000 goes to principal, the 500.00 minimum stays due
        $account = self::account(self::policy(minimumChargeDays: 15, allocation: AllocationOrder::PrincipalFirst), events: [
            PaymentEvent::on('2026-01-04', '10000'),
        ]);

        $s = $account->statement('2026-01-04');

        // closed at the payment: 3d @50000 = 100.00 ; the shortfall at that moment: 500.00 − 100.00 = 400.00 -> accrued 500.00, paid 0
        $this->assertBalances($s, '40000.00', '500.00', '0.00', '500.00', '40500.00');
    }
}
