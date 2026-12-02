<?php

namespace Tests\Unit\Accounting;

use App\Support\Accounting\BalanceSheet;
use App\Support\Accounting\IncomeStatement;
use App\Support\Accounting\LedgerIntegrityException;
use App\Support\Accounting\PartyRef;
use App\Support\Accounting\StatementLine;
use App\Support\Accounting\TrialBalance;
use InvalidArgumentException;

/**
 * Income statement and balance sheet over the nine-journal ledger of AccountingTestCase::sampleLedger().
 */
class FinancialStatementsTest extends AccountingTestCase
{
    /** @param list<StatementLine> $lines */
    private function lines(array $lines): array
    {
        return array_map(fn (StatementLine $l) => [$l->account->code, $l->amount->toString()], $lines);
    }

    public function test_the_income_statement_lists_each_account_and_computes_the_net_profit(): void
    {
        $statement = IncomeStatement::from(TrialBalance::from($this->sampleLedger()));

        // income:  Sales 100,000 + 62,000 = 162,000 ; Making 15,000
        // expense: COGS 70,000 + 40,000 = 110,000 ; Rent 25,000 ; Discounts 2,000
        $this->assertSame([['4010', '162000'], ['4020', '15000']], $this->lines($statement->incomeLines));
        $this->assertSame([['5010', '110000'], ['5100', '25000'], ['5200', '2000']], $this->lines($statement->expenseLines));
        $this->assertDec('177000', $statement->totalIncome);
        $this->assertDec('137000', $statement->totalExpense);
        $this->assertDec('40000', $statement->netProfit(), '177,000 - 137,000');
        $this->assertTrue($statement->isProfit());
        $this->assertFalse($statement->isLoss());
    }

    public function test_the_balance_sheet_satisfies_assets_equal_liabilities_plus_equity_plus_profit(): void
    {
        $sheet = BalanceSheet::from(TrialBalance::from($this->sampleLedger()));

        $this->assertSame([['1010', '495000'], ['1020', '35000'], ['1100', '25000'], ['1230', '190000']], $this->lines($sheet->assets));
        $this->assertSame([['2010', '200000'], ['2040', '5000']], $this->lines($sheet->liabilities));
        $this->assertSame([['3010', '500000']], $this->lines($sheet->equity));

        // assets      495,000 + 35,000 + 25,000 + 190,000 = 745,000
        // liabilities 200,000 + 5,000                     = 205,000
        // equity      500,000        profit 177,000 - 137,000 = 40,000
        // 205,000 + 500,000 + 40,000 = 745,000
        $this->assertDec('745000', $sheet->totalAssets);
        $this->assertDec('205000', $sheet->totalLiabilities);
        $this->assertDec('500000', $sheet->totalEquity);
        $this->assertDec('40000', $sheet->currentPeriodNetProfit);
        $this->assertDec('745000', $sheet->totalLiabilitiesAndEquity());
        $this->assertDec('0', $sheet->difference());
        $this->assertTrue($sheet->isBalanced());
        $sheet->assertBalanced();
    }

    public function test_the_identity_holds_at_every_cut_off_date_and_matches_hand_figures_on_two_of_them(): void
    {
        $ledger = $this->sampleLedger();

        // as of 2 January: J1 + J2.  assets: cash 500,000 + inventory 300,000 = 800,000 ; AP 300,000 ; equity 500,000 ; no profit
        $jan2 = BalanceSheet::from(TrialBalance::from($ledger, $this->at('2026-01-02')));
        $this->assertDec('800000', $jan2->totalAssets);
        $this->assertDec('300000', $jan2->totalLiabilities);
        $this->assertDec('500000', $jan2->totalEquity);
        $this->assertDec('0', $jan2->currentPeriodNetProfit);

        // as of 5 January: + J3 + J4.  cash 620,000 + inventory 230,000 = 850,000 ; AP 300,000 + VAT 5,000 = 305,000 ;
        // equity 500,000 ; profit (100,000 + 15,000) - 70,000 = 45,000 ; 305,000 + 500,000 + 45,000 = 850,000
        $jan5 = BalanceSheet::from(TrialBalance::from($ledger, $this->at('2026-01-05')));
        $this->assertDec('850000', $jan5->totalAssets);
        $this->assertDec('305000', $jan5->totalLiabilities);
        $this->assertDec('45000', $jan5->currentPeriodNetProfit);
        $this->assertDec('850000', $jan5->totalLiabilitiesAndEquity());

        foreach (['2026-01-01', '2026-01-02', '2026-01-05', '2026-01-10', '2026-01-12', '2026-01-15', '2026-01-20', '2026-01-25', '2026-01-31'] as $day) {
            $sheet = BalanceSheet::from(TrialBalance::from($ledger, $this->at($day)));
            $this->assertTrue($sheet->isBalanced(), "balance sheet at {$day}");
        }
    }

    public function test_a_net_loss_over_a_period_is_negative_and_flagged(): void
    {
        $from = $this->at('2026-01-10');
        $to = $this->at('2026-01-20');
        $statement = IncomeStatement::from(TrialBalance::from($this->sampleLedger(), $to, $from), $from, $to);

        // J5..J8: income = Sales 62,000 ; expenses = COGS 40,000 + Rent 25,000 + Discounts 2,000 = 67,000
        $this->assertSame([['4010', '62000']], $this->lines($statement->incomeLines));
        $this->assertDec('62000', $statement->totalIncome);
        $this->assertDec('67000', $statement->totalExpense);
        $this->assertDec('-5000', $statement->netProfit());
        $this->assertTrue($statement->isLoss());
        $this->assertFalse($statement->isProfit());
        $this->assertSame($from, $statement->from);
        $this->assertSame($to, $statement->to);
    }

    public function test_refunds_show_with_their_real_sign_inside_the_statement(): void
    {
        $ledger = $this->sampleLedger();
        $ledger[] = $this->draft('2026-01-26', 'rent refund')->debit($this->cash, '5000.00')->credit($this->rent, '5000.00')->finalize();
        $ledger[] = $this->draft('2026-01-27', 'sales return')->debit($this->sales, '2000.00')->credit($this->cash, '2000.00')->finalize();

        $statement = IncomeStatement::from(TrialBalance::from($ledger));

        // rent 25,000 - 5,000 = 20,000 ; sales 162,000 - 2,000 = 160,000
        // income 160,000 + 15,000 = 175,000 ; expense 110,000 + 20,000 + 2,000 = 132,000 ; profit 43,000
        $this->assertSame([['4010', '160000'], ['4020', '15000']], $this->lines($statement->incomeLines));
        $this->assertSame([['5010', '110000'], ['5100', '20000'], ['5200', '2000']], $this->lines($statement->expenseLines));
        $this->assertDec('43000', $statement->netProfit());
    }

    public function test_partner_drawings_show_as_negative_equity(): void
    {
        $ledger = $this->sampleLedger();
        $ledger[] = $this->draft('2026-01-28', 'partner withdrawal')
            ->debit($this->drawings, '10000.00', PartyRef::partner(1))->credit($this->cash, '10000.00')->finalize();

        $sheet = BalanceSheet::from(TrialBalance::from($ledger));

        // equity (credit-normal): capital 500,000 ; drawings 0 - 10,000 = -10,000  -> 490,000
        // assets: cash 485,000 + bank 35,000 + AR 25,000 + inventory 190,000 = 735,000 ; 205,000 + 490,000 + 40,000 = 735,000
        $this->assertSame([['3010', '500000'], ['3030', '-10000']], $this->lines($sheet->equity));
        $this->assertDec('490000', $sheet->totalEquity);
        $this->assertDec('735000', $sheet->totalAssets);
        $this->assertTrue($sheet->isBalanced());
    }

    public function test_reversing_a_sale_removes_its_income_and_the_sheet_still_balances(): void
    {
        $ledger = $this->sampleLedger();
        // J3 was the cash sale of 120,000 (100,000 sales + 15,000 making + 5,000 VAT) on 5 January
        $ledger[] = $ledger[2]->reverse($this->at('2026-01-26'), 'sale cancelled')->finalize();

        $tb = TrialBalance::from($ledger);
        $statement = IncomeStatement::from($tb);
        $sheet = BalanceSheet::from($tb);

        // income 162,000 - 100,000 = 62,000 sales ; making 0 ; expenses unchanged 137,000 -> profit 62,000 - 137,000 = -75,000
        $this->assertDec('62000', $statement->totalIncome);
        $this->assertDec('-75000', $statement->netProfit());
        // assets: cash 495,000 - 120,000 = 375,000 + 35,000 + 25,000 + 190,000 = 625,000 ; liabilities AP 200,000 + VAT 0 ; equity 500,000 ; -75,000
        $this->assertDec('625000', $sheet->totalAssets);
        $this->assertDec('200000', $sheet->totalLiabilities);
        $this->assertTrue($sheet->isBalanced());
    }

    public function test_gold_journals_do_not_change_the_money_statements(): void
    {
        $ledger = $this->sampleLedger();
        $ledger[] = $this->lendGold('2026-01-28', self::TWO_BHORI, self::TWO_BHORI_FINE_22K);
        $ledger[] = $this->takeGoldBack('2026-01-29', self::ONE_BHORI, self::ONE_BHORI_FINE_22K);

        $tb = TrialBalance::from($ledger);

        $this->assertDec('40000', IncomeStatement::from($tb)->netProfit());
        $this->assertDec('745000', BalanceSheet::from($tb)->totalAssets);
        $this->assertDec('1252000', $tb->totalDebit());
    }

    // ------------------------------------------------------------------ guard rails

    public function test_the_statement_period_must_agree_with_the_trial_balance(): void
    {
        $cumulative = TrialBalance::from($this->sampleLedger(), $this->at('2026-01-31'));

        // matching (or omitted) dates are accepted and echoed
        $ok = IncomeStatement::from($cumulative, null, $this->at('2026-01-31', '23:00:00'));
        $this->assertSame($cumulative->asOf, $ok->to);
        $this->assertNull($ok->from);

        try {
            IncomeStatement::from($cumulative, $this->at('2026-01-10'));
            $this->fail('a cumulative trial balance was passed off as a period');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('start 2026-01-10', $e->getMessage());
            $this->assertStringContainsString('no limit', $e->getMessage());
        }

        try {
            IncomeStatement::from($cumulative, null, $this->at('2026-01-30'));
            $this->fail('a wrong end date was accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('end 2026-01-30', $e->getMessage());
            $this->assertStringContainsString('2026-01-31', $e->getMessage());
        }
    }

    public function test_a_balance_sheet_needs_a_cumulative_trial_balance(): void
    {
        $period = TrialBalance::from($this->sampleLedger(), $this->at('2026-01-31'), $this->at('2026-01-10'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cumulative trial balance');
        BalanceSheet::from($period);
    }

    public function test_a_balance_sheet_that_does_not_balance_is_flagged_not_hidden(): void
    {
        // assets 100.00 but capital only 99.99 (e.g. corrupted stored totals)
        $sheet = BalanceSheet::from(TrialBalance::fromTotals([
            ['account' => $this->cash, 'debit' => '100.00', 'credit' => '0'],
            ['account' => $this->capital, 'debit' => '0', 'credit' => '99.99'],
        ]));

        $this->assertDec('100', $sheet->totalAssets);
        $this->assertDec('99.99', $sheet->totalLiabilitiesAndEquity());
        $this->assertDec('0.01', $sheet->difference());
        $this->assertFalse($sheet->isBalanced());

        try {
            $sheet->assertBalanced();
            $this->fail('an unbalanced balance sheet passed the assertion');
        } catch (LedgerIntegrityException $e) {
            $this->assertStringContainsString('difference 0.01', $e->getMessage());
            $this->assertStringContainsString('assets 100', $e->getMessage());
        }
    }

    public function test_the_balance_sheet_difference_equals_the_trial_balance_difference(): void
    {
        // credits exceed debits by 1: assets 99 against equity 100
        $tb = TrialBalance::fromTotals([
            ['account' => $this->cash, 'debit' => '99', 'credit' => '0'],
            ['account' => $this->capital, 'debit' => '0', 'credit' => '100'],
            ['account' => $this->sales, 'debit' => '5', 'credit' => '5'],
        ]);

        $this->assertDec('-1', $tb->difference());
        $this->assertDec('-1', BalanceSheet::from($tb)->difference());
    }
}
