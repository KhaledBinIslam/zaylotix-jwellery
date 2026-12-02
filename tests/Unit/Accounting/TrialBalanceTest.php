<?php

namespace Tests\Unit\Accounting;

use App\Support\Accounting\AccountRef;
use App\Support\Accounting\AccountType;
use App\Support\Accounting\BalanceSheet;
use App\Support\Accounting\GoldBalances;
use App\Support\Accounting\InvalidJournalException;
use App\Support\Accounting\LedgerIntegrityException;
use App\Support\Accounting\PartyRef;
use App\Support\Accounting\PostedJournal;
use App\Support\Accounting\TrialBalance;
use App\Support\Accounting\Unit;
use App\Support\Math\Decimal;
use InvalidArgumentException;

/**
 * Expected figures come from the nine-journal ledger documented in AccountingTestCase::sampleLedger().
 */
class TrialBalanceTest extends AccountingTestCase
{
    /**
     * Twenty journals: 8 money-only, 6 gold-only, 6 with both.
     *
     *   1..8   cash sale of 1,000 x i                      Dr Cash / Cr Sales
     *   9..14  gold lent to customer 7: 10 g x j, 24K      In Customer gold due / Out of Gold stock
     *   15..20 exchange j: money 500 x j, gold 12 g x j 22K (11 g x j fine)
     *            Dr Inventory / Cr AR (customer 7),   In Old gold stock / Out of Customer gold deposits (customer 7)
     *
     * @return list<PostedJournal>
     */
    private function twentyMixedJournals(): array
    {
        $customer = PartyRef::customer(7);
        $journals = [];

        for ($i = 1; $i <= 8; $i++) {
            $amount = Decimal::of($i)->mul(1000)->toScale(2);
            $journals[] = $this->draft(sprintf('2026-03-%02d', $i))
                ->debit($this->cash, $amount)->credit($this->sales, $amount)->finalize();
        }
        for ($j = 1; $j <= 6; $j++) {
            $grams = Decimal::of($j)->mul(10)->toString();
            $journals[] = $this->draft(sprintf('2026-03-%02d', 8 + $j))
                ->goldIn($this->custGoldDue, '24K', $grams, $grams, $customer)
                ->goldOut($this->goldStock, '24K', $grams, $grams)->finalize();
        }
        for ($j = 1; $j <= 6; $j++) {
            $money = Decimal::of($j)->mul(500)->toScale(2);
            $weight = Decimal::of($j)->mul(12)->toString();
            $fine = Decimal::of($j)->mul(11)->toString();
            $journals[] = $this->draft(sprintf('2026-03-%02d', 14 + $j))
                ->debit($this->inventory, $money)->credit($this->ar, $money, $customer)
                ->goldIn($this->oldGold, '22K', $weight, $fine)
                ->goldOut($this->custGoldDeposit, '22K', $weight, $fine, $customer)->finalize();
        }

        return $journals;
    }

    public function test_every_account_shows_its_debit_credit_and_balance_on_its_normal_side(): void
    {
        $tb = TrialBalance::from($this->sampleLedger());

        // code      debit   credit   balance (normal side)
        $expected = [
            '1010' => ['620000', '125000', '495000'],   // asset:     620,000 - 125,000
            '1020' => ['35000', '0', '35000'],          // asset
            '1100' => ['60000', '35000', '25000'],      // asset:      60,000 -  35,000
            '1230' => ['300000', '110000', '190000'],   // asset:     300,000 - (70,000 + 40,000)
            '2010' => ['100000', '300000', '200000'],   // liability: credit - debit = 300,000 - 100,000
            '2040' => ['0', '5000', '5000'],            // liability
            '3010' => ['0', '500000', '500000'],        // equity
            '4010' => ['0', '162000', '162000'],        // income:    100,000 + 62,000
            '4020' => ['0', '15000', '15000'],          // income
            '5010' => ['110000', '0', '110000'],        // expense:    70,000 + 40,000
            '5100' => ['25000', '0', '25000'],          // expense
            '5200' => ['2000', '0', '2000'],            // expense
        ];

        // (PHP turns numeric string keys into ints, hence the strval)
        $this->assertSame(array_map('strval', array_keys($expected)), array_map(fn ($r) => $r->account->code, $tb->rows), 'rows are ordered by account code');
        $this->assertCount(12, $tb->rows);
        foreach ($tb->rows as $row) {
            [$debit, $credit, $balance] = $expected[$row->account->code];
            $this->assertDec($debit, $row->debit, "{$row->account->label()} debit");
            $this->assertDec($credit, $row->credit, "{$row->account->label()} credit");
            $this->assertDec($balance, $row->balance(), "{$row->account->label()} balance");
        }
    }

    public function test_grand_totals_balance(): void
    {
        $tb = TrialBalance::from($this->sampleLedger());

        // 620,000 + 35,000 + 60,000 + 300,000 + 100,000 + 110,000 + 25,000 + 2,000 = 1,252,000
        // 125,000 + 35,000 + 110,000 + 300,000 + 5,000 + 500,000 + 162,000 + 15,000 = 1,252,000
        $this->assertDec('1252000', $tb->totalDebit());
        $this->assertDec('1252000', $tb->totalCredit());
        $this->assertDec('0', $tb->difference());
        $this->assertTrue($tb->isBalanced());
    }

    public function test_totals_by_account_type(): void
    {
        $tb = TrialBalance::from($this->sampleLedger());

        $this->assertDec('745000', $tb->totalOf(AccountType::Asset), '495,000 + 35,000 + 25,000 + 190,000');
        $this->assertDec('205000', $tb->totalOf(AccountType::Liability), '200,000 + 5,000');
        $this->assertDec('500000', $tb->totalOf(AccountType::Equity));
        $this->assertDec('177000', $tb->totalOf(AccountType::Income), '162,000 + 15,000');
        $this->assertDec('137000', $tb->totalOf(AccountType::Expense), '110,000 + 25,000 + 2,000');
    }

    public function test_the_classic_net_debit_and_net_credit_columns(): void
    {
        $tb = TrialBalance::from($this->sampleLedger());

        $cash = $tb->row($this->cash);
        $this->assertDec('495000', $cash->netDebit());
        $this->assertDec('0', $cash->netCredit());

        $ap = $tb->row($this->ap); // debit 100,000, credit 300,000
        $this->assertDec('0', $ap->netDebit());
        $this->assertDec('200000', $ap->netCredit());

        // the two classic columns add up to the same figure when the books balance:
        // net debits 495,000 + 35,000 + 25,000 + 190,000 + 110,000 + 25,000 + 2,000 = 882,000
        // net credits 200,000 + 5,000 + 500,000 + 162,000 + 15,000 = 882,000
        $netDebit = Decimal::zero();
        $netCredit = Decimal::zero();
        foreach ($tb->rows as $row) {
            $netDebit = $netDebit->add($row->netDebit());
            $netCredit = $netCredit->add($row->netCredit());
        }
        $this->assertDec('882000', $netDebit);
        $this->assertDec('882000', $netCredit);
    }

    public function test_an_account_on_its_abnormal_side_has_a_negative_balance(): void
    {
        // branch 2 only took stock OUT (40,000) and never bought any: inventory is credit-only
        $tb = TrialBalance::from($this->sampleLedger(), branchId: 2);

        $inventory = $tb->row($this->inventory);
        $this->assertDec('0', $inventory->debit);
        $this->assertDec('40000', $inventory->credit);
        $this->assertDec('-40000', $inventory->balance(), 'asset with a credit balance');
        $this->assertDec('0', $inventory->netDebit());
        $this->assertDec('40000', $inventory->netCredit());
    }

    // ------------------------------------------------------------------ period and branch

    public function test_a_journal_dated_after_the_as_of_day_is_excluded(): void
    {
        // up to and including 2026-01-10: J1..J5 only
        $tb = TrialBalance::from($this->sampleLedger(), $this->at('2026-01-10', '00:00:00'));

        // debits: 500,000 + 300,000 + 120,000 + 70,000 + 62,000 = 1,052,000
        $this->assertDec('1052000', $tb->totalDebit());
        $this->assertDec('620000', $tb->balanceOf($this->cash), 'no rent or supplier payment yet');
        $this->assertDec('230000', $tb->balanceOf($this->inventory), '300,000 - 70,000 (the 12th is not in yet)');
        $this->assertDec('60000', $tb->balanceOf($this->ar));
        $this->assertNull($tb->row($this->rent));
        $this->assertNull($tb->row($this->bank));
        $this->assertTrue($tb->isBalanced());
    }

    public function test_the_as_of_day_is_inclusive_however_late_the_journal_is_stamped(): void
    {
        $late = $this->draft('2026-03-31')->withDate($this->at('2026-03-31', '23:59:59'))
            ->debit($this->cash, '300.00')->credit($this->sales, '300.00')->finalize();
        $nextDay = $this->draft('2026-04-01')->withDate($this->at('2026-04-01', '00:00:00'))
            ->debit($this->cash, '1000.00')->credit($this->sales, '1000.00')->finalize();
        $early = $this->draft('2026-03-31')->withDate($this->at('2026-03-31', '00:00:01'))
            ->debit($this->cash, '5.00')->credit($this->sales, '5.00')->finalize();

        $tb = TrialBalance::from([$late, $nextDay, $early], $this->at('2026-03-31', '00:00:00'));

        // 300.00 + 5.00 are in; the 1,000.00 of 1 April is out
        $this->assertDec('305', $tb->balanceOf($this->cash));
    }

    public function test_the_from_day_is_inclusive_and_gives_the_movement_of_a_period(): void
    {
        $asOf = $this->at('2026-01-20');
        $from = $this->at('2026-01-10');
        $tb = TrialBalance::from($this->sampleLedger(), $asOf, $from);

        // J5, J6, J7, J8: 62,000 + 40,000 + 25,000 + 35,000 = 162,000 debits
        $this->assertDec('162000', $tb->totalDebit());
        $this->assertDec('162000', $tb->totalCredit());
        $this->assertSame($asOf, $tb->asOf);
        $this->assertSame($from, $tb->from);
        $this->assertNull($tb->row($this->capital), 'the investment was on 1 January');
        $this->assertDec('-25000', $tb->balanceOf($this->cash), 'in this slice cash only went out (rent 25,000)');
        $this->assertDec('25000', $tb->balanceOf($this->ar), '60,000 charged - 35,000 paid');
        $this->assertDec('-40000', $tb->balanceOf($this->inventory));
    }

    public function test_the_branch_filter_selects_only_that_branchs_journals(): void
    {
        $ledger = $this->sampleLedger();
        $noBranch = $this->cashSale('2026-01-30', '1000.00'); // belongs to no branch

        // branch 1: J1 J2 J3 J4 J7 J9 -> 500,000 + 300,000 + 120,000 + 70,000 + 25,000 + 100,000 = 1,115,000
        $b1 = TrialBalance::from([...$ledger, $noBranch], branchId: 1);
        $this->assertDec('1115000', $b1->totalDebit());
        $this->assertDec('230000', $b1->balanceOf($this->inventory), '300,000 - 70,000');
        $this->assertNull($b1->row($this->bank));
        $this->assertSame(1, $b1->branchId);

        // branch 2: J5 J6 J8 -> 62,000 + 40,000 + 35,000 = 137,000
        $b2 = TrialBalance::from([...$ledger, $noBranch], branchId: 2);
        $this->assertDec('137000', $b2->totalDebit());
        $this->assertDec('35000', $b2->balanceOf($this->bank));

        // no branch filter: everything, including the branch-less journal: 1,252,000 + 1,000
        $all = TrialBalance::from([...$ledger, $noBranch]);
        $this->assertDec('1253000', $all->totalDebit());

        // an unknown branch has no rows and trivially balances
        $none = TrialBalance::from([...$ledger, $noBranch], branchId: 3);
        $this->assertSame([], $none->rows);
        $this->assertDec('0', $none->totalDebit());
        $this->assertTrue($none->isBalanced());
    }

    public function test_branch_ids_match_whether_given_as_int_or_string(): void
    {
        $journal = $this->draft('2026-01-05')->withBranch('7')->debit($this->cash, '10')->credit($this->sales, '10')->finalize();

        $this->assertDec('10', TrialBalance::from([$journal], branchId: 7)->totalDebit());
        $this->assertDec('10', TrialBalance::from([$journal], branchId: '7')->totalDebit());
        $this->assertDec('0', TrialBalance::from([$journal], branchId: 8)->totalDebit());
    }

    public function test_a_period_that_starts_after_it_ends_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('period start (2026-01-06) is after its end (2026-01-05)');
        TrialBalance::from($this->sampleLedger(), $this->at('2026-01-05'), $this->at('2026-01-06'));
    }

    public function test_only_posted_journals_are_accepted(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected a list of PostedJournal, got string');
        TrialBalance::from([$this->sampleLedger()[0], 'not a journal']);
    }

    // ------------------------------------------------------------------ mixed journals

    public function test_twenty_mixed_journals_balance_and_the_money_ledger_ignores_gold(): void
    {
        $journals = $this->twentyMixedJournals();
        $this->assertCount(20, $journals);

        $tb = TrialBalance::from($journals);

        // cash: 1,000 x (1+...+8) = 1,000 x 36 = 36,000 debit; sales: same, credit
        // inventory: 500 x (1+...+6) = 500 x 21 = 10,500 debit; AR: same, credit
        $this->assertSame(['1010', '1100', '1230', '4010'], array_map(fn ($r) => $r->account->code, $tb->rows), 'no gold account in the money ledger');
        $this->assertDec('36000', $tb->balanceOf($this->cash));
        $this->assertDec('36000', $tb->balanceOf($this->sales));
        $this->assertDec('10500', $tb->balanceOf($this->inventory));
        $this->assertDec('-10500', $tb->balanceOf($this->ar), 'asset with a credit balance');
        $this->assertDec('46500', $tb->totalDebit(), '36,000 + 10,500');
        $this->assertDec('46500', $tb->totalCredit());
        $this->assertTrue($tb->isBalanced());
    }

    public function test_twenty_mixed_journals_also_conserve_fine_gold(): void
    {
        $gold = GoldBalances::byAccount($this->twentyMixedJournals());
        $byCode = [];
        foreach ($gold as $row) {
            $byCode[$row->account->code] = $row;
        }

        // lent: 10 g x (1+...+6) = 210 g (24K, fine 210)
        // exchanged: 12 g x 21 = 252 g (22K), fine 11 g x 21 = 231 g
        $this->assertSame(['1110', '1200', '1210', '2050'], array_map(fn ($r) => $r->account->code, $gold));
        $this->assertDec('210', $byCode['1110']->netWeight());
        $this->assertDec('-210', $byCode['1200']->netWeight());
        $this->assertDec('252', $byCode['1210']->netWeight());
        $this->assertDec('231', $byCode['1210']->netFine());
        $this->assertDec('-231', $byCode['2050']->netFine());
        $this->assertDec('231', $byCode['2050']->balanceFine(), 'liability account: shop owes 231 g fine, shown positive');

        $sum = Decimal::zero();
        foreach ($gold as $row) {
            $sum = $sum->add($row->netFine());
        }
        // 210 - 210 + 231 - 231
        $this->assertDec('0', $sum, 'fine gold is conserved across all accounts');
    }

    public function test_the_balance_sheet_identity_holds_for_the_twenty_mixed_journals(): void
    {
        $sheet = BalanceSheet::from(TrialBalance::from($this->twentyMixedJournals()));

        // assets: cash 36,000 + inventory 10,500 + AR (-10,500) = 36,000 ; profit = sales 36,000 ; liabilities and equity 0
        $this->assertDec('36000', $sheet->totalAssets);
        $this->assertDec('36000', $sheet->currentPeriodNetProfit);
        $this->assertTrue($sheet->isBalanced());
    }

    // ------------------------------------------------------------------ lookups, ordering, integrity

    public function test_rows_can_be_looked_up_by_ref_or_id_and_missing_accounts_are_zero(): void
    {
        $tb = TrialBalance::from($this->sampleLedger());

        $this->assertSame($tb->row($this->cash), $tb->row(1));
        $this->assertSame($tb->row($this->cash), $tb->row('1'));
        $this->assertNull($tb->row($this->drawings));
        $this->assertDec('0', $tb->balanceOf($this->drawings));
        $this->assertDec('495000', $tb->balanceOf($this->cash));
    }

    public function test_rows_are_ordered_by_account_code_in_natural_order(): void
    {
        $nine = new AccountRef(31, '9', 'Nine', AccountType::Asset, Unit::Money);
        $ten = new AccountRef(32, '10', 'Ten', AccountType::Asset, Unit::Money);
        $hundred = new AccountRef(33, '100', 'Hundred', AccountType::Asset, Unit::Money);

        $journals = [
            $this->draft('2026-01-01')->debit($hundred, '1')->credit($ten, '1')->finalize(),
            $this->draft('2026-01-01')->debit($nine, '1')->credit($ten, '1')->finalize(),
        ];

        $tb = TrialBalance::from($journals);
        $this->assertSame(['9', '10', '100'], array_map(fn ($r) => $r->account->code, $tb->rows), "plain string sorting would give 10, 100, 9");
    }

    public function test_one_account_id_with_two_different_types_is_a_data_error_not_a_guess(): void
    {
        $asAsset = new AccountRef(50, '1500', 'Deposits', AccountType::Asset, Unit::Money);
        $asLiability = new AccountRef(50, '1500', 'Deposits', AccountType::Liability, Unit::Money);

        $journals = [
            $this->draft('2026-01-01')->debit($asAsset, '10')->credit($this->cash, '10')->finalize(),
            $this->draft('2026-01-02')->debit($this->cash, '5')->credit($asLiability, '5')->finalize(),
        ];

        $this->expectException(LedgerIntegrityException::class);
        $this->expectExceptionMessage('conflicting definitions');
        TrialBalance::from($journals);
    }

    public function test_a_gold_only_journal_does_not_touch_the_money_trial_balance(): void
    {
        $tb = TrialBalance::from([$this->lendGold('2026-02-01', self::TWO_BHORI, self::TWO_BHORI_FINE_22K)]);

        $this->assertSame([], $tb->rows);
        $this->assertDec('0', $tb->totalDebit());
        $this->assertTrue($tb->isBalanced());
    }

    // ------------------------------------------------------------------ pre-aggregated totals

    public function test_a_trial_balance_can_be_built_from_pre_aggregated_totals_and_can_be_unbalanced(): void
    {
        // e.g. a SQL "SUM ... GROUP BY account" result with a 0.01 discrepancy
        $tb = TrialBalance::fromTotals([
            ['account' => $this->cash, 'debit' => '100.00', 'credit' => '0'],
            ['account' => $this->capital, 'debit' => '0', 'credit' => '99.99'],
        ]);

        $this->assertDec('100', $tb->totalDebit());
        $this->assertDec('99.99', $tb->totalCredit());
        $this->assertDec('0.01', $tb->difference());
        $this->assertFalse($tb->isBalanced());
    }

    public function test_totals_for_the_same_account_are_added_together(): void
    {
        $tb = TrialBalance::fromTotals([
            ['account' => $this->cash, 'debit' => '60', 'credit' => '0'],
            ['account' => $this->cash, 'debit' => '40', 'credit' => '10'],
        ]);

        $row = $tb->row($this->cash);
        $this->assertDec('100', $row->debit);
        $this->assertDec('10', $row->credit);
        $this->assertDec('90', $row->balance());
    }

    public function test_pre_aggregated_totals_are_validated(): void
    {
        $bad = [
            'a gold account' => [['account' => $this->goldStock, 'debit' => '1', 'credit' => '0'], InvalidJournalException::class],
            'a negative debit' => [['account' => $this->cash, 'debit' => '-1', 'credit' => '0'], InvalidArgumentException::class],
            'a negative credit' => [['account' => $this->cash, 'debit' => '1', 'credit' => '-1'], InvalidArgumentException::class],
            'no account' => [['debit' => '1', 'credit' => '1'], InvalidArgumentException::class],
        ];

        foreach ($bad as $case => [$entry, $exception]) {
            try {
                TrialBalance::fromTotals([$entry]);
                $this->fail("{$case} was accepted");
            } catch (InvalidArgumentException $e) {
                $this->assertInstanceOf($exception, $e, $case);
            }
        }
    }
}
