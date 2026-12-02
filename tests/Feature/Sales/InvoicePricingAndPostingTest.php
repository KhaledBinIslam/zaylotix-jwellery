<?php

namespace Tests\Feature\Sales;

use App\Models\Item;
use App\Models\StockMovement;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Math\Decimal;
use App\Support\Sales\InvoiceService;

/** Hand-computed prices, the stored snapshot, and the ONE balanced journal (money AND fine gold) it posts. */
class InvoicePricingAndPostingTest extends SalesTestCase
{
    public function test_quote_is_the_hand_computed_price_per_line_and_in_total(): void
    {
        $a = $this->piece22();
        $b = $this->piece21();
        $this->actAs($this->owner);

        $q = InvoiceService::quote(['items' => [['item_id' => $a->id], ['item_id' => $b->id]]]);

        $this->assertSame('118000.00', $q['lines'][0]['gold_value']);
        $this->assertSame('1500.00', $q['lines'][0]['making_charge']);
        $this->assertSame('119500.00', $q['lines'][0]['line_total']);
        $this->assertSame('118000.00', $q['lines'][0]['rate_per_bhori']);
        $this->assertSame('book', $q['lines'][0]['rate_source']);
        $this->assertSame('56000.00', $q['lines'][1]['gold_value']);
        $this->assertSame('5600.00', $q['lines'][1]['wastage_value_amount']);
        $this->assertSame('1166.40', $q['lines'][1]['making_charge']);
        $this->assertSame('62766.40', $q['lines'][1]['line_total']);
        $this->assertSame('182266.40', $q['totals']['grand_total']);
        $this->assertSame('0.00', $q['totals']['round_off']);
    }

    public function test_a_manual_rate_is_used_exactly_and_marked_manual(): void
    {
        $a = $this->piece22();
        $this->actAs($this->owner);
        $q = InvoiceService::quote(['items' => [['item_id' => $a->id, 'rate' => '120000']]]);

        $this->assertSame('120000.00', $q['lines'][0]['gold_value']);
        $this->assertSame('manual', $q['lines'][0]['rate_source']);
        $this->assertNull($q['lines'][0]['rate_id']);
    }

    public function test_vat_discount_and_invoice_level_rounding_step(): void
    {
        // VAT 5 % on everything, round to 10 taka. Line: 119,500 − 500 = 119,000; VAT 5,950; total 124,950.
        // 21K line with 0.40 discount: 62,766.40 − 0.40 = 62,766.00; VAT 3,138.30; total 65,904.30.
        // sum 190,854.30 → nearest 10 = 190,850.00, round-off −4.30
        $this->setShop($this->shop, ['pricing' => ['vat_rate' => '5', 'vat_base' => 'all', 'round_step' => '10']]);
        $a = $this->piece22();
        $b = $this->piece21();
        $this->actAs($this->owner);

        $q = InvoiceService::quote(['items' => [['item_id' => $a->id, 'discount' => '500'], ['item_id' => $b->id, 'discount' => '0.40']]]);

        $this->assertSame('5950.00', $q['lines'][0]['tax']);
        $this->assertSame('124950.00', $q['lines'][0]['line_total']);
        $this->assertSame('3138.30', $q['lines'][1]['tax']);
        $this->assertSame('65904.30', $q['lines'][1]['line_total']);
        $this->assertSame('500.40', $q['totals']['discount_total']);
        $this->assertSame('9088.30', $q['totals']['tax_total']);
        $this->assertSame('-4.30', $q['totals']['round_off']);
        $this->assertSame('190850.00', $q['totals']['grand_total']);
    }

    public function test_issue_stores_the_snapshot_and_posts_one_balanced_journal_equal_to_it(): void
    {
        $this->setShop($this->shop, ['pricing' => ['vat_rate' => '5', 'vat_base' => 'all', 'round_step' => '10']]);
        $a = $this->piece22(attrs: ['cost_price' => '100000']);
        $b = $this->piece21();
        $party = $this->customer();

        $inv = $this->issue([
            'items' => [['item_id' => $a->id, 'discount' => '500'], ['item_id' => $b->id, 'discount' => '0.40']],
            'party_id' => $party->id,
            'payments' => [['method' => 'cash', 'amount' => '100000'], ['method' => 'bkash', 'amount' => '50000.50']],
            'expected_total' => '190850.00',
        ]);

        $inv->refresh();
        $this->assertSame('190850.00', $inv->grand_total);
        $this->assertSame('150000.50', $inv->paid_total);
        $this->assertSame('40849.50', $inv->due_total);
        $this->assertSame('INV-'.$this->shop->id.'-000001', $inv->number);
        $this->assertCount(2, $inv->lines);
        $this->assertSame('100000.00', $inv->lines[0]->cost_price);
        $this->assertNull($inv->lines[1]->cost_price);

        $j = $this->ledger()->find($inv->journal_id);
        $this->assertTrue($j->totalDebit()->eq($j->totalCredit()));
        $this->assertTrue($j->totalFineIn()->eq($j->totalFineOut()));
        $this->assertSame('invoice:'.$inv->id.':post', $j->idempotencyKey);

        $id = $inv->journal_id;
        $this->assertSame('100000.00', $this->moneyOn($id, T::CASH_IN_HAND, 'debit'));
        $this->assertSame('50000.50', $this->moneyOn($id, T::BKASH, 'debit'));
        $this->assertSame('40849.50', $this->moneyOn($id, T::ACCOUNTS_RECEIVABLE, 'debit'));
        $this->assertSame('500.40', $this->moneyOn($id, T::DISCOUNTS_GIVEN, 'debit'));
        $this->assertSame('4.30', $this->moneyOn($id, T::ROUNDING, 'debit'));
        $this->assertSame('100000.00', $this->moneyOn($id, T::COST_OF_GOODS_SOLD, 'debit'));    // only the item with a cost
        $this->assertSame('100000.00', $this->moneyOn($id, T::INVENTORY_VALUATION, 'credit'));
        $this->assertSame('179600.00', $this->moneyOn($id, T::SALES_GOLD_JEWELLERY, 'credit'));  // 118,000 + 56,000 + 5,600
        $this->assertSame('2666.40', $this->moneyOn($id, T::MAKING_CHARGE_INCOME, 'credit'));    // 1,500 + 1,166.40
        $this->assertSame('9088.30', $this->moneyOn($id, T::VAT_PAYABLE, 'credit'));

        // the journal equals the stored snapshot
        $this->assertTrue(Decimal::of($inv->subtotal)->sub($inv->discount_total)->add($inv->tax_total)->add($inv->round_off)->eq($inv->grand_total));
        $this->assertTrue(Decimal::of($inv->paid_total)->add($inv->due_total)->eq($inv->grand_total));
        $this->assertTrue(Decimal::of($inv->grand_total)->add('500.40')->add('4.30')->add('100000')->eq($j->totalDebit()));
    }

    public function test_a_positive_round_off_is_credited_to_rounding(): void
    {
        $this->setShop($this->shop, ['pricing' => ['round_step' => '100']]);
        $b = $this->piece21(); // 62,766.40 → 62,800.00, +33.60
        $inv = $this->issue(['items' => [['item_id' => $b->id]], 'payments' => $this->cash('62800')]);

        $this->assertSame('33.60', $inv->round_off);
        $this->assertSame('33.60', $this->moneyOn($inv->journal_id, T::ROUNDING, 'credit'));
    }

    public function test_sold_items_leave_stock_and_fine_grams_are_conserved(): void
    {
        $a = $this->piece22();
        $b = $this->piece21();
        $inv = $this->issue(['items' => [['item_id' => $a->id], ['item_id' => $b->id]], 'payments' => $this->cash('182266.40')]);

        foreach ([$a, $b] as $item) {
            $this->assertSame(Item::SOLD, Item::withoutGlobalScopes()->find($item->id)->status);
            $this->assertTrue(StockMovement::withoutGlobalScopes()->where('item_id', $item->id)->where('type', 'sold')
                ->where('reference_type', 'invoice')->where('reference_id', (string) $inv->id)->exists());
        }
        $stockFine = Decimal::of($a->fine_weight)->add($b->fine_weight)->toScale(5);
        $this->assertSame($stockFine, $this->fineOn($inv->journal_id, T::GOLD_SOLD, 'in'));
        $this->assertSame($stockFine, $this->fineOn($inv->journal_id, T::FINISHED_JEWELLERY_GOLD, 'out'));
        $this->assertSame('15.79500', $stockFine); // 11.664 × 22/24 = 10.692 + 5.832 × 21/24 = 5.103
    }
}
