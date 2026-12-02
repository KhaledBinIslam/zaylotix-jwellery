<?php

namespace Tests\Feature\Ledger;

use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\PartyRef;

/** Hand-checked party scenarios read from the database. */
class PartyBalancesTest extends LedgerTestCase
{
    public function test_two_bhori_out_one_bhori_back_leaves_exactly_one_bhori_due(): void
    {
        $c = PartyRef::customer(7);
        $this->ledger()->post($this->lendTwoBhori($c, '2026-03-01'));
        $this->ledger()->post(JournalDraft::on($this->day('2026-03-10'), 'Returned 1 bhori')
            ->goldOut($this->acc(T::CUSTOMER_GOLD_DUE), '22K', self::ONE_BHORI, self::ONE_BHORI_FINE, $c)
            ->goldIn($this->acc(T::GOLD_STOCK), '22K', self::ONE_BHORI, self::ONE_BHORI_FINE));

        $b = $this->ledger()->partyBalances($c);
        $due = $this->acc(T::CUSTOMER_GOLD_DUE);
        $this->assertSame('11.664', $b->goldWeight($due, '22K')->toString());
        $this->assertSame('10.692', $b->goldFine($due)->toString());
        $this->assertSame([], $b->money);

        $asOfFirst = $this->ledger()->partyBalances($c, $this->day('2026-03-05'));
        $this->assertSame('23.328', $asOfFirst->goldWeight($due, '22K')->toString(), 'as of a date before the return');
    }

    public function test_a_customer_can_owe_money_while_the_shop_owes_them_gold(): void
    {
        $c = PartyRef::customer(3);
        $this->ledger()->post(JournalDraft::on($this->day('2026-03-01'), 'Credit sale')
            ->debit($this->acc(T::ACCOUNTS_RECEIVABLE), '15000.00', $c)
            ->credit($this->acc(T::SALES_GOLD_JEWELLERY), '15000.00'));
        $this->ledger()->post(JournalDraft::on($this->day('2026-03-02'), 'Gold deposit')
            ->goldIn($this->acc(T::OLD_GOLD_STOCK), '22K', self::ONE_BHORI, self::ONE_BHORI_FINE)
            ->goldOut($this->acc(T::CUSTOMER_GOLD_DEPOSITS), '22K', self::ONE_BHORI, self::ONE_BHORI_FINE, $c));

        $b = $this->ledger()->partyBalances($c);
        $this->assertSame('15000', $b->moneyBalance($this->acc(T::ACCOUNTS_RECEIVABLE))->toString(), 'customer owes 15000 BDT');
        $this->assertSame('10.692', $b->goldFine($this->acc(T::CUSTOMER_GOLD_DEPOSITS))->toString(), 'shop owes 10.692 g fine');
        $this->assertSame('0', $b->goldFine($this->acc(T::CUSTOMER_GOLD_DUE))->toString());
    }

    public function test_worked_example_cash_sale_with_vat_and_old_gold_part_payment(): void
    {
        // 1 bhori 22K ornament: price 100000 + VAT 5% 5000 = 105000; customer gives old gold worth 40000, pays 65000 cash
        $c = PartyRef::customer(11);
        $this->ledger()->post(JournalDraft::on($this->day('2026-03-01'), 'Invoice 501')
            ->withSource('invoice', 501)->withIdempotencyKey('invoice:501:post')
            ->debit($this->acc(T::CASH_IN_HAND), '65000.00')
            ->debit($this->acc(T::INVENTORY_VALUATION), '40000.00', null, 'old gold taken in')
            ->credit($this->acc(T::SALES_GOLD_JEWELLERY), '100000.00')
            ->credit($this->acc(T::VAT_PAYABLE), '5000.00')
            ->goldIn($this->acc(T::OLD_GOLD_STOCK), '21K', '10.000', '8.750', $c)
            ->goldOut($this->acc(T::FINISHED_JEWELLERY_GOLD), '22K', self::ONE_BHORI, self::ONE_BHORI_FINE)
            ->goldIn($this->acc(T::GOLD_GAIN_LOSS), '24K', '1.942', '1.942'));

        $tb = $this->ledger()->trialBalance($this->day('2026-03-31'));
        $this->assertTrue($tb->isBalanced());
        $this->assertSame('5000', $tb->balanceOf($this->acc(T::VAT_PAYABLE))->toString());
        $this->assertSame('105000', $tb->totalDebit()->toString());
    }
}
