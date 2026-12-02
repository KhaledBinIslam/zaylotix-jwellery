<?php

namespace Tests\Feature\OldGold;

use App\Support\Tenancy;

/**
 * Gap 1: an exchange invoice's Show/Print carry the old-gold part (from the stored old-gold snapshot) and the
 * money / old-gold split of paid_total. Hand figures (fixture A): old gold 106,400.00, cash 13,100.00, paid 119,500.00.
 */
class InvoiceOldGoldDisplayTest extends OldGoldTestCase
{
    public function test_show_and_print_carry_old_gold_lines_and_split(): void
    {
        $piece = $this->piece22();
        $p = $this->customer();
        $inv = $this->issue(['items' => [['item_id' => $piece->id]], 'party_id' => $p->id, 'payments' => $this->cash('13100'), 'old_gold' => ['lines' => [$this->lineA()]]]);
        Tenancy::clear();

        $check = fn ($page) => $page
            ->where('invoice.paid_total', '119500.00')
            ->where('invoice.money_paid_total', '13100.00')
            ->where('invoice.old_gold.total_value', '106400.00')
            ->where('invoice.old_gold.gross_value', '112000.00')
            ->where('invoice.old_gold.deduction_total', '5600.00')
            ->has('invoice.old_gold.lines', 1)
            ->where('invoice.old_gold.lines.0.purity_code', '21K')
            ->where('invoice.old_gold.lines.0.gross.grams', '11.664')
            ->where('invoice.old_gold.lines.0.fine.grams', '10.206')
            ->where('invoice.old_gold.lines.0.deduction_percent', '5')
            ->where('invoice.old_gold.lines.0.value', '106400.00');

        $this->actingAs($this->owner, 'web')->get("/app/invoices/{$inv->id}")->assertOk()->assertInertia($check);
        foreach (['a4', '80', '58'] as $paper) {
            $this->actingAs($this->owner, 'web')->get("/app/invoices/{$inv->id}/print?paper={$paper}")->assertOk()->assertInertia($check);
        }
    }

    public function test_plain_invoice_has_no_old_gold(): void
    {
        $inv = $this->issue(['items' => [['item_id' => $this->piece22()->id]], 'party_id' => $this->customer()->id, 'payments' => $this->cash('119500')]);
        Tenancy::clear();
        $this->actingAs($this->owner, 'web')->get("/app/invoices/{$inv->id}")->assertOk()
            ->assertInertia(fn ($page) => $page->where('invoice.old_gold', null)->where('invoice.money_paid_total', '119500.00'));
    }
}
