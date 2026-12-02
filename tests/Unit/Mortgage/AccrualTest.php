<?php

namespace Tests\Unit\Mortgage;

use App\Support\Mortgage\AllocationOrder;
use App\Support\Mortgage\DayCount;
use App\Support\Mortgage\InterestMethod;
use App\Support\Mortgage\MortgageStatus;
use App\Support\Mortgage\PaymentEvent;
use App\Support\Mortgage\PrincipalIncreaseEvent;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Interest accrual: every method, both day counts, mid-term repayments, rounding per segment,
 * zero-day segments. Every expected figure is worked out by hand in the comment above it.
 */
class AccrualTest extends MortgageTestCase
{
    // ------------------------------------------------------------------ each method x each day count

    public static function methodsAndDayCounts(): array
    {
        // 50000 principal (fixed: 1000 a month), 2%, 1 Jan -> 15 Feb = 45 days
        return [
            // 50000 × 2 × 45 / 3000 = 4,500,000 / 3000 = 1500.00 ; payable 50000 + 1500
            'simple, thirty-day month' => [InterestMethod::SimpleOnOutstanding, DayCount::ThirtyDayMonth, '50000.00', '1500.00', '51500.00'],
            'flat, thirty-day month' => [InterestMethod::FlatOnOriginal, DayCount::ThirtyDayMonth, '50000.00', '1500.00', '51500.00'],
            // 1000 × 45 / 30 = 1500.00
            'fixed, thirty-day month' => [InterestMethod::FixedPerMonth, DayCount::ThirtyDayMonth, '1000.00', '1500.00', '51500.00'],
            // 50000 × 2 × 12 × 45 / 36500 = 54,000,000 / 36500 = 1479.4520... -> 1479.45 ; payable 51479.45
            'simple, actual/365' => [InterestMethod::SimpleOnOutstanding, DayCount::Actual365, '50000.00', '1479.45', '51479.45'],
            'flat, actual/365' => [InterestMethod::FlatOnOriginal, DayCount::Actual365, '50000.00', '1479.45', '51479.45'],
            // 1000 × 12 × 45 / 365 = 540,000 / 365 = 1479.4520... -> 1479.45
            'fixed, actual/365' => [InterestMethod::FixedPerMonth, DayCount::Actual365, '1000.00', '1479.45', '51479.45'],
        ];
    }

    #[DataProvider('methodsAndDayCounts')]
    public function test_each_method_and_day_count_on_a_45_day_loan(InterestMethod $method, DayCount $dayCount, string $segmentBase, string $interest, string $payable): void
    {
        $s = self::account(self::policy(method: $method, dayCount: $dayCount))->statement('2026-02-15');

        $this->assertSame(45, $s->daysElapsed);
        $this->assertBalances($s, '50000.00', $interest, '0.00', $interest, $payable);
        $this->assertCount(1, $s->segments);
        $this->assertSame(45, $s->segments[0]->days);
        $this->assertSame($segmentBase, self::money($s->segments[0]->base), 'what the rate was applied to');
        $this->assertSame($interest, self::money($s->segments[0]->interest));
    }

    public function test_thirty_day_and_actual_365_really_differ_over_a_year(): void
    {
        // 1 Jan 2026 -> 1 Jan 2027 = 365 days on 50000 @ 2% a month
        // thirty-day: 50000 × 2 × 365 / 3000 = 36,500,000 / 3000 = 12166.667 -> 12166.67  (365/30 = 12.17 "months")
        // actual/365: 50000 × 2 × 12 × 365 / 36500 = 438,000,000 / 36500 = 12000.00        (exactly 12 months)
        $thirty = self::account(self::policy(), maturity: '2027-06-01')->statement('2027-01-01');
        $actual = self::account(self::policy(dayCount: DayCount::Actual365), maturity: '2027-06-01')->statement('2027-01-01');

        $this->assertSame('12166.67', self::money($thirty->interestAccrued));
        $this->assertSame('12000.00', self::money($actual->interestAccrued));
    }

    public function test_a_zero_rate_accrues_nothing(): void
    {
        $s = self::account(self::policy(monthlyRatePercent: '0'))->statement('2026-02-15');

        $this->assertBalances($s, '50000.00', '0.00', '0.00', '0.00', '50000.00');
        // the principal was outstanding for 45 days, so the 45 days are still recorded — at zero interest
        $this->assertCount(1, $s->segments);
        $this->assertSame(45, $s->segments[0]->days);
        $this->assertSame('0.00', self::money($s->segments[0]->interest));
    }

    // ------------------------------------------------------------------ the day-counting convention, end to end

    public function test_one_january_to_one_february_accrues_31_days(): void
    {
        // 30000 @3% = 30000 × 3 / 3000 = 30.00 a day ; start inclusive, end exclusive => 31 days = 930.00
        $s = self::account(self::policy(monthlyRatePercent: '3'), principal: '30000')->statement('2026-02-01');

        $this->assertSame(31, $s->daysElapsed);
        $this->assertSame('930.00', self::money($s->interestAccrued));
    }

    public function test_february_has_28_days_in_2026_and_29_in_2024(): void
    {
        // 30.00 a day: 28 days = 840.00 ; 29 days = 870.00
        $common = self::account(self::policy(monthlyRatePercent: '3'), principal: '30000', start: '2026-02-01', maturity: '2026-09-01')->statement('2026-03-01');
        $leap = self::account(self::policy(monthlyRatePercent: '3'), principal: '30000', start: '2024-02-01', maturity: '2024-09-01')->statement('2024-03-01');

        $this->assertSame(28, $common->daysElapsed);
        $this->assertSame('840.00', self::money($common->interestAccrued));
        $this->assertSame(29, $leap->daysElapsed);
        $this->assertSame('870.00', self::money($leap->interestAccrued));
    }

    public function test_the_first_day_counts_and_the_day_of_the_statement_does_not(): void
    {
        // 50000 @2% = 33.3333 a day. As of the start date nothing has accrued; as of the next day exactly one day has.
        $account = self::account();

        $this->assertSame('0.00', self::money($account->statement('2026-01-01')->interestAccrued));
        $this->assertSame('33.33', self::money($account->statement('2026-01-02')->interestAccrued)); // 100,000/3000
        $this->assertSame('66.67', self::money($account->statement('2026-01-03')->interestAccrued)); // 200,000/3000 = 66.667
    }

    public function test_interest_keeps_accruing_after_maturity_at_the_same_rate(): void
    {
        // maturity 1 Jul = day 181 ; 1 Aug = day 212
        // 50000 × 2 × 181 / 3000 = 18,100,000/3000 = 6033.333 -> 6033.33
        // 50000 × 2 × 212 / 3000 = 21,200,000/3000 = 7066.667 -> 7066.67
        $account = self::account();

        $atMaturity = $account->statement('2026-07-01');
        $later = $account->statement('2026-08-01');

        $this->assertSame('6033.33', self::money($atMaturity->interestAccrued));
        $this->assertSame('7066.67', self::money($later->interestAccrued));
        $this->assertSame(0, $atMaturity->daysToMaturity);
        $this->assertSame(-31, $later->daysToMaturity);
    }

    public function test_days_elapsed_and_days_to_maturity(): void
    {
        // 1 Jan -> 15 Feb = 45 ; 15 Feb -> 1 Jul = 181 − 45 = 136
        $s = self::account()->statement('2026-02-15');

        $this->assertSame(45, $s->daysElapsed);
        $this->assertSame(136, $s->daysToMaturity);
    }

    // ------------------------------------------------------------------ repayments in the middle of the term

    public static function partialRepayments(): array
    {
        // 20,000 repaid (principal first, so it is all principal) on 31 Jan = day 30 ; looked at on 2 Mar = day 60
        return [
            // simple: 30d @50000 = 50000×2×30/3000 = 1000.00 ; 30d @30000 = 30000×2×30/3000 = 600.00 ; total 1600.00 ; payable 30000 + 1600
            'simple reduces the base' => [InterestMethod::SimpleOnOutstanding, '1600.00', '31600.00', 2],
            // flat: 60d @50000 = 50000×2×60/3000 = 2000.00 whatever was repaid ; payable 30000 + 2000
            'flat ignores the repayment' => [InterestMethod::FlatOnOriginal, '2000.00', '32000.00', 1],
            // fixed: 60d × 1000/30 = 2000.00 ; payable 30000 + 2000
            'fixed ignores the repayment' => [InterestMethod::FixedPerMonth, '2000.00', '32000.00', 1],
        ];
    }

    #[DataProvider('partialRepayments')]
    public function test_a_partial_principal_repayment_mid_term(InterestMethod $method, string $interest, string $payable, int $segments): void
    {
        $account = self::account(self::policy(method: $method), events: [
            PaymentEvent::on('2026-01-31', '20000', AllocationOrder::PrincipalFirst),
        ]);

        $s = $account->statement('2026-03-02');

        $this->assertBalances($s, '30000.00', $interest, '0.00', $interest, $payable);
        $this->assertCount($segments, $s->segments);
    }

    public function test_the_gap_between_flat_and_simple_is_exactly_the_repayment_effect(): void
    {
        // 20000 repaid for 30 days at 2%/month: 20000 × 2 × 30 / 3000 = 400.00 (= 2000.00 − 1600.00)
        $events = [PaymentEvent::on('2026-01-31', '20000', AllocationOrder::PrincipalFirst)];

        $simple = self::account(self::policy(), events: $events)->statement('2026-03-02');
        $flat = self::account(self::policy(method: InterestMethod::FlatOnOriginal), events: $events)->statement('2026-03-02');

        $this->assertSame('400.00', self::money($flat->interestAccrued->sub($simple->interestAccrued)));
    }

    public function test_a_top_up_is_charged_from_its_own_date(): void
    {
        // 10000 more on day 30. simple: 30d @50000 = 1000.00 ; 30d @60000 = 60000×2×30/3000 = 1200.00 ; total 2200.00 ; payable 60000 + 2200
        // flat: the flat base rises by the top-up too, so the same 2200.00 ; fixed 1000/month: 60d × 1000/30 = 2000.00, payable 60000 + 2000
        $top = [PrincipalIncreaseEvent::on('2026-01-31', '10000')];

        $this->assertBalances(self::account(self::policy(), events: $top)->statement('2026-03-02'), '60000.00', '2200.00', '0.00', '2200.00', '62200.00', 'simple');
        $this->assertBalances(self::account(self::policy(method: InterestMethod::FlatOnOriginal), events: $top)->statement('2026-03-02'), '60000.00', '2200.00', '0.00', '2200.00', '62200.00', 'flat');
        $this->assertBalances(self::account(self::policy(method: InterestMethod::FixedPerMonth), events: $top)->statement('2026-03-02'), '60000.00', '2000.00', '0.00', '2000.00', '62000.00', 'fixed');
    }

    // ------------------------------------------------------------------ rounding is per segment

    public function test_interest_is_rounded_once_per_segment_not_once_overall(): void
    {
        // 1000 @1%, 30-day: 1 day @1000 = 1000×1×1/3000 = 0.3333 -> 0.33
        // top-up 1000 on 2 Jan, then 2 days (2 Jan -> 4 Jan) @2000 = 2000×1×2/3000 = 1.3333 -> 1.33
        // per segment: 0.33 + 1.33 = 1.66   (rounding the unrounded total 0.3333 + 1.3333 = 1.6667 once would give 1.67)
        $account = self::account(self::policy(monthlyRatePercent: '1'), principal: '1000', maturity: '2026-02-01', events: [
            PrincipalIncreaseEvent::on('2026-01-02', '1000'),
        ]);

        $s = $account->statement('2026-01-04');

        $this->assertSame('1.66', self::money($s->interestAccrued));
        $this->assertCount(2, $s->segments);
        $this->assertSame('0.33', self::money($s->segments[0]->interest));
        $this->assertSame('1.33', self::money($s->segments[1]->interest));
        $this->assertSame(1, $s->segments[0]->days);
        $this->assertSame(2, $s->segments[1]->days);
    }

    public function test_a_payment_that_leaves_the_base_alone_does_not_split_or_disturb_a_segment(): void
    {
        // 1000 @1%: 1 day = 0.3333 -> 0.33 ; 2 days = 0.6667 -> 0.67.
        // An interest-only payment of 0.33 on 2 Jan does not change the base, so the segment is NOT cut there:
        // accrued on 3 Jan is round(2 days) = 0.67 (cutting it would give 0.33 + 0.33 = 0.66). Due = 0.67 − 0.33 = 0.34.
        $policy = self::policy(monthlyRatePercent: '1');
        $plain = self::account($policy, principal: '1000', maturity: '2026-02-01');
        $paid = $plain->withEvent(PaymentEvent::on('2026-01-02', '0.33'));

        $without = $plain->statement('2026-01-03');
        $with = $paid->statement('2026-01-03');

        $this->assertSame('0.67', self::money($without->interestAccrued));
        $this->assertSame('0.67', self::money($with->interestAccrued));
        $this->assertCount(1, $with->segments);
        $this->assertSame(2, $with->segments[0]->days);
        $this->assertBalances($with, '1000.00', '0.67', '0.33', '0.34', '1000.34');
    }

    // ------------------------------------------------------------------ zero-day segments and same-day events

    public function test_a_payment_on_the_start_date_reduces_the_base_from_day_zero(): void
    {
        // 20000 principal-first on the start date: simple accrues on 30000 from day 0.
        // 1 Jan -> 31 Jan = 30 days: 30000×2×30/3000 = 600.00, and no zero-day segment is recorded
        $account = self::account(events: [PaymentEvent::on('2026-01-01', '20000', AllocationOrder::PrincipalFirst)]);

        $s = $account->statement('2026-01-31');

        $this->assertBalances($s, '30000.00', '600.00', '0.00', '600.00', '30600.00');
        $this->assertCount(1, $s->segments);
        $this->assertSame(30, $s->segments[0]->days);
        $this->assertSame('30000.00', self::money($s->segments[0]->base));
    }

    public function test_two_base_changing_events_on_one_day_leave_no_zero_day_segment(): void
    {
        // on 31 Jan: top-up 10000 AND a 5000 principal-first payment -> 55000 afterwards
        // 30d @50000 = 1000.00 ; 30d (31 Jan -> 2 Mar) @55000 = 55000×2×30/3000 = 1100.00 ; total 2100.00
        $account = self::account(events: [
            PrincipalIncreaseEvent::on('2026-01-31', '10000'),
            PaymentEvent::on('2026-01-31', '5000', AllocationOrder::PrincipalFirst),
        ]);

        $s = $account->statement('2026-03-02');

        $this->assertBalances($s, '55000.00', '2100.00', '0.00', '2100.00', '57100.00');
        $this->assertCount(2, $s->segments);
        foreach ($s->segments as $segment) {
            $this->assertGreaterThanOrEqual(1, $segment->days, 'a recorded segment always covers at least one day');
        }
    }

    public function test_a_statement_on_the_start_date_is_all_zeroes(): void
    {
        $s = self::account()->statement('2026-01-01');

        $this->assertSame(0, $s->daysElapsed);
        $this->assertBalances($s, '50000.00', '0.00', '0.00', '0.00', '50000.00');
        $this->assertSame([], $s->segments);
        $this->assertSame(MortgageStatus::Active, $s->status);
    }

    public function test_events_on_the_statement_date_are_included_and_end_the_open_segment(): void
    {
        // simple, interest first: on 15 Feb (45 days) 4000 is paid: 1500.00 interest, 2500.00 principal
        $account = self::account(events: [PaymentEvent::on('2026-02-15', '4000')]);

        $s = $account->statement('2026-02-15');

        $this->assertBalances($s, '47500.00', '1500.00', '1500.00', '0.00', '47500.00');
        $this->assertCount(1, $s->segments);
        $this->assertSame('2026-02-15', $s->segments[0]->to->format('Y-m-d'));
        $this->assertCount(1, $s->entries);
    }

    public function test_events_after_the_statement_date_are_ignored(): void
    {
        $plain = self::account();
        $withLater = self::account(events: [PaymentEvent::on('2026-03-01', '5000')]);

        $this->assertSame($plain->statement('2026-02-15')->toArray(), $withLater->statement('2026-02-15')->toArray());
    }

    // ------------------------------------------------------------------ no principal, no interest

    public static function everyMethod(): array
    {
        return [
            'simple' => [InterestMethod::SimpleOnOutstanding],
            'flat' => [InterestMethod::FlatOnOriginal],
            'fixed' => [InterestMethod::FixedPerMonth],
        ];
    }

    #[DataProvider('everyMethod')]
    public function test_interest_stops_when_the_principal_is_fully_repaid_and_resumes_on_a_new_advance(InterestMethod $method): void
    {
        // The whole 50000 is repaid principal-first on 31 Jan (day 30), leaving the 30 days of interest unpaid.
        // simple/flat: 30d @50000 = 1000.00 ; fixed: 30d × 1000/30 = 1000.00. Nothing accrues afterwards.
        $repaid = self::account(self::policy(method: $method), events: [PaymentEvent::on('2026-01-31', '50000', AllocationOrder::PrincipalFirst)]);

        $s = $repaid->statement('2026-03-02');
        $this->assertBalances($s, '0.00', '1000.00', '0.00', '1000.00', '1000.00');
        $this->assertNotSame(MortgageStatus::Redeemed, $s->status, 'interest is still owed, so the pledge is not released');

        // 10000 lent again on 2 Mar: 30 days (2 Mar -> 1 Apr) accrue again.
        // simple/flat: 10000×2×30/3000 = 200.00 ; fixed: 30d × 1000/30 = 1000.00
        $relent = $repaid->withEvent(PrincipalIncreaseEvent::on('2026-03-02', '10000'))->statement('2026-04-01');
        $extra = $method === InterestMethod::FixedPerMonth ? '1000.00' : '200.00';
        $accrued = $method === InterestMethod::FixedPerMonth ? '2000.00' : '1200.00';
        $this->assertSame($extra, self::money($relent->interestAccrued->sub('1000')));
        $this->assertSame($accrued, self::money($relent->interestAccrued));
        $this->assertSame('10000.00', self::money($relent->principalOutstanding));
    }

    // ------------------------------------------------------------------ the as-of date itself

    public function test_a_statement_before_the_loan_start_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::account()->statement('2025-12-31');
    }

    public function test_a_negative_due_soon_window_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::account()->statement('2026-01-31', -1);
    }
}
