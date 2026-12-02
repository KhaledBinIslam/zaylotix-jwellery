<?php

namespace Tests\Unit\Mortgage;

use App\Support\Mortgage\ExtensionEvent;
use App\Support\Mortgage\MortgageStatus;
use App\Support\Mortgage\PaymentEvent;
use App\Support\Mortgage\RenewalEvent;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * active / due_soon / matured / overdue / redeemed — checked on the exact boundary dates.
 *
 * Fixtures: 1 Jan 2026 -> maturity 1 Mar 2026 (February 2026 has 28 days).
 */
class StatusTest extends MortgageTestCase
{
    public static function timeline(): array
    {
        // due-soon window = 7 days, grace = 5 days. Days before maturity = days from the date to 1 Mar.
        return [
            'the start date, 59 days out' => ['2026-01-01', MortgageStatus::Active],
            '9 days before maturity' => ['2026-02-20', MortgageStatus::Active],
            '8 days before maturity: one day outside the window' => ['2026-02-21', MortgageStatus::Active],
            '7 days before maturity: first day of the window (inclusive)' => ['2026-02-22', MortgageStatus::DueSoon],
            '1 day before maturity' => ['2026-02-28', MortgageStatus::DueSoon],
            'on the maturity date' => ['2026-03-01', MortgageStatus::Matured],
            'the day after maturity, still within grace' => ['2026-03-02', MortgageStatus::Matured],
            'maturity + 5 days: the last day of grace' => ['2026-03-06', MortgageStatus::Matured],
            'maturity + 6 days: the first overdue day' => ['2026-03-07', MortgageStatus::Overdue],
            'long after' => ['2026-09-01', MortgageStatus::Overdue],
        ];
    }

    #[DataProvider('timeline')]
    public function test_status_on_the_boundary_dates(string $asOf, MortgageStatus $expected): void
    {
        $account = self::account(self::policy(graceDays: 5), maturity: '2026-03-01');

        $this->assertSame($expected, $account->statement($asOf, dueSoonDays: 7)->status, $asOf);
    }

    public static function noGrace(): array
    {
        return [
            'the day before maturity' => ['2026-02-28', MortgageStatus::DueSoon],
            'the maturity date itself' => ['2026-03-01', MortgageStatus::Matured],
            'the day after maturity is already overdue' => ['2026-03-02', MortgageStatus::Overdue],
        ];
    }

    #[DataProvider('noGrace')]
    public function test_with_no_grace_matured_lasts_exactly_one_day(string $asOf, MortgageStatus $expected): void
    {
        $account = self::account(maturity: '2026-03-01');

        $this->assertSame($expected, $account->statement($asOf, dueSoonDays: 7)->status, $asOf);
    }

    public function test_due_soon_is_off_unless_a_window_is_given(): void
    {
        $account = self::account(maturity: '2026-03-01');

        $this->assertSame(MortgageStatus::Active, $account->statement('2026-02-28')->status);
        $this->assertSame(MortgageStatus::Active, $account->statement('2026-02-28', 0)->status);
        $this->assertSame(MortgageStatus::DueSoon, $account->statement('2026-02-28', 1)->status);
    }

    public function test_a_window_longer_than_the_loan_makes_it_due_soon_from_day_one(): void
    {
        // 59 days from the start to maturity, window 60
        $this->assertSame(MortgageStatus::DueSoon, self::account(maturity: '2026-03-01')->statement('2026-01-01', 60)->status);
        $this->assertSame(MortgageStatus::Active, self::account(maturity: '2026-03-01')->statement('2026-01-01', 58)->status);
    }

    public function test_grace_days_change_the_status_but_never_the_money(): void
    {
        // 2 Mar: 60 days = 50000×2×60/3000 = 2000.00 whatever the grace
        $strict = self::account(self::policy(graceDays: 0), maturity: '2026-03-01')->statement('2026-03-02');
        $lenient = self::account(self::policy(graceDays: 30), maturity: '2026-03-01')->statement('2026-03-02');

        $this->assertSame(MortgageStatus::Overdue, $strict->status);
        $this->assertSame(MortgageStatus::Matured, $lenient->status);
        $this->assertSame('2000.00', self::money($strict->interestAccrued));
        $this->assertSame('2000.00', self::money($lenient->interestAccrued));
    }

    public function test_redeemed_outranks_overdue_and_every_other_status(): void
    {
        // on 1 Apr (90 days) the loan is overdue and owes 50000 + 50000×2×90/3000 (3000.00) = 53000.00
        $account = self::account(maturity: '2026-03-01');
        $this->assertSame(MortgageStatus::Overdue, $account->statement('2026-04-01', 7)->status);
        $this->assertSame('53000.00', self::money($account->redemptionAmount('2026-04-01')));

        $redeemed = $account->withEvent(PaymentEvent::on('2026-04-01', '53000'));

        $this->assertSame(MortgageStatus::Redeemed, $redeemed->statement('2026-04-01', 7)->status);
        $this->assertSame(MortgageStatus::Redeemed, $redeemed->statement('2026-09-01', 7)->status);
        // the day before the payment it was still overdue
        $this->assertSame(MortgageStatus::Overdue, $redeemed->statement('2026-03-31', 7)->status);
    }

    public function test_an_extension_moves_the_status_boundaries(): void
    {
        // maturity 1 Mar pushed to 1 Jun on 20 Feb
        $account = self::account(maturity: '2026-03-01')->withEvent(ExtensionEvent::on('2026-02-20', '2026-06-01'));

        // an as-of view before the extension date still sees the old maturity: 19 Feb -> 1 Mar = 10 days
        $this->assertSame(MortgageStatus::DueSoon, $account->statement('2026-02-19', 14)->status, '10 days to the old maturity is inside a 14-day window');
        $this->assertSame(MortgageStatus::Active, $account->statement('2026-02-20', 14)->status, 'from the extension date the new maturity applies');
        $this->assertSame(MortgageStatus::Active, $account->statement('2026-03-02', 14)->status, 'not overdue: maturity is now 1 Jun');
        $this->assertSame(MortgageStatus::DueSoon, $account->statement('2026-05-18', 14)->status, '14 days before 1 Jun');
        $this->assertSame(MortgageStatus::Matured, $account->statement('2026-06-01', 14)->status);
    }

    public function test_a_renewal_after_maturity_turns_an_overdue_account_active_again(): void
    {
        // matured 1 Mar; on 10 Mar it is overdue (no grace). Renewed on 10 Mar to 10 Jun.
        $base = self::account(maturity: '2026-03-01');
        $this->assertSame(MortgageStatus::Overdue, $base->statement('2026-03-10')->status);

        $renewed = $base->withEvent(RenewalEvent::on('2026-03-10', '2026-06-10'));
        $s = $renewed->statement('2026-03-10');

        // 10 Mar -> 10 Jun = 21 (to 31 Mar) + 30 + 31 + 10 = 92 days
        $this->assertSame(MortgageStatus::Active, $s->status);
        $this->assertSame('2026-06-10', $s->maturityDate->format('Y-m-d'));
        $this->assertSame(92, $s->daysToMaturity);
    }
}
