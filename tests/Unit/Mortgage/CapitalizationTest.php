<?php

namespace Tests\Unit\Mortgage;

use App\Support\Mortgage\AllocationOrder;
use App\Support\Mortgage\Capitalization;
use App\Support\Mortgage\EventType;
use App\Support\Mortgage\InterestMethod;
use App\Support\Mortgage\MortgageAccount;
use App\Support\Mortgage\PaymentEvent;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Capitalisation is legally sensitive and OFF by default: these tests pin down that it never
 * happens unasked, and — when asked for — exactly what it does.
 *
 * Fixtures unless stated: 10000 @3% a month (thirty-day = 10.00 a day), 1 Jan 2026 -> 1 Jul 2026, interest first.
 * Month anniversaries of 1 Jan: 1 Feb (31 days), 1 Mar (28 days), 1 Apr (31 days).
 */
class CapitalizationTest extends MortgageTestCase
{
    private static function monthly(mixed ...$overrides): MortgageAccount
    {
        return self::account(self::policy(...array_merge(['monthlyRatePercent' => '3', 'capitalization' => Capitalization::Monthly], $overrides)), principal: '10000');
    }

    // ------------------------------------------------------------------ OFF by default

    public function test_the_default_policy_never_capitalises(): void
    {
        $this->assertSame(Capitalization::None, self::policy()->capitalization);
        $this->assertSame(Capitalization::None, self::policy(method: InterestMethod::FlatOnOriginal)->capitalization);
        $this->assertSame(Capitalization::None, self::policy(method: InterestMethod::FixedPerMonth)->capitalization);
    }

    public function test_without_capitalisation_the_principal_never_changes_and_unpaid_interest_stays_separate(): void
    {
        // a year with no payment at all: 365 days × 33.3333 = 50000×2×365/3000 = 12166.667 -> 12166.67 of interest, principal untouched
        $account = self::account(maturity: '2027-06-01');

        $s = $account->statement('2027-01-01');

        $this->assertBalances($s, '50000.00', '12166.67', '0.00', '12166.67', '62166.67');
        $this->assertSame('0.00', self::money($s->interestCapitalised));
        $this->assertSame([], $s->entries, 'not a single ledger entry is generated');
        $this->assertCount(1, $s->segments, 'and the accrual is one unbroken segment');

        // month by month: the principal is 50000.00 on every anniversary, unpaid interest or not
        foreach (['2026-02-01', '2026-03-01', '2026-04-01', '2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01', '2026-09-01', '2026-10-01', '2026-11-01', '2026-12-01'] as $asOf) {
            $this->assertSame('50000.00', self::money($account->statement($asOf)->principalOutstanding), $asOf);
        }
    }

    public function test_the_principal_can_only_fall_without_capitalisation(): void
    {
        $account = self::account(maturity: '2027-06-01', events: [
            PaymentEvent::on('2026-02-15', '4000'),
            PaymentEvent::on('2026-05-01', '1000', AllocationOrder::PrincipalFirst),
        ]);

        $previous = '50000';
        foreach (['2026-01-15', '2026-02-15', '2026-03-15', '2026-05-01', '2026-09-01', '2027-03-01'] as $asOf) {
            $now = $account->statement($asOf)->principalOutstanding;
            $this->assertTrue($now->lte($previous), "principal grew on {$asOf}: {$now}");
            $previous = $now->toString();
        }
    }

    // ------------------------------------------------------------------ explicit monthly capitalisation

    public function test_monthly_capitalisation_compounds_at_each_anniversary(): void
    {
        $account = self::monthly();

        // 31 Jan: 30d = 10000×3×30/3000 = 300.00, not yet an anniversary: nothing moved
        $s = $account->statement('2026-01-31');
        $this->assertBalances($s, '10000.00', '300.00', '0.00', '300.00', '10300.00');
        $this->assertSame([], $s->entries);

        // 1 Feb (the anniversary itself): 31d = 930,000/3000 = 310.00 moves into the principal -> 10310.00
        $s = $account->statement('2026-02-01');
        $this->assertBalances($s, '10310.00', '310.00', '0.00', '0.00', '10310.00');
        $this->assertSame('310.00', self::money($s->interestCapitalised));
        $this->assertCount(1, $s->entries);
        $this->assertSame(EventType::Capitalization, $s->entries[0]->type);
        $this->assertSame('2026-02-01', $s->entries[0]->date->format('Y-m-d'));
        $this->assertSame('310.00', self::money($s->entries[0]->amount));
        $this->assertSame('10310.00', self::money($s->entries[0]->principalAfter));

        // 1 Mar: 28d @10310 = 10310×3×28/3000 = 866,040/3000 = 288.68 -> principal 10310 + 288.68 = 10598.68
        $s = $account->statement('2026-03-01');
        $this->assertBalances($s, '10598.68', '598.68', '0.00', '0.00', '10598.68');
        $this->assertSame('598.68', self::money($s->interestCapitalised));
        $this->assertCount(2, $s->entries);

        // 11 Mar: 10d @10598.68 = 10598.68×3×10/3000 = 105.9868 -> 105.99 ; accrued 598.68 + 105.99 = 704.67
        $s = $account->statement('2026-03-11');
        $this->assertBalances($s, '10598.68', '704.67', '0.00', '105.99', '10704.67');
        $this->assertCount(3, $s->segments);
        $this->assertSame(['310.00', '288.68', '105.99'], array_map(fn ($seg) => self::money($seg->interest), $s->segments));
    }

    public function test_the_same_loan_without_capitalisation_for_comparison(): void
    {
        // 1 Jan -> 11 Mar = 69 days @10 = 690.00 ; principal 10000.00 ; (the compounding adds 704.67 − 690.00 = 14.67)
        $s = self::account(self::policy(monthlyRatePercent: '3'), principal: '10000')->statement('2026-03-11');

        $this->assertBalances($s, '10000.00', '690.00', '0.00', '690.00', '10690.00');
    }

    public function test_the_principal_identity_includes_what_was_capitalised(): void
    {
        // 11 Mar: 10000 original + 0 top-ups + 598.68 capitalised − 0 repaid = 10598.68
        $s = self::monthly()->statement('2026-03-11');

        $this->assertSame('10000.00', self::money($s->originalPrincipal));
        $this->assertSame('598.68', self::money($s->interestCapitalised));
        $this->assertSame('0.00', self::money($s->principalPaid));
        $this->assertSame('10598.68', self::money($s->principalOutstanding));
    }

    public function test_only_the_still_unpaid_part_is_capitalised(): void
    {
        // 300.00 paid on 31 Jan (30d). On 1 Feb 310.00 has accrued, so only 10.00 is unpaid and is capitalised -> 10010.00
        $account = self::monthly()->withEvent(PaymentEvent::on('2026-01-31', '300'));

        $s = $account->statement('2026-02-01');

        $this->assertBalances($s, '10010.00', '310.00', '300.00', '0.00', '10010.00');
        $this->assertSame('10.00', self::money($s->interestCapitalised));
    }

    public function test_interest_paid_on_the_anniversary_itself_is_not_capitalised(): void
    {
        // 310.00 paid ON 1 Feb: the day's payments are applied before the anniversary, so nothing is unpaid and nothing is capitalised.
        $account = self::monthly()->withEvent(PaymentEvent::on('2026-02-01', '310'));

        $s = $account->statement('2026-02-01');
        $this->assertBalances($s, '10000.00', '310.00', '310.00', '0.00', '10000.00');
        $this->assertSame('0.00', self::money($s->interestCapitalised));
        $this->assertCount(1, $s->entries);
        $this->assertSame(EventType::Payment, $s->entries[0]->type);

        // 1 Mar: one unbroken segment of 59 days = 10000×3×59/3000 = 590.00 ; 590 − 310 paid = 280.00 unpaid -> capitalised
        $s = $account->statement('2026-03-01');
        $this->assertBalances($s, '10280.00', '590.00', '310.00', '0.00', '10280.00');
        $this->assertSame('280.00', self::money($s->interestCapitalised));
    }

    public function test_a_payment_one_day_late_can_only_reduce_the_capitalised_principal(): void
    {
        // 1 Feb: 310.00 capitalised (principal 10310.00). On 2 Feb: 1d @10310 = 10310×3/3000 = 10.31 is due.
        // 310.00 paid then: 10.31 interest + 299.69 principal -> 10310.00 − 299.69 = 10010.31
        $account = self::monthly()->withEvent(PaymentEvent::on('2026-02-02', '310'));

        $s = $account->statement('2026-02-02');

        $entry = $s->entries[1];
        $this->assertSame('10.31', self::money($entry->interestPaid));
        $this->assertSame('299.69', self::money($entry->principalPaid));
        $this->assertBalances($s, '10010.31', '320.31', '10.31', '0.00', '10010.31');
    }

    public function test_nothing_is_capitalised_once_the_principal_is_repaid(): void
    {
        // 20 Jan (19d): 190.00 interest. Repay the whole 10000 principal-first: 190.00 stays owed.
        // The 1 Feb and 1 Mar anniversaries pass: interest is not turned back into principal, and nothing more accrues.
        $account = self::monthly()->withEvent(PaymentEvent::on('2026-01-20', '10000', AllocationOrder::PrincipalFirst));

        $s = $account->statement('2026-03-15');

        $this->assertBalances($s, '0.00', '190.00', '0.00', '190.00', '190.00');
        $this->assertSame('0.00', self::money($s->interestCapitalised));
        $this->assertCount(1, $s->entries);
    }

    public static function monthEndAnchors(): array
    {
        return [
            // start 31 Jan 2026: anniversaries 28 Feb (28d), 31 Mar (31d)
            //   28d @10000 = 280.00 -> 10280.00 ; 31d @10280 = 10280×3×31/3000 = 956,040/3000 = 318.68 -> 10598.68
            'common year' => ['2026-01-31', '2026-07-31', ['2026-02-28' => ['10280.00', '280.00'], '2026-03-31' => ['10598.68', '598.68']]],
            // start 31 Jan 2024 (leap): anniversaries 29 Feb (29d), 31 Mar (31d)
            //   29d @10000 = 290.00 -> 10290.00 ; 31d @10290 = 10290×3×31/3000 = 956,970/3000 = 318.99 -> 10608.99
            'leap year' => ['2024-01-31', '2024-07-31', ['2024-02-29' => ['10290.00', '290.00'], '2024-03-31' => ['10608.99', '608.99']]],
        ];
    }

    #[DataProvider('monthEndAnchors')]
    public function test_anniversaries_of_a_month_end_loan_fall_on_clamped_dates(string $start, string $maturity, array $expected): void
    {
        $account = self::account(self::policy(monthlyRatePercent: '3', capitalization: Capitalization::Monthly), principal: '10000', start: $start, maturity: $maturity);

        foreach ($expected as $date => [$principal, $capitalised]) {
            $s = $account->statement($date);
            $this->assertSame($principal, self::money($s->principalOutstanding), "principal on {$date}");
            $this->assertSame($capitalised, self::money($s->interestCapitalised), "capitalised on {$date}");
        }

        // and the day before the first anniversary nothing has moved yet
        $first = array_key_first($expected);
        $dayBefore = (new DateTimeImmutable($first))->modify('-1 day')->format('Y-m-d');
        $this->assertSame('0.00', self::money($account->statement($dayBefore)->interestCapitalised));
    }

    public function test_flat_capitalisation_grows_the_flat_base_even_after_a_repayment(): void
    {
        // flat 10000 @3%, 1 Feb: 310.00 capitalised -> principal and flat base 10310.00
        // 10 Feb: 1000 repaid principal-first -> principal 9310.00 but the flat base stays 10310.00 (no segment cut)
        // 1 Mar: 59d accrued = 310.00 (31d @10000) + 28d @10310 (288.68) ; unpaid 288.68 more -> principal 9310 + 288.68 = 9598.68, flat base 10598.68
        // 11 Mar: 10d @10598.68 (the FLAT base) = 105.9868 -> 105.99 ; accrued 598.68 + 105.99 = 704.67 ; payable 9598.68 + 105.99
        $account = self::monthly(method: InterestMethod::FlatOnOriginal)
            ->withEvent(PaymentEvent::on('2026-02-10', '1000', AllocationOrder::PrincipalFirst));

        $s = $account->statement('2026-03-11');

        $this->assertBalances($s, '9598.68', '704.67', '0.00', '105.99', '9704.67');
        $this->assertSame('598.68', self::money($s->interestCapitalised));
        $this->assertSame([EventType::Capitalization, EventType::Payment, EventType::Capitalization], array_map(fn ($e) => $e->type, $s->entries));
    }

    public function test_a_minimum_charge_shortfall_is_owed_but_never_capitalised(): void
    {
        // 10000 @3%, monthly capitalisation, 45-day minimum: the minimum is 10000×3×45/3000 = 450.00 (window ends 15 Feb).
        // 1 Feb (31d): raw 310.00, so 140.00 of the minimum is still to come. Only the RAW 310.00 is capitalised -> principal 10310.00;
        //              the 140.00 shortfall stays interest due (accrued 450.00 − capitalised 310.00).
        // 10 Feb (40d): raw = 310.00 + 9d @10310 (10310×3×9/3000 = 92.79) = 402.79 -> still floored at 450.00: due is still 140.00.
        // 15 Feb (45d): raw = 310.00 + 14d @10310 (10310×3×14/3000 = 144.34) = 454.34 > 450.00: no adjustment left, due 454.34 − 310.00 = 144.34.
        // 1 Mar (59d): raw = 310.00 + 28d @10310 (288.68) = 598.68 ; the shortfall was fixed at 0 ; 288.68 more capitalised -> principal 10598.68, due 0.
        $account = self::monthly(minimumChargeDays: 45);

        $feb1 = $account->statement('2026-02-01');
        $this->assertBalances($feb1, '10310.00', '450.00', '0.00', '140.00', '10450.00', '1 Feb');
        $this->assertSame('310.00', self::money($feb1->interestCapitalised));
        $this->assertSame('140.00', self::money($feb1->minimumChargeAdjustment));

        $this->assertBalances($account->statement('2026-02-10'), '10310.00', '450.00', '0.00', '140.00', '10450.00', '10 Feb');
        $this->assertBalances($account->statement('2026-02-15'), '10310.00', '454.34', '0.00', '144.34', '10454.34', '15 Feb');

        $mar1 = $account->statement('2026-03-01');
        $this->assertBalances($mar1, '10598.68', '598.68', '0.00', '0.00', '10598.68', '1 Mar');
        $this->assertSame('598.68', self::money($mar1->interestCapitalised));
        $this->assertSame('0.00', self::money($mar1->minimumChargeAdjustment));
    }

    public function test_a_fixed_amount_does_not_compound_even_when_the_principal_is_capitalised(): void
    {
        // fixed 300 a month (10.00 a day): 1 Feb 31d = 310.00 -> principal 10310.00 ; 1 Mar 28d = 280.00 -> principal 10590.00
        // 11 Mar: 10d = 100.00 ; accrued 690.00 (the interest never depended on the principal)
        $account = self::monthly(method: InterestMethod::FixedPerMonth, fixedMonthlyAmount: '300');

        $s = $account->statement('2026-03-11');

        $this->assertBalances($s, '10590.00', '690.00', '0.00', '100.00', '10690.00');
        $this->assertSame('590.00', self::money($s->interestCapitalised));
    }
}
