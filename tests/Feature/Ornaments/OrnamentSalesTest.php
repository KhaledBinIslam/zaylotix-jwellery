<?php

namespace Tests\Feature\Ornaments;

use App\Models\Invoice;
use App\Models\InvoiceOrnamentLine;
use App\Models\OrnamentMovement;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Sales\InvoiceService;
use App\Support\Sales\StaleQuoteException;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Ornament and mixed invoices. Hand-computed (no VAT unless said):
 *   3 × চোকার at 1,500.00 = 4,500.00, discount 100.00; 2 × ঝুমকা at 350.50 = 701.00
 *   subtotal 5,201.00 − 100.00 = grand 5,101.00
 *   cost: চোকার 3 of 10 at 6,000.00 = 1,800.00; ঝুমকা 2 of 7 at 840.70 = 1,681.40 / 7 = 240.20 → COGS 2,040.20
 */
class OrnamentSalesTest extends OrnamentTestCase
{
    public function test_an_ornaments_only_invoice_posts_the_hand_computed_journal(): void
    {
        [$a, $b] = $this->twoProducts();
        $inv = $this->issue(['ornaments' => [['product_id' => $a->id, 'quantity' => '3', 'discount' => '100'], ['product_id' => $b->id, 'quantity' => 2]],
            'payments' => $this->cash('5101'), 'expected_total' => '5101.00']);

        $this->assertSame('5201.00', $inv->subtotal);
        $this->assertSame('100.00', $inv->discount_total);
        $this->assertSame('5101.00', $inv->grand_total);
        $this->assertSame([
            '1010 D 5101.00  cash',
            '4015 C 5201.00',
            '5200 D 100.00',
            '5010 D 2040.20  ornaments',
            '1235 C 2040.20',
        ], $this->lines((int) $inv->journal_id));

        $lines = InvoiceOrnamentLine::where('invoice_id', $inv->id)->orderBy('id')->get();
        $this->assertSame(['CHK-1', 'JHM-1'], $lines->pluck('code')->all());
        $this->assertSame(['4400.00', '701.00'], $lines->pluck('line_total')->all());
        $this->assertSame(['1800.00', '240.20'], $lines->map(fn ($l) => $l->cost_total)->all());
        $this->assertSame(['600.00', '120.10'], $lines->map(fn ($l) => $l->unit_cost)->all());
        $this->assertSame(7, $this->qtyAt($a));
        $this->assertSame(5, $this->qtyAt($b));
        $this->assertSame('4200.00', $this->valueAt($a));
        $this->assertSame('600.50', $this->valueAt($b));
        $this->assertSame($this->stockValue(), $this->balance(T::ORNAMENT_INVENTORY));
    }

    public function test_mixed_invoice_with_vat_and_rounding(): void
    {
        $this->setShop($this->shop, ['pricing' => ['vat_rate' => '5', 'vat_base' => 'all', 'round_step' => '10']]);
        [$a] = $this->twoProducts();
        $ring = $this->piece22();   // gold 118,000.00 + making 1,500.00 = 119,500.00, cost none
        // gold VAT 5 % of 119,500.00 = 5,975.00; ornaments 2 × 1,500.00 = 3,000.00, VAT 150.00
        // before rounding 119,500 + 5,975 + 3,000 + 150 = 128,625.00 → rounded to 10 = 128,630.00 (+5.00)
        $this->actAs($this->owner);
        $q = InvoiceService::quote(['items' => [['item_id' => $ring->id]], 'ornaments' => [['product_id' => $a->id, 'quantity' => '2']]]);
        $this->assertSame('122500.00', $q['totals']['subtotal']);
        $this->assertSame('6125.00', $q['totals']['tax_total']);
        $this->assertSame('128630.00', $q['totals']['grand_total']);
        $this->assertSame('5.00', $q['totals']['round_off']);
        $this->assertSame('3150.00', $q['ornament_lines'][0]['line_total']);

        $party = $this->customer();
        $inv = $this->issue(['items' => [['item_id' => $ring->id]], 'ornaments' => [['product_id' => $a->id, 'quantity' => '2']],
            'party_id' => $party->id, 'payments' => $this->cash('100000'), 'expected_total' => '128630.00']);
        $this->assertSame([
            '1010 D 100000.00  cash',
            "1100 D 28630.00 customer:{$party->id}",
            '4010 C 118000.00',
            '4020 C 1500.00',
            '4015 C 3000.00',
            '2040 C 6125.00',
            '5900 C 5.00',
            '5010 D 1200.00  ornaments',
            '1235 C 1200.00',
        ], $this->lines((int) $inv->journal_id));
        $this->assertSame('sold', $ring->fresh()->status);
        $this->assertSame(8, $this->qtyAt($a));
    }

    public function test_a_gold_only_invoice_journal_is_byte_for_byte_unchanged(): void
    {
        // the expected lines are exactly what the pre-ornaments journalFor() posted for this sale
        $expected = ['1010 D 119500.00  cash', '4010 C 118000.00', '4020 C 1500.00'];
        $on = $this->issue(['items' => [['item_id' => $this->piece22()->id]], 'payments' => $this->cash('119500')]);
        $this->disableOrnaments($this->shop);
        $off = $this->issue(['items' => [['item_id' => $this->piece22()->id]], 'payments' => $this->cash('119500')]);
        $this->assertSame($expected, $this->lines((int) $on->journal_id));
        $this->assertSame($expected, $this->lines((int) $off->journal_id));
        $gold = fn ($id) => DB::table('journal_gold_lines')->where('journal_id', $id)->orderBy('id')->get(['account_id', 'direction', 'purity', 'weight_grams', 'fine_grams'])
            ->map(fn ($r) => [$r->account_id, $r->direction, $r->purity, (string) $r->weight_grams, (string) $r->fine_grams])->all();
        $this->assertSame($gold($on->journal_id), $gold($off->journal_id));
        $this->assertCount(2, $gold($on->journal_id));
        $this->assertArrayNotHasKey('ornament_lines', (function () {
            $this->actAs($this->owner);

            return InvoiceService::quote(['items' => [['item_id' => $this->piece22()->id]]]);
        })());
    }

    public function test_cancel_restores_pieces_and_cost_and_reverses(): void
    {
        [$a, $b] = $this->twoProducts();
        $inv = $this->issue(['ornaments' => [['product_id' => $a->id, 'quantity' => '3'], ['product_id' => $b->id, 'quantity' => '2']], 'payments' => $this->cash('5201')]);
        $this->actAs($this->owner);
        InvoiceService::cancel($inv, 'ভুল বিল', $this->owner);
        $this->assertSame(10, $this->qtyAt($a));
        $this->assertSame(7, $this->qtyAt($b));
        $this->assertSame('6000.00', $this->valueAt($a));
        $this->assertSame('840.70', $this->valueAt($b));
        $this->assertSame('6840.70', $this->balance(T::ORNAMENT_INVENTORY));
        $this->assertSame('0.00', $this->balance(T::SALES_ORNAMENTS));
        $this->assertSame(2, OrnamentMovement::withoutGlobalScopes()->where('type', 'returned')->count());
        $this->assertSame(Invoice::CANCELLED, $inv->fresh()->status);
    }

    public function test_stock_never_goes_negative_the_second_till_loses(): void
    {
        [$a] = $this->twoProducts();
        // both tills priced the cart while 10 were in stock; the first sale takes 7
        $this->actAs($this->owner);
        $quote = InvoiceService::quote(['ornaments' => [['product_id' => $a->id, 'quantity' => '7']]]);
        $this->issue(['ornaments' => [['product_id' => $a->id, 'quantity' => '7']], 'payments' => $this->cash('10500'), 'expected_total' => $quote['totals']['grand_total']]);
        try {
            $this->issue(['ornaments' => [['product_id' => $a->id, 'quantity' => '7']], 'payments' => $this->cash('10500'), 'expected_total' => $quote['totals']['grand_total']]);
            $this->fail('the second sale of the same pieces must be refused');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('3', json_encode($e->errors(), JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame(3, $this->qtyAt($a));
        $this->assertSame(1, Invoice::count());
    }

    public function test_the_lock_rechecks_quantity_even_when_the_quote_passed(): void
    {
        // mutation check: if sell() trusted the quote, this would drive stock below zero
        [$a] = $this->twoProducts();
        $this->actAs($this->owner);
        DB::beginTransaction();
        try {
            $fake = Invoice::create(['shop_id' => $this->shop->id, 'business_id' => $this->shop->id, 'number' => 'T-1', 'client_uuid' => 't-1', 'issue_date' => now()->toDateString(),
                'status' => 'posted', 'subtotal' => '0', 'discount_total' => '0', 'tax_total' => '0', 'round_off' => '0', 'grand_total' => '0', 'paid_total' => '0', 'due_total' => '0', 'created_by' => $this->owner->id]);
            $this->expectException(ValidationException::class);
            \App\Support\Ornaments\OrnamentService::sell($a->id, 11, $fake, $this->owner->id);
        } finally {
            DB::rollBack();
            $this->assertSame(10, $this->qtyAt($a));
        }
    }

    public function test_the_issue_is_atomic(): void
    {
        [$a] = $this->twoProducts();
        InvoiceService::$afterJournal = fn () => throw new RuntimeException('boom');
        try {
            $this->issue(['ornaments' => [['product_id' => $a->id, 'quantity' => '2']], 'payments' => $this->cash('3000')]);
            $this->fail('expected boom');
        } catch (RuntimeException) {
        }
        InvoiceService::$afterJournal = null;
        $this->assertSame(10, $this->qtyAt($a));
        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, InvoiceOrnamentLine::count());
        $this->assertSame(0, OrnamentMovement::withoutGlobalScopes()->where('type', 'sold')->count());
    }

    public function test_stale_total_manual_price_and_permissions(): void
    {
        [$a] = $this->twoProducts();
        try {
            $this->issue(['ornaments' => [['product_id' => $a->id, 'quantity' => '1']], 'payments' => $this->cash('1400'), 'expected_total' => '1400.00']);
            $this->fail('stale');
        } catch (StaleQuoteException $e) {
            $this->assertSame('1500.00', $e->quote['totals']['grand_total']);
        }

        $cashier = $this->staff(['pos.sell']);
        foreach ([['price' => '1400'], ['discount' => '50']] as $extra) {
            try {
                $this->issue(['ornaments' => [['product_id' => $a->id, 'quantity' => '1'] + $extra], 'payments' => $this->cash('1400')], $cashier);
                $this->fail('needs sales.discount');
            } catch (ValidationException) {
            }
        }
        $inv = $this->issue(['ornaments' => [['product_id' => $a->id, 'quantity' => '1', 'price' => '1400']], 'payments' => $this->cash('1400')]);
        $this->assertSame('manual', InvoiceOrnamentLine::where('invoice_id', $inv->id)->value('price_source'));
        $this->assertSame('1400.00', $inv->grand_total);
    }

    public function test_bad_ornament_rows_are_refused(): void
    {
        [$a] = $this->twoProducts();
        $this->actAs($this->owner);
        $refused = 0;
        foreach ([
            [['product_id' => $a->id, 'quantity' => '0']],
            [['product_id' => $a->id, 'quantity' => '1.5']],
            [['product_id' => $a->id, 'quantity' => '11']],
            [['product_id' => $a->id, 'quantity' => '1'], ['product_id' => $a->id, 'quantity' => '1']],
            [['product_id' => 999999, 'quantity' => '1']],
            [['product_id' => $a->id, 'quantity' => '1', 'discount' => '1500.01']],
        ] as $rows) {
            try {
                InvoiceService::quote(['ornaments' => $rows]);
                $this->fail('refused: '.json_encode($rows));
            } catch (ValidationException) {
                $refused++;
            }
        }
        $this->assertSame(6, $refused);
        Tenancy::clear();
    }

    public function test_mutation_checks_the_tests_would_catch(): void
    {
        // 1) moving average: 2 at 10.00 + 1 at 10.01 = 30.01 for 3 pieces. One by one: 30.01/3 = 10.0033 → 10.00;
        //    20.01/2 = 10.005 → 10.01 (half up); the last takes exactly what is left, 10.00. Nothing is lost or invented.
        $p = $this->product(['code' => 'MUT', 'sale_price' => '25']);
        $this->receive($p, 2, '10');
        $this->receive($p, 1, '10.01');
        $costs = [];
        foreach ([1, 2, 3] as $_) {
            $inv = $this->issue(['ornaments' => [['product_id' => $p->id, 'quantity' => '1']], 'payments' => $this->cash('25')]);
            $costs[] = InvoiceOrnamentLine::where('invoice_id', $inv->id)->value('cost_total');
        }
        $this->assertSame(['10.00', '10.01', '10.00'], $costs);
        $this->assertSame('0.00', $this->valueAt($p));
        $this->assertSame('0.00', $this->balance(T::ORNAMENT_INVENTORY));

        // 2) VAT is on (subtotal − discount), not on the subtotal: 1,500.00 − 100.00 = 1,400.00 × 5 % = 70.00 (not 75.00)
        $this->setShop($this->shop, ['pricing' => ['vat_rate' => '5', 'vat_base' => 'making_only']]);
        $q = $this->product(['code' => 'VAT']);
        $this->receive($q, 1, '600');
        $this->actAs($this->owner);
        $line = InvoiceService::quote(['ornaments' => [['product_id' => $q->id, 'quantity' => '1', 'discount' => '100']]])['ornament_lines'][0];
        $this->assertSame(['1400.00', '70.00', '1470.00'], [$line['taxable'], $line['tax'], $line['line_total']]);

        // 3) the cost of ornaments leaves ORNAMENT_INVENTORY, never the gold jewellery valuation account
        $this->assertSame('0.00', $this->balance(T::INVENTORY_VALUATION));
        $this->assertSame('30.01', $this->balance(T::COST_OF_GOODS_SOLD));
    }
    private function staff(array $perms)
    {
        return \App\Models\User::create(['shop_id' => $this->shop->id, 'name' => 'Cashier', 'phone' => '0171'.random_int(1000000, 9999999), 'password' => 'Secret-pass-123!',
            'role' => 'staff', 'permissions' => $perms, 'lang' => 'bn', 'is_active' => true]);
    }
}
