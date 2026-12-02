<?php

namespace Tests\Unit\Accounting;

use App\Support\Accounting\GoldStatement;
use App\Support\Accounting\GoldStatementRow;
use App\Support\Accounting\MoneyStatement;
use App\Support\Accounting\MoneyStatementRow;
use App\Support\Accounting\PartyLedger;
use App\Support\Accounting\PartyRef;
use App\Support\Gold\Weight;
use InvalidArgumentException;

/**
 * Money and gold statements. Customer 7 in the sample ledger: J5 (10 Jan) charges 60,000, J8 (20 Jan) pays 35,000.
 */
class PartyLedgerTest extends AccountingTestCase
{
    /** @param list<MoneyStatementRow> $rows */
    private function moneyRows(array $rows): array
    {
        return array_map(fn (MoneyStatementRow $r) => [$r->date->format('Y-m-d'), $r->debit->toString(), $r->credit->toString(), $r->balance->toString()], $rows);
    }

    /** @param list<GoldStatementRow> $rows */
    private function goldRows(array $rows): array
    {
        return array_map(fn (GoldStatementRow $r) => [
            $r->date->format('Y-m-d'), $r->purity,
            $r->weightIn->toString(), $r->weightOut->toString(), $r->fineIn->toString(), $r->fineOut->toString(),
            $r->balanceWeight->toString(), $r->balanceFine->toString(),
        ], $rows);
    }

    // ------------------------------------------------------------------ money

    public function test_a_customer_statement_has_a_running_balance_in_date_order(): void
    {
        $statement = PartyLedger::moneyStatement($this->sampleLedger(), PartyRef::customer(7), $this->ar);

        // 10 Jan: sale     debit 60,000  -> balance 60,000
        // 20 Jan: payment  credit 35,000 -> balance 60,000 - 35,000 = 25,000
        $this->assertSame([
            ['2026-01-10', '60000', '0', '60000'],
            ['2026-01-20', '0', '35000', '25000'],
        ], $this->moneyRows($statement->rows));
        $this->assertDec('0', $statement->openingBalance);
        $this->assertDec('60000', $statement->totalDebit());
        $this->assertDec('35000', $statement->totalCredit());
        $this->assertDec('25000', $statement->closingBalance());

        $this->assertSame([5, 8], array_map(fn (MoneyStatementRow $r) => $r->journalId, $statement->rows));
        $this->assertSame('Credit sale to customer 7', $statement->rows[0]->memo);
        $this->assertSame('customer:7', $statement->party->key());
        $this->assertSame('1100', $statement->account->code);
    }

    public function test_the_journals_may_be_supplied_in_any_order(): void
    {
        $ledger = $this->sampleLedger();
        $expected = $this->moneyRows(PartyLedger::moneyStatement($ledger, PartyRef::customer(7), $this->ar)->rows);

        $this->assertSame($expected, $this->moneyRows(PartyLedger::moneyStatement(array_reverse($ledger), PartyRef::customer(7), $this->ar)->rows));
        $shuffled = [$ledger[7], $ledger[0], $ledger[4], $ledger[2], $ledger[8], $ledger[1], $ledger[6], $ledger[3], $ledger[5]];
        $this->assertSame($expected, $this->moneyRows(PartyLedger::moneyStatement($shuffled, PartyRef::customer(7), $this->ar)->rows));
    }

    public function test_a_carried_in_opening_balance_shifts_every_running_balance(): void
    {
        $statement = PartyLedger::moneyStatement($this->sampleLedger(), PartyRef::customer(7), $this->ar, openingBalance: '5000.50');

        // opening 5,000.50 ; + 60,000 = 65,000.50 ; - 35,000 = 30,000.50
        $this->assertDec('5000.5', $statement->openingBalance);
        $this->assertSame([
            ['2026-01-10', '60000', '0', '65000.5'],
            ['2026-01-20', '0', '35000', '30000.5'],
        ], $this->moneyRows($statement->rows));
        $this->assertDec('30000.5', $statement->closingBalance());
    }

    public function test_journals_before_the_from_day_roll_into_the_opening_balance(): void
    {
        $ledger = $this->sampleLedger();
        $customer = PartyRef::customer(7);

        // from 15 Jan: the 10 Jan sale (60,000) is history -> opening 60,000 ; only the 20 Jan payment is listed
        $statement = PartyLedger::moneyStatement($ledger, $customer, $this->ar, $this->at('2026-01-15'));
        $this->assertDec('60000', $statement->openingBalance);
        $this->assertSame([['2026-01-20', '0', '35000', '25000']], $this->moneyRows($statement->rows));
        $this->assertDec('25000', $statement->closingBalance());

        // plus a carried-in 1,000 from before the books: opening 61,000, balance 61,000 - 35,000 = 26,000
        $withCarried = PartyLedger::moneyStatement($ledger, $customer, $this->ar, $this->at('2026-01-15'), openingBalance: '1000');
        $this->assertDec('61000', $withCarried->openingBalance);
        $this->assertDec('26000', $withCarried->closingBalance());

        // the from day itself is inclusive: from 10 Jan keeps the sale as a row
        $inclusive = PartyLedger::moneyStatement($ledger, $customer, $this->ar, $this->at('2026-01-10'));
        $this->assertDec('0', $inclusive->openingBalance);
        $this->assertCount(2, $inclusive->rows);
    }

    public function test_journals_after_the_to_day_are_ignored(): void
    {
        $statement = PartyLedger::moneyStatement($this->sampleLedger(), PartyRef::customer(7), $this->ar, null, $this->at('2026-01-15'));

        $this->assertSame([['2026-01-10', '60000', '0', '60000']], $this->moneyRows($statement->rows));
        $this->assertDec('60000', $statement->closingBalance());
        $this->assertSame('2026-01-15', $statement->to?->format('Y-m-d'));
    }

    public function test_a_supplier_statement_is_read_on_the_credit_side(): void
    {
        $statement = PartyLedger::moneyStatement($this->sampleLedger(), PartyRef::supplier(1), $this->ap);

        // 2 Jan: bought on credit  credit 300,000 -> we owe 300,000
        // 25 Jan: part payment     debit 100,000  -> we owe 300,000 - 100,000 = 200,000
        $this->assertSame([
            ['2026-01-02', '0', '300000', '300000'],
            ['2026-01-25', '100000', '0', '200000'],
        ], $this->moneyRows($statement->rows));
        $this->assertDec('200000', $statement->closingBalance());
    }

    public function test_a_partner_capital_statement(): void
    {
        $statement = PartyLedger::moneyStatement($this->sampleLedger(), PartyRef::partner(1), $this->capital);

        $this->assertSame([['2026-01-01', '0', '500000', '500000']], $this->moneyRows($statement->rows));
    }

    public function test_only_lines_of_the_right_party_and_account_are_listed(): void
    {
        $ledger = $this->sampleLedger();

        // customer 7 never touched the advances account
        $none = PartyLedger::moneyStatement($ledger, PartyRef::customer(7), $this->advances, openingBalance: '123.45');
        $this->assertSame([], $none->rows);
        $this->assertDec('123.45', $none->closingBalance(), 'no rows: closing = opening');

        // customer 8 has no lines at all; the untagged bank line of J8 does not belong to customer 7
        $this->assertSame([], PartyLedger::moneyStatement($ledger, PartyRef::customer(8), $this->ar)->rows);
        $this->assertSame([], PartyLedger::moneyStatement($ledger, PartyRef::customer(7), $this->bank)->rows);

        // same id, different kind of party
        $this->assertSame([], PartyLedger::moneyStatement($ledger, PartyRef::supplier(7), $this->ar)->rows);
    }

    public function test_an_overpaying_customer_has_a_negative_balance(): void
    {
        $paid = $this->draft('2026-02-01', 'advance')
            ->debit($this->cash, '30000.00')->credit($this->ar, '30000.00', PartyRef::customer(9))->finalize();

        $statement = PartyLedger::moneyStatement([$paid], PartyRef::customer(9), $this->ar);

        $this->assertSame([['2026-02-01', '0', '30000', '-30000']], $this->moneyRows($statement->rows));
    }

    public function test_entries_of_one_day_are_ordered_by_time_and_then_by_input_order(): void
    {
        $customer = PartyRef::customer(5);
        $afternoon = $this->draft('2026-02-01')->withDate($this->at('2026-02-01', '15:00:00'))
            ->debit($this->ar, '100.00', $customer)->credit($this->sales, '100.00')->finalize();
        $morning = $this->draft('2026-02-01')->withDate($this->at('2026-02-01', '09:00:00'))
            ->debit($this->cash, '30.00')->credit($this->ar, '30.00', $customer)->finalize();

        // supplied afternoon-first; the statement is chronological: 09:00 credit 30 (-30), then 15:00 debit 100 (70)
        $statement = PartyLedger::moneyStatement([$afternoon, $morning], $customer, $this->ar);
        $this->assertSame([
            ['2026-02-01', '0', '30', '-30'],
            ['2026-02-01', '100', '0', '70'],
        ], $this->moneyRows($statement->rows));

        // identical timestamps keep the input order: +10 then +20 -> 10, 30
        $x = $this->draft('2026-02-02')->debit($this->ar, '10.00', $customer)->credit($this->sales, '10.00')->finalize();
        $y = $this->draft('2026-02-02')->debit($this->ar, '20.00', $customer)->credit($this->sales, '20.00')->finalize();
        $this->assertSame(['10', '30'], array_map(fn (MoneyStatementRow $r) => $r->balance->toString(), PartyLedger::moneyStatement([$x, $y], $customer, $this->ar)->rows));
        $this->assertSame(['20', '30'], array_map(fn (MoneyStatementRow $r) => $r->balance->toString(), PartyLedger::moneyStatement([$y, $x], $customer, $this->ar)->rows));
    }

    public function test_a_line_memo_wins_over_the_journal_memo_on_the_row(): void
    {
        $customer = PartyRef::customer(5);
        $journal = $this->draft('2026-02-01', 'Sale #9')
            ->debit($this->ar, '100.00', $customer, 'ring 22K')->credit($this->sales, '100.00')->finalize();
        $plain = $this->draft('2026-02-02', 'Sale #10')
            ->debit($this->ar, '50.00', $customer)->credit($this->sales, '50.00')->finalize();

        $rows = PartyLedger::moneyStatement([$journal, $plain], $customer, $this->ar)->rows;

        $this->assertSame(['ring 22K', 'Sale #10'], array_map(fn (MoneyStatementRow $r) => $r->memo, $rows));
    }

    public function test_the_branch_filter_applies_to_statements(): void
    {
        $ledger = $this->sampleLedger(); // customer 7's journals are both in branch 2

        $this->assertSame([], PartyLedger::moneyStatement($ledger, PartyRef::customer(7), $this->ar, branchId: 1)->rows);
        $this->assertCount(2, PartyLedger::moneyStatement($ledger, PartyRef::customer(7), $this->ar, branchId: 2)->rows);
    }

    public function test_a_reversed_charge_brings_the_party_back_to_zero(): void
    {
        $customer = PartyRef::customer(5);
        $sale = $this->draft('2026-02-01')->debit($this->ar, '500.00', $customer)->credit($this->sales, '500.00')->finalize();
        $reversal = $sale->reverse($this->at('2026-02-02'), 'sale cancelled')->finalize();

        $statement = PartyLedger::moneyStatement([$sale, $reversal], $customer, $this->ar);

        $this->assertSame([
            ['2026-02-01', '500', '0', '500'],
            ['2026-02-02', '0', '500', '0'],
        ], $this->moneyRows($statement->rows));
        $this->assertDec('0', $statement->closingBalance());
    }

    public function test_carried_in_opening_figures_have_the_precision_of_posted_lines(): void
    {
        $ledger = $this->sampleLedger();
        $customer = PartyRef::customer(7);

        // paisa and 0.00001 g are the limits, and a negative opening (party on the other side) is fine
        $this->assertDec('-0.01', PartyLedger::moneyStatement($ledger, $customer, $this->advances, openingBalance: '-0.01')->openingBalance);
        $gold = PartyLedger::goldStatement($ledger, $customer, $this->custGoldDue, openingWeight: '0.00001', openingFine: '-0.00001');
        $this->assertDec('0.00001', $gold->openingWeight);
        $this->assertDec('-0.00001', $gold->openingFine);

        foreach ([
            'money opening with 3 decimals' => fn () => PartyLedger::moneyStatement($ledger, $customer, $this->ar, openingBalance: '1.005'),
            'gold opening weight with 6 decimals' => fn () => PartyLedger::goldStatement($ledger, $customer, $this->custGoldDue, openingWeight: '1.000001'),
            'gold opening fine with 6 decimals' => fn () => PartyLedger::goldStatement($ledger, $customer, $this->custGoldDue, openingFine: '0.000001'),
        ] as $case => $call) {
            try {
                $call();
                $this->fail("{$case} was accepted");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('decimal places', $e->getMessage(), $case);
            }
        }
    }

    public function test_statements_validate_their_arguments(): void
    {
        $ledger = $this->sampleLedger();

        foreach ([
            'a gold account for a money statement' => fn () => PartyLedger::moneyStatement($ledger, PartyRef::customer(7), $this->custGoldDue),
            'a money account for a gold statement' => fn () => PartyLedger::goldStatement($ledger, PartyRef::customer(7), $this->ar),
            'a money period that ends before it starts' => fn () => PartyLedger::moneyStatement($ledger, PartyRef::customer(7), $this->ar, $this->at('2026-02-01'), $this->at('2026-01-01')),
            'a gold period that ends before it starts' => fn () => PartyLedger::goldStatement($ledger, PartyRef::customer(7), $this->custGoldDue, $this->at('2026-02-01'), $this->at('2026-01-01')),
            'a float opening balance' => fn () => PartyLedger::moneyStatement($ledger, PartyRef::customer(7), $this->ar, openingBalance: 12.5),
        ] as $case => $call) {
            try {
                $call();
                $this->fail("{$case} was accepted");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ------------------------------------------------------------------ gold

    private function customerSevenGold(): array
    {
        return [
            $this->lendGold('2026-02-01', Weight::fromBhori(2)->grams()->toString(), self::TWO_BHORI_FINE_22K),
            $this->takeGoldBack('2026-02-10', Weight::fromBhori(1)->grams()->toString(), self::ONE_BHORI_FINE_22K),
        ];
    }

    public function test_two_bhori_out_and_one_back_is_one_bhori_due_in_the_gold_statement(): void
    {
        $statement = PartyLedger::goldStatement($this->customerSevenGold(), PartyRef::customer(7), $this->custGoldDue);

        // 1 Feb: lent 2 bhori  in 23.328 g (fine 21.384) -> balance 23.328 g / 21.384 g
        // 10 Feb: 1 bhori back out 11.664 g (fine 10.692) -> balance 23.328 - 11.664 = 11.664 g ; 21.384 - 10.692 = 10.692 g
        $this->assertSame([
            ['2026-02-01', '22K', '23.328', '0', '21.384', '0', '23.328', '21.384'],
            ['2026-02-10', '22K', '0', '11.664', '0', '10.692', '11.664', '10.692'],
        ], $this->goldRows($statement->rows));

        $this->assertDec('23.328', $statement->totalWeightIn());
        $this->assertDec('11.664', $statement->totalWeightOut());
        $this->assertDec('21.384', $statement->totalFineIn());
        $this->assertDec('10.692', $statement->totalFineOut());
        $this->assertDec('11.664', $statement->closingWeight());
        $this->assertDec('10.692', $statement->closingFine());
        $this->assertTrue(Weight::fromGrams($statement->closingWeight())->eq(Weight::fromBhori(1)), 'exactly one bhori');
    }

    public function test_a_gold_statement_with_carried_in_and_rolled_up_opening_figures(): void
    {
        $journals = $this->customerSevenGold();
        $customer = PartyRef::customer(7);

        // carried in 5.832 g (fine 5.346): 5.832 + 23.328 = 29.16 ; - 11.664 = 17.496   fine 5.346 + 21.384 = 26.73 ; - 10.692 = 16.038
        $carried = PartyLedger::goldStatement($journals, $customer, $this->custGoldDue, openingWeight: '5.832', openingFine: '5.346');
        $this->assertSame(['29.16', '17.496'], array_map(fn (GoldStatementRow $r) => $r->balanceWeight->toString(), $carried->rows));
        $this->assertSame(['26.73', '16.038'], array_map(fn (GoldStatementRow $r) => $r->balanceFine->toString(), $carried->rows));
        $this->assertDec('5.832', $carried->openingWeight);

        // from 5 Feb: the loan is history -> opening 23.328 g / 21.384 g, one row (the return) -> 11.664 / 10.692
        $fromFeb5 = PartyLedger::goldStatement($journals, $customer, $this->custGoldDue, $this->at('2026-02-05'));
        $this->assertDec('23.328', $fromFeb5->openingWeight);
        $this->assertDec('21.384', $fromFeb5->openingFine);
        $this->assertCount(1, $fromFeb5->rows);
        $this->assertDec('11.664', $fromFeb5->closingWeight());
        $this->assertDec('10.692', $fromFeb5->closingFine());

        // to 5 Feb: only the loan
        $toFeb5 = PartyLedger::goldStatement($journals, $customer, $this->custGoldDue, null, $this->at('2026-02-05'));
        $this->assertCount(1, $toFeb5->rows);
        $this->assertDec('23.328', $toFeb5->closingWeight());
    }

    public function test_a_liability_gold_account_is_read_on_the_out_side(): void
    {
        $customer = PartyRef::customer(8);
        $deposit = $this->draft('2026-02-01')
            ->goldIn($this->goldStock, '22K', self::ONE_BHORI, self::ONE_BHORI_FINE_22K)
            ->goldOut($this->custGoldDeposit, '22K', self::ONE_BHORI, self::ONE_BHORI_FINE_22K, $customer)->finalize();
        $withdraw = $this->draft('2026-02-05')
            ->goldOut($this->goldStock, '22K', self::HALF_BHORI, self::HALF_BHORI_FINE_22K)
            ->goldIn($this->custGoldDeposit, '22K', self::HALF_BHORI, self::HALF_BHORI_FINE_22K, $customer)->finalize();

        $statement = PartyLedger::goldStatement([$deposit, $withdraw], $customer, $this->custGoldDeposit);

        // deposited 11.664 g (we owe it) -> 11.664 ; half a bhori taken back -> 11.664 - 5.832 = 5.832 ; fine 10.692 - 5.346 = 5.346
        $this->assertSame([
            ['2026-02-01', '22K', '0', '11.664', '0', '10.692', '11.664', '10.692'],
            ['2026-02-05', '22K', '5.832', '0', '5.346', '0', '5.832', '5.346'],
        ], $this->goldRows($statement->rows));
    }

    public function test_a_gold_statement_can_be_limited_to_one_purity_including_its_opening_roll_up(): void
    {
        $customer = PartyRef::customer(7);
        $journals = [
            $this->lendGold('2026-02-01', self::ONE_BHORI, self::ONE_BHORI_FINE_22K),                  // 22K +11.664 / 10.692
            $this->lendGold('2026-02-02', self::HALF_BHORI, self::HALF_BHORI, purity: '24K'),          // 24K +5.832 / 5.832
            $this->takeGoldBack('2026-02-03', self::HALF_BHORI, self::HALF_BHORI_FINE_22K),            // 22K -5.832 / 5.346
        ];

        $all = PartyLedger::goldStatement($journals, $customer, $this->custGoldDue);
        $this->assertCount(3, $all->rows);
        $this->assertDec('11.664', $all->closingWeight(), '11.664 + 5.832 - 5.832 (purities added as plain grams)');
        $this->assertDec('11.178', $all->closingFine(), '10.692 + 5.832 - 5.346');

        // purity given in lower case is normalised
        $only22 = PartyLedger::goldStatement($journals, $customer, $this->custGoldDue, purity: '22k');
        $this->assertSame('22K', $only22->purity);
        $this->assertSame(['22K', '22K'], array_map(fn (GoldStatementRow $r) => $r->purity, $only22->rows));
        $this->assertDec('5.832', $only22->closingWeight());
        $this->assertDec('5.346', $only22->closingFine());

        // from 3 Feb, 22K only: the 1 Feb loan rolls into the opening (11.664 / 10.692); the return is the single row -> 5.832 / 5.346
        $rolled = PartyLedger::goldStatement($journals, $customer, $this->custGoldDue, $this->at('2026-02-03'), purity: '22K');
        $this->assertDec('11.664', $rolled->openingWeight);
        $this->assertDec('10.692', $rolled->openingFine);
        $this->assertDec('5.832', $rolled->closingWeight());

        // and 24K from the same day has the whole 24K loan as opening and no rows
        $only24 = PartyLedger::goldStatement($journals, $customer, $this->custGoldDue, $this->at('2026-02-03'), purity: '24K');
        $this->assertSame([], $only24->rows);
        $this->assertDec('5.832', $only24->closingWeight());
    }

    public function test_the_money_and_gold_statements_of_one_journal_are_separate_results(): void
    {
        $customer = PartyRef::customer(7);
        // exchange: money Dr Inventory 99,000.00 / Cr AR 99,000.00 (customer 7), gold In old gold 12 g (11 fine) / Out customer deposits (customer 7)
        $exchange = $this->draft('2026-02-10', 'old gold exchange')
            ->debit($this->inventory, '99000.00')->credit($this->ar, '99000.00', $customer)
            ->goldIn($this->oldGold, '22K', '12', '11')
            ->goldOut($this->custGoldDeposit, '22K', '12', '11', $customer)
            ->finalize();

        $money = PartyLedger::moneyStatement([$exchange], $customer, $this->ar);
        $gold = PartyLedger::goldStatement([$exchange], $customer, $this->custGoldDeposit);

        $this->assertInstanceOf(MoneyStatement::class, $money);
        $this->assertInstanceOf(GoldStatement::class, $gold);
        $this->assertSame([['2026-02-10', '0', '99000', '-99000']], $this->moneyRows($money->rows), 'AR is an asset: a credit lowers it');
        $this->assertSame([['2026-02-10', '22K', '0', '12', '0', '11', '12', '11']], $this->goldRows($gold->rows));

        // nothing in a money statement is gold, nothing in a gold statement is money
        $this->assertFalse(property_exists($money, 'openingFine'));
        $this->assertFalse(property_exists($gold, 'openingBalance'));
        $this->assertSame([], PartyLedger::goldStatement([$exchange], $customer, $this->oldGold)->rows, 'the untagged old gold line is not the customer\'s');
    }

    public function test_a_reversed_gold_loan_brings_the_party_back_to_zero_in_weight_and_fine(): void
    {
        $loan = $this->lendGold('2026-02-01', self::TWO_BHORI, self::TWO_BHORI_FINE_22K);
        $reversal = $loan->reverse($this->at('2026-02-02'), 'lent by mistake')->finalize();

        $statement = PartyLedger::goldStatement([$loan, $reversal], PartyRef::customer(7), $this->custGoldDue);

        $this->assertCount(2, $statement->rows);
        $this->assertDec('0', $statement->closingWeight());
        $this->assertDec('0', $statement->closingFine());
    }
}
