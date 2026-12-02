<?php

namespace Tests\Unit\Mortgage;

use App\Support\Math\Decimal;
use App\Support\Mortgage\AllocationOrder;
use App\Support\Mortgage\Capitalization;
use App\Support\Mortgage\DayCount;
use App\Support\Mortgage\InterestMethod;
use App\Support\Mortgage\InterestPolicy;
use App\Support\Mortgage\PaymentEvent;
use App\Support\Mortgage\RenewalEvent;
use App\Support\Mortgage\ScheduleRow;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The month-by-month expected-interest schedule. Each row is the DIFFERENCE of two cumulative,
 * once-rounded accruals, so the rows add up exactly to the statement at maturity.
 */
class ScheduleTest extends MortgageTestCase
{
    /** @param  list<ScheduleRow>  $rows  @return list<array{string, int, string, string}> */
    private static function summarise(array $rows): array
    {
        return array_map(fn (ScheduleRow $r) => [$r->dueDate->format('Y-m-d'), $r->days, self::money($r->expectedInterest), self::money($r->cumulativeInterest)], $rows);
    }

    public function test_a_three_month_loan_has_three_rows_that_add_up_to_the_statement(): void
    {
        // 50000 @2%, 1 Jan -> 1 Apr (90 days). Cumulative interest at each due date, rounded once:
        //   31d: 50000×2×31/3000 = 3,100,000/3000 = 1033.333 -> 1033.33
        //   59d: 50000×2×59/3000 = 5,900,000/3000 = 1966.667 -> 1966.67
        //   90d: 50000×2×90/3000 = 9,000,000/3000 = 3000.00
        // rows = differences: 1033.33 ; 1966.67 − 1033.33 = 933.34 ; 3000.00 − 1966.67 = 1033.33
        // (rounding each month on its own would give 1033.33 + 933.33 + 1033.33 = 2999.99, a paisa short of the statement)
        $account = self::account(maturity: '2026-04-01');

        $rows = $account->schedule();

        $this->assertSame([
            ['2026-02-01', 31, '1033.33', '1033.33'],
            ['2026-03-01', 28, '933.34', '1966.67'],
            ['2026-04-01', 31, '1033.33', '3000.00'],
        ], self::summarise($rows));
        $this->assertSame([false, false, true], array_map(fn ($r) => $r->isMaturity, $rows));
        $this->assertSame('50000.00', self::money($rows[2]->principalOutstanding));
        $this->assertSame('0.00', self::money($rows[0]->capitalised));
        $this->assertSame('2026-01-01', $rows[0]->periodStart->format('Y-m-d'));
        $this->assertSame('2026-02-01', $rows[1]->periodStart->format('Y-m-d'));

        $this->assertSame('3000.00', self::money($account->statement('2026-04-01')->interestAccrued));
    }

    public function test_the_default_is_the_schedule_of_the_whole_loan_from_the_start(): void
    {
        $account = self::account(maturity: '2026-04-01');

        $this->assertEquals($account->schedule('2026-01-01'), $account->schedule());
    }

    public function test_a_loan_whose_maturity_is_not_a_month_anniversary_ends_with_a_part_month(): void
    {
        // 1 Jan -> 15 Feb (45 days): 31d row = 1033.33 ; 45d cumulative = 50000×2×45/3000 = 1500.00 -> last row 1500.00 − 1033.33 = 466.67 over 14 days
        $rows = self::account(maturity: '2026-02-15')->schedule();

        $this->assertSame([
            ['2026-02-01', 31, '1033.33', '1033.33'],
            ['2026-02-15', 14, '466.67', '1500.00'],
        ], self::summarise($rows));
        $this->assertSame([false, true], array_map(fn ($r) => $r->isMaturity, $rows));
    }

    public function test_a_loan_shorter_than_a_month_has_a_single_row_at_maturity(): void
    {
        // 1 Jan -> 11 Jan = 10 days: 50000×2×10/3000 = 333.333 -> 333.33
        $rows = self::account(maturity: '2026-01-11')->schedule();

        $this->assertSame([['2026-01-11', 10, '333.33', '333.33']], self::summarise($rows));
        $this->assertTrue($rows[0]->isMaturity);
    }

    public function test_month_end_loans_are_scheduled_on_clamped_dates_without_drifting(): void
    {
        // 30000 @3% = 30.00 a day. 31 Jan -> 28 Feb (28d) = 840.00 ; -> 31 Mar (31d): cumulative 59d = 1770.00 -> 930.00 ;
        // -> 30 Apr (30d): cumulative 89d = 2670.00 -> 900.00.  30 Apr is anniversary 3 of 31 Jan, so it is the maturity row itself.
        $rows = self::account(self::policy(monthlyRatePercent: '3'), principal: '30000', start: '2026-01-31', maturity: '2026-04-30')->schedule();

        $this->assertSame([
            ['2026-02-28', 28, '840.00', '840.00'],
            ['2026-03-31', 31, '930.00', '1770.00'],
            ['2026-04-30', 30, '900.00', '2670.00'],
        ], self::summarise($rows));
        $this->assertTrue($rows[2]->isMaturity);
    }

    // ------------------------------------------------------------------ "under the current outstanding"

    public static function afterARepayment(): array
    {
        // 20000 repaid principal-first on 15 Feb (day 45); schedule from that day to maturity 1 Apr.
        // 1500.00 has accrued by then in every method (45 days).
        return [
            // simple: the base falls to 30000. 14d (to 1 Mar): 30000×2×14/3000 = 280.00 ; 45d: 30000×2×45/3000 = 900.00 -> 620.00 for the 31 days to 1 Apr
            'simple follows the reduced principal' => [InterestMethod::SimpleOnOutstanding, '30000.00', [['2026-03-01', 14, '280.00', '280.00'], ['2026-04-01', 31, '620.00', '900.00']]],
            // flat: still 50000. cumulative 59d = 1966.67 -> 1966.67 − 1500.00 = 466.67 ; 90d = 3000.00 -> 1033.33
            'flat ignores the repayment' => [InterestMethod::FlatOnOriginal, '30000.00', [['2026-03-01', 14, '466.67', '466.67'], ['2026-04-01', 31, '1033.33', '1500.00']]],
            // fixed 1000/month: 59d × 1000/30 = 1966.67 -> 466.67 ; 90d = 3000.00 -> 1033.33
            'fixed ignores the principal' => [InterestMethod::FixedPerMonth, '30000.00', [['2026-03-01', 14, '466.67', '466.67'], ['2026-04-01', 31, '1033.33', '1500.00']]],
        ];
    }

    #[DataProvider('afterARepayment')]
    public function test_the_schedule_starts_from_the_date_asked_under_the_principal_then_outstanding(InterestMethod $method, string $principal, array $expected): void
    {
        $account = self::account(self::policy(method: $method), maturity: '2026-04-01', events: [
            PaymentEvent::on('2026-02-15', '20000', AllocationOrder::PrincipalFirst),
        ]);

        $rows = $account->schedule('2026-02-15');

        $this->assertSame($expected, self::summarise($rows));
        $this->assertSame($principal, self::money($rows[0]->principalOutstanding));
        $this->assertSame('2026-02-15', $rows[0]->periodStart->format('Y-m-d'), 'the first period starts on the asked date');
    }

    public function test_a_schedule_from_an_anniversary_starts_with_the_next_one(): void
    {
        // from 1 Feb (itself an anniversary): rows to 1 Mar (28d) and 1 Apr (31d). cumulative 31d 1033.33 ; 59d 1966.67 ; 90d 3000.00
        $rows = self::account(maturity: '2026-04-01')->schedule('2026-02-01');

        $this->assertSame([
            ['2026-03-01', 28, '933.34', '933.34'],
            ['2026-04-01', 31, '1033.33', '1966.67'],
        ], self::summarise($rows));
    }

    public function test_a_renewal_restarts_the_month_cycle_on_the_renewal_date(): void
    {
        // renewed on 15 Mar to 15 Jun: anniversaries of 15 Mar are 15 Apr, 15 May, 15 Jun (= the maturity).
        // days from 1 Jan: 73 (15 Mar), 104, 134, 165.  50000×2×d/3000: 2433.33, 3466.67, 4466.67, 5500.00
        // rows: 3466.67 − 2433.33 = 1033.34 ; 4466.67 − 3466.67 = 1000.00 ; 5500.00 − 4466.67 = 1033.33
        $account = self::account(maturity: '2026-03-01', events: [RenewalEvent::on('2026-03-15', '2026-06-15')]);

        $rows = $account->schedule('2026-03-15');

        $this->assertSame([
            ['2026-04-15', 31, '1033.34', '1033.34'],
            ['2026-05-15', 30, '1000.00', '2033.34'],
            ['2026-06-15', 31, '1033.33', '3066.67'],
        ], self::summarise($rows));
        $this->assertTrue($rows[2]->isMaturity);
    }

    // ------------------------------------------------------------------ nothing left to schedule

    public function test_there_is_nothing_to_schedule_on_or_after_maturity(): void
    {
        $account = self::account(maturity: '2026-04-01');

        $this->assertSame([], $account->schedule('2026-04-01'));
        $this->assertSame([], $account->schedule('2026-06-01'));
        $this->assertNotSame([], $account->schedule('2026-03-31'));
    }

    public function test_there_is_nothing_to_schedule_once_redeemed_or_with_no_principal(): void
    {
        $account = self::account(maturity: '2026-04-01');
        $redeemed = $account->withEvent(PaymentEvent::on('2026-02-15', '51500'));
        $this->assertSame([], $redeemed->schedule('2026-02-15'));

        // principal repaid but interest still owed: nothing accrues, so there is nothing to expect
        $noPrincipal = $account->withEvent(PaymentEvent::on('2026-02-15', '50000', AllocationOrder::PrincipalFirst));
        $this->assertSame([], $noPrincipal->schedule('2026-02-15'));
    }

    // ------------------------------------------------------------------ the rows add up to the statement

    public static function policies(): array
    {
        return [
            'simple, thirty-day' => [self::policy(monthlyRatePercent: '2.5')],
            'simple, actual/365' => [self::policy(monthlyRatePercent: '3', dayCount: DayCount::Actual365)],
            'flat' => [self::policy(method: InterestMethod::FlatOnOriginal, monthlyRatePercent: '1.75')],
            'fixed' => [self::policy(method: InterestMethod::FixedPerMonth, fixedMonthlyAmount: '1234.56')],
            'simple, monthly capitalisation' => [self::policy(monthlyRatePercent: '3', capitalization: Capitalization::Monthly)],
            'flat, monthly capitalisation' => [self::policy(method: InterestMethod::FlatOnOriginal, monthlyRatePercent: '3', capitalization: Capitalization::Monthly)],
        ];
    }

    #[DataProvider('policies')]
    public function test_the_rows_sum_to_what_the_statement_will_say_at_maturity(InterestPolicy $policy): void
    {
        // A schedule assumes NOTHING FURTHER HAPPENS after $asOf, so it is compared with the same account cut off at $asOf.
        $history = [
            PaymentEvent::on('2026-03-02', '9000.25', AllocationOrder::PrincipalFirst),
            PaymentEvent::on('2026-05-10', '1500', AllocationOrder::InterestFirst),
        ];

        foreach (['2026-01-17', '2026-03-02', '2026-04-20', '2026-07-31'] as $asOf) {
            $untilThen = array_values(array_filter($history, fn ($e) => $e->date()->format('Y-m-d') <= $asOf));
            $account = self::account($policy, principal: '73250.50', start: '2026-01-17', maturity: '2026-08-05', events: $untilThen);

            $rows = $account->schedule($asOf);
            $this->assertNotSame([], $rows, $asOf);

            $sum = array_reduce($rows, fn ($carry, ScheduleRow $r) => $carry->add($r->expectedInterest), Decimal::zero());
            $atMaturity = $account->statement('2026-08-05')->interestAccrued->sub($account->statement($asOf)->interestAccrued);

            $this->assertTrue($sum->eq($atMaturity), "{$asOf}: rows sum {$sum} vs statement difference {$atMaturity}");
            $this->assertTrue(end($rows)->cumulativeInterest->eq($sum));
            $this->assertSame('2026-08-05', end($rows)->dueDate->format('Y-m-d'));
        }
    }

    public function test_the_schedule_ignores_events_after_the_date_it_is_asked_for(): void
    {
        // a repayment on 2 Mar is invisible to a schedule drawn on 1 Feb ...
        $before = self::account(maturity: '2026-04-01');
        $after = $before->withEvent(PaymentEvent::on('2026-03-02', '20000', AllocationOrder::PrincipalFirst));

        $this->assertEquals($before->schedule('2026-02-01'), $after->schedule('2026-02-01'));
        // ... and visible to one drawn on 2 Mar: the base falls to 30000 for the 30 days to 1 Apr = 30000×2×30/3000 = 600.00
        $this->assertSame([['2026-04-01', 30, '600.00', '600.00']], self::summarise($after->schedule('2026-03-02')));
    }

    // ------------------------------------------------------------------ compounding and the minimum

    public function test_a_capitalising_schedule_shows_the_compounding(): void
    {
        // 10000 @3%, monthly capitalisation, 1 Jan -> 1 Apr.
        //   1 Feb: 31d = 310.00 -> principal 10310.00
        //   1 Mar: 28d @10310 = 288.68 -> 10598.68
        //   1 Apr: 31d @10598.68 = 10598.68×3×31/3000 = 985,677.24/3000 = 328.559 -> 328.56 -> 10927.24
        $account = self::account(self::policy(monthlyRatePercent: '3', capitalization: Capitalization::Monthly), principal: '10000', maturity: '2026-04-01');

        $rows = $account->schedule();

        $this->assertSame([
            ['2026-02-01', 31, '310.00', '310.00'],
            ['2026-03-01', 28, '288.68', '598.68'],
            ['2026-04-01', 31, '328.56', '927.24'],
        ], self::summarise($rows));
        $this->assertSame(['310.00', '288.68', '328.56'], array_map(fn ($r) => self::money($r->capitalised), $rows));
        $this->assertSame(['10310.00', '10598.68', '10927.24'], array_map(fn ($r) => self::money($r->principalOutstanding), $rows));
        $this->assertSame('927.24', self::money($account->statement('2026-04-01')->interestAccrued));
    }

    public function test_the_minimum_charge_is_not_spread_over_the_rows(): void
    {
        // the 45-day minimum on 50000 @2% is 50000×2×45/3000 = 1500.00 — shown on the statement, not in the rows
        $with = self::account(self::policy(minimumChargeDays: 45), maturity: '2026-04-01');
        $without = self::account(maturity: '2026-04-01');

        $this->assertSame('1500.00', self::money($with->statement('2026-01-01')->minimumChargeAdjustment));
        $this->assertEquals($without->schedule(), $with->schedule());
    }

    public function test_a_row_serialises_to_plain_strings(): void
    {
        $row = self::account(maturity: '2026-04-01')->schedule()[1];

        $this->assertSame([
            'due_date' => '2026-03-01',
            'period_start' => '2026-02-01',
            'days' => 28,
            'expected_interest' => '933.34',
            'cumulative_interest' => '1966.67',
            'capitalised' => '0.00',
            'principal_outstanding' => '50000.00',
            'is_maturity' => false,
        ], $row->toArray(2));
    }
}
