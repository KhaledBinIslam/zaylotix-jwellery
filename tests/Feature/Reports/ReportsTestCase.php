<?php

namespace Tests\Feature\Reports;

use App\Support\Tenancy;
use Tests\Feature\OldGold\OldGoldTestCase;

/**
 * Report fixtures: real invoices, items, old gold and ledger postings made through the real services (Sales / Inventory /
 * Old-gold test helpers), then read back over HTTP through the report controller.
 *
 * Hand-worked VAT invoice (same as InvoicePricingAndPostingTest): VAT 5 % on everything, round to 10 taka.
 *   22K line 119,500.00 − 500.00 discount = 119,000.00; VAT 5,950.00; line total 124,950.00 (net 11.664 g, fine 10.692 g)
 *   21K line  62,766.40 −   0.40 discount =  62,766.00; VAT 3,138.30; line total 65,904.30 (net 5.832 g, fine 5.103 g)
 *   subtotal 182,266.40, discount 500.40, VAT 9,088.30, round-off −4.30, grand total 190,850.00
 *   paid 100,000.00 cash + 50,000.50 bKash = 150,000.50; due 40,849.50
 */
abstract class ReportsTestCase extends OldGoldTestCase
{
    protected function vatInvoice(?\App\Models\Party $party = null)
    {
        $this->setShop($this->shop, ['pricing' => ['vat_rate' => '5', 'vat_base' => 'all', 'round_step' => '10']]);
        $a = $this->piece22();
        $b = $this->piece21();
        $party ??= $this->customer();

        return $this->issue([
            'items' => [['item_id' => $a->id, 'discount' => '500'], ['item_id' => $b->id, 'discount' => '0.40']],
            'party_id' => $party->id,
            'payments' => [['method' => 'cash', 'amount' => '100000'], ['method' => 'bkash', 'amount' => '50000.50']],
            'expected_total' => '190850.00',
        ]);
    }

    protected function page(string $url, $as = null)
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        Tenancy::clear();

        return $this->actingAs($as ?? $this->owner, 'web')->get($url);
    }

    /** The `report` prop of an Inertia report page. */
    protected function report(string $url, $as = null): array
    {
        $res = $this->page($url, $as);
        $res->assertOk();

        return $res->viewData('page')['props']['report'];
    }

    protected function today(): string
    {
        return now('Asia/Dhaka')->format('Y-m-d');
    }

    protected function daysAgo(int $n): string
    {
        return now('Asia/Dhaka')->subDays($n)->format('Y-m-d');
    }
}
