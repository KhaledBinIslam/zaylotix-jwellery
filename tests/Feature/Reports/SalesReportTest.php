<?php

namespace Tests\Feature\Reports;

use App\Support\Sales\InvoiceService;

class SalesReportTest extends ReportsTestCase
{
    public function test_sales_figures_match_the_hand_worked_invoice_and_cancelled_is_listed_apart(): void
    {
        $inv = $this->vatInvoice();
        $this->setShop($this->shop, ['pricing' => ['vat_rate' => '0', 'round_step' => '0']]);
        $gone = $this->issue(['items' => [['item_id' => $this->piece22()->id]], 'payments' => $this->cash('119500')]);
        $this->actAs($this->owner);
        InvoiceService::cancel($gone, 'ভুল', $this->owner);

        $d = $this->today();
        $r = $this->report("/app/reports/sales?from={$d}&to={$d}");

        $t = $r['totals'];
        $this->assertSame(1, $t['count']);
        $this->assertSame('182266.40', $t['subtotal']);
        $this->assertSame('500.40', $t['discount_total']);
        $this->assertSame('9088.30', $t['tax_total']);
        $this->assertSame('-4.30', $t['round_off']);
        $this->assertSame('190850.00', $t['grand_total']);
        $this->assertSame('150000.50', $t['paid_total']);
        $this->assertSame('40849.50', $t['due_total']);

        $this->assertSame([['date' => $d, 'count' => 1] + array_intersect_key($t, array_flip(['subtotal', 'discount_total', 'tax_total', 'round_off', 'grand_total', 'paid_total', 'due_total']))], $r['by_day']);
        $this->assertSame($this->owner->name, $r['by_salesperson'][0]['name']);
        $this->assertSame('190850.00', $r['by_salesperson'][0]['grand_total']);

        $byPurity = array_column($r['by_purity'], null, 'purity');
        $this->assertSame(['purity' => '21K', 'lines' => 1, 'net_weight' => '5.83200', 'fine_weight' => '5.10300', 'line_discount' => '0.40', 'tax' => '3138.30', 'line_total' => '65904.30'], $byPurity['21K']);
        $this->assertSame(['purity' => '22K', 'lines' => 1, 'net_weight' => '11.66400', 'fine_weight' => '10.69200', 'line_discount' => '500.00', 'tax' => '5950.00', 'line_total' => '124950.00'], $byPurity['22K']);
        $this->assertCount(1, $r['by_category']);
        $this->assertSame('190854.30', $r['by_category'][0]['line_total']);   // lines before the −4.30 invoice round-off

        // traceable: the invoice row carries its id and journal
        $this->assertSame([$inv->id], array_column($r['invoices'], 'id'));
        $this->assertSame($inv->journal_id, $r['invoices'][0]['journal_id']);

        // cancelled: excluded above, listed here with its reversal journal
        $this->assertSame([$gone->id], array_column($r['cancelled'], 'id'));
        $this->assertSame('119500.00', $r['cancelled_totals']['grand_total']);
        $this->assertNotNull($r['cancelled'][0]['cancel_journal_id']);
        $this->assertSame('ভুল', $r['cancelled'][0]['cancel_reason']);
    }

    public function test_period_outside_the_sale_shows_nothing_and_bad_periods_are_refused(): void
    {
        $this->vatInvoice();
        $y = $this->daysAgo(1);
        $r = $this->report("/app/reports/sales?from={$y}&to={$y}");
        $this->assertSame(0, $r['totals']['count']);
        $this->assertSame('0.00', $r['totals']['grand_total']);
        $this->assertSame([], $r['invoices']);

        $this->page('/app/reports/sales?from='.$this->today().'&to='.$y)->assertSessionHasErrors('from');
        $this->page('/app/reports/sales?from=2026-02-30')->assertSessionHasErrors('from');
        $this->page('/app/reports/sales?from=2020-01-01&to=2026-01-01')->assertSessionHasErrors('to');
    }
}
