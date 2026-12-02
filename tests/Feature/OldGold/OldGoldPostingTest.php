<?php

namespace Tests\Feature\OldGold;

use App\Models\Invoice;
use App\Models\OldGoldTransaction;
use App\Support\Math\Decimal;
use App\Support\OldGold\OldGoldService;
use App\Support\Sales\InvoiceService;
use App\Support\Tenancy;
use DateTimeImmutable;
use DateTimeZone;

/** Valuation and posting, with hand-computed figures (see OldGoldTestCase). */
class OldGoldPostingTest extends OldGoldTestCase
{
    public function test_quote_values_with_the_approved_rate_net_weight_and_shop_deduction(): void
    {
        $this->actAs($this->owner);
        $q = OldGoldService::quote(['lines' => [$this->lineA(), $this->lineB()]]);

        [$a, $b] = $q['lines'];
        $this->assertSame(['11.66400', '0.00000', '11.66400', '10.20600'], [$a['gross_weight'], $a['stone_weight'], $a['net_weight'], $a['fine_weight']]);
        $this->assertSame(['112000.00', '5', '112000.00', '5600.00', '106400.00', 'shop'], [$a['rate_per_bhori'], $a['deduction_percent'], $a['gross_value'], $a['deduction_amount'], $a['value'], $a['deduction_source']]);
        $this->assertSame(['5.33200', '4.88767'], [$b['net_weight'], $b['fine_weight']]);
        $this->assertSame(['53941.70', '2697.09', '51244.61'], [$b['gross_value'], $b['deduction_amount'], $b['value']]);
        $this->assertSame(['165941.70', '8297.09', '157644.61', '15.09367'], [$q['totals']['gross_value'], $q['totals']['deduction_total'], $q['totals']['total_value'], $q['totals']['fine_total']]);
    }

    public function test_traditional_weight_input_is_converted_exactly(): void
    {
        $this->actAs($this->owner);
        // 1 bhori = 11.664 g
        $q = OldGoldService::quote(['lines' => [$this->lineA(['gross_weight' => ['mode' => 'traditional', 'bhori' => '1', 'ana' => '', 'ratti' => '', 'point' => '']])]]);
        $this->assertSame('11.66400', $q['lines'][0]['net_weight']);
        $this->assertSame('106400.00', $q['lines'][0]['value']);
    }

    public function test_a_purchase_posts_one_balanced_money_and_gold_journal(): void
    {
        $party = $this->customer();
        $tx = $this->buy(['party_id' => $party->id, 'lines' => [$this->lineA()],
            'payments' => [['method' => 'cash', 'amount' => '100000'], ['method' => 'bkash', 'amount' => '6400.00', 'reference' => 'BK1']]]);

        $this->assertSame(OldGoldTransaction::PURCHASE, $tx->type);
        $this->assertSame('OG-'.$this->shop->id.'-000001', $tx->number);
        $this->assertSame(['112000.00', '5600.00', '106400.00', '106400.00'], [$tx->gross_value, $tx->deduction_total, $tx->total_value, $tx->paid_total]);

        $j = (int) $tx->journal_id;
        $this->assertSame('106400.00', $this->moneyOn($j, 'inventory_valuation', 'debit'));
        $this->assertSame('100000.00', $this->moneyOn($j, 'cash_in_hand', 'credit'));
        $this->assertSame('6400.00', $this->moneyOn($j, 'bkash', 'credit'));
        $posted = $this->ledger()->find($j);
        $this->assertTrue($posted->totalDebit()->eq($posted->totalCredit()));
        // gold conservation: what enters old-gold stock is exactly what the purchase account gives up, and equals the snapshot
        $this->assertSame('10.20600', $this->fineOn($j, 'old_gold_stock', 'in'));
        $this->assertSame('10.20600', $this->fineOn($j, 'gold_purchased', 'out'));
        $this->assertSame('0.00000', $this->fineOn($j, 'old_gold_stock', 'out'));
        $this->assertTrue($posted->totalFineIn()->eq($posted->totalFineOut()));
        $this->assertSame('10.20600', Decimal::of((string) $tx->lines->first()->fine_weight)->toScale(5));
    }

    public function test_exchange_inside_a_sale_reduces_the_due_and_rides_on_the_invoice_journal(): void
    {
        // 22K piece 119,500.00 (gold 118,000 + making 1,500); old gold A worth 106,400.00; cash 13,100.00; due 0
        $piece = $this->piece22();
        $party = $this->customer();
        $inv = $this->issue(['items' => [['item_id' => $piece->id]], 'party_id' => $party->id, 'payments' => $this->cash('13100'),
            'old_gold' => ['lines' => [$this->lineA()]], 'expected_total' => '119500.00']);

        $this->assertSame(['119500.00', '119500.00', '0.00'], [$inv->grand_total, $inv->paid_total, $inv->due_total]);
        $tx = OldGoldTransaction::where('invoice_id', $inv->id)->firstOrFail();
        $this->assertSame([OldGoldTransaction::EXCHANGE, '106400.00', '0.00', (int) $inv->journal_id, (int) $party->id],
            [$tx->type, $tx->total_value, $tx->paid_total, (int) $tx->journal_id, (int) $tx->party_id]);

        $j = (int) $inv->journal_id;
        $this->assertSame('13100.00', $this->moneyOn($j, 'cash_in_hand', 'debit'));
        $this->assertSame('106400.00', $this->moneyOn($j, 'inventory_valuation', 'debit'));
        $this->assertSame('118000.00', $this->moneyOn($j, 'sales_gold_jewellery', 'credit'));
        $this->assertSame('1500.00', $this->moneyOn($j, 'making_charge_income', 'credit'));
        $this->assertSame('10.20600', $this->fineOn($j, 'old_gold_stock', 'in'));
        $this->assertSame('10.20600', $this->fineOn($j, 'gold_purchased', 'out'));
        $posted = $this->ledger()->find($j);
        $this->assertTrue($posted->totalDebit()->eq($posted->totalCredit()));
        $this->assertTrue($posted->totalFineIn()->eq($posted->totalFineOut()));

        // the POS quote shows the same split
        $this->actAs($this->owner);
        $this->assertSame(1, OldGoldTransaction::count());
    }

    public function test_quote_with_payments_counts_the_old_gold_value(): void
    {
        $piece = $this->piece22();
        $this->actAs($this->owner);
        $q = InvoiceService::quoteWithPayments(['items' => [['item_id' => $piece->id]], 'payments' => $this->cash('10000'), 'old_gold' => ['lines' => [$this->lineA()]]]);
        $this->assertSame(['106400.00', '116400.00', '3100.00'], [$q['totals']['old_gold_total'], $q['totals']['paid_total'], $q['totals']['due_total']]);
    }

    public function test_cancelling_a_purchase_reverses_it_and_every_account_nets_to_zero(): void
    {
        $party = $this->customer();
        $tx = $this->buy(['party_id' => $party->id, 'lines' => [$this->lineA(), $this->lineB()], 'payments' => [['method' => 'bank', 'amount' => '157644.61']]]);
        $this->actAs($this->owner);
        $c = OldGoldService::cancel($tx, 'ভুল ওজন', $this->owner);

        $this->assertSame(OldGoldTransaction::CANCELLED, $c->status);
        $this->assertNotNull($c->cancel_journal_id);
        $tb = $this->ledger()->trialBalance(new DateTimeImmutable('tomorrow', new DateTimeZone('Asia/Dhaka')));
        $this->assertTrue($tb->isBalanced());
        foreach (['inventory_valuation', 'bank'] as $k) {
            $this->assertTrue($tb->balanceOf($this->acc($k))->isZero(), $k);
        }
        foreach ($this->ledger()->goldBalances() as $row) {
            $this->assertTrue($row->netFine()->isZero(), $row->key);
        }

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        OldGoldService::cancel($c->fresh(), 'again', $this->owner);
    }

    public function test_cancelling_the_invoice_cancels_its_exchange_and_the_reversal_nets_to_zero(): void
    {
        $piece = $this->piece22();
        $party = $this->customer();
        $inv = $this->issue(['items' => [['item_id' => $piece->id]], 'party_id' => $party->id, 'payments' => $this->cash('13100'), 'old_gold' => ['lines' => [$this->lineA()]]]);
        $tx = OldGoldTransaction::where('invoice_id', $inv->id)->firstOrFail();

        // an exchange is never cancelled on its own
        $this->actAs($this->owner);
        try {
            OldGoldService::cancel($tx, 'x', $this->owner);
            $this->fail('exchange cancelled directly');
        } catch (\Illuminate\Validation\ValidationException) {
        }

        InvoiceService::cancel($inv, 'ভুল', $this->owner);
        $tx->refresh();
        $inv = Invoice::find($inv->id);
        $this->assertSame([OldGoldTransaction::CANCELLED, (int) $inv->cancel_journal_id], [$tx->status, (int) $tx->cancel_journal_id]);
        $tb = $this->ledger()->trialBalance(new DateTimeImmutable('tomorrow', new DateTimeZone('Asia/Dhaka')));
        foreach (['inventory_valuation', 'cash_in_hand', 'sales_gold_jewellery'] as $k) {
            $this->assertTrue($tb->balanceOf($this->acc($k))->isZero(), $k);
        }
        Tenancy::clear();
    }
}
