<?php

namespace Tests\Feature\Reports;

use App\Support\LedgerScreens\LedgerActions;
use App\Support\OldGold\OldGoldService;
use Illuminate\Support\Str;

class StockDuesOldGoldDailyTest extends ReportsTestCase
{
    public function test_stock_counts_weights_ageing_sold_and_the_ledger_difference_is_shown(): void
    {
        $branch = $this->createBranch($this->shop, ['name' => 'Branch B']);
        $sold = $this->piece22();
        $this->piece22();                        // stays in main: net 11.664, fine 10.692
        $this->piece21(at: $branch);             // in the branch: net 5.832, fine 5.103
        $this->issue(['items' => [['item_id' => $sold->id]], 'payments' => $this->cash('119500')]);
        $d = $this->today();

        $r = $this->report("/app/reports/stock?from={$d}&to={$d}");
        $this->assertSame(['count' => 2, 'net_weight' => '17.49600', 'fine_weight' => '15.79500'], $r['totals']);
        $byBranch = array_column($r['by_branch'], null, 'branch_id');
        $this->assertSame('10.69200', $byBranch[$this->shop->id]['fine_weight']);
        $this->assertSame('5.10300', $byBranch[$branch->id]['fine_weight']);
        $this->assertSame(['purity' => '21K', 'count' => 1, 'net_weight' => '5.83200', 'fine_weight' => '5.10300'], $r['by_purity'][0]);
        $this->assertSame(2, $r['ageing'][0]['count']);         // both received today: 0–30 days
        $this->assertSame('15.79500', $r['ageing'][0]['fine_weight']);
        $this->assertSame(0, $r['ageing'][4]['count']);
        $this->assertSame(['count' => 1, 'net_weight' => '11.66400', 'fine_weight' => '10.69200'], $r['sold']);

        // every receive posts its fine gold IN to FINISHED_JEWELLERY_GOLD (docs/jewellery/10_STOCK_LEDGER.md), the sale posts
        // 10.692 g out: books 10.692 + 10.692 + 5.103 − 10.692 = 15.79500 == the shelf → difference 0
        $rec = $r['reconciliation'];
        $this->assertSame('1220', $rec['account_code']);
        $this->assertSame('15.79500', $rec['stock_fine']);
        $this->assertSame('15.79500', $rec['ledger_fine']);
        $this->assertSame('0.00000', $rec['difference']);
        $this->assertTrue($rec['matches']);
        $p22 = array_column($rec['by_purity'], null, 'purity')['22K'];
        $this->assertSame(['purity' => '22K', 'stock_fine' => '10.69200', 'ledger_fine' => '10.69200', 'difference' => '0.00000'], $p22);

        // one branch only (owner's choice)
        $rb = $this->report("/app/reports/stock?branch={$branch->id}");
        $this->assertSame(['count' => 1, 'net_weight' => '5.83200', 'fine_weight' => '5.10300'], $rb['totals']);
        $this->assertSame('5.10300', $rb['reconciliation']['ledger_fine']);
        $this->assertSame('0.00000', $rb['reconciliation']['difference']);
        $this->assertSame(0, $rb['sold']['count']);

        // a difference is still SHOWN, never hidden: a manual journal that takes 1 g 22K out of the books only
        $this->actAs($this->owner);
        $acc = fn ($k) => \App\Models\Account::bySystemKey($k)->toRef();
        (new \App\Support\Ledger\LedgerService)->post(\App\Support\Accounting\JournalDraft::on(new \DateTimeImmutable($d.' 12:00:00'), 'manual')
            ->withBranch($this->shop->id)
            ->goldOut($acc('finished_jewellery_gold'), '22K', '1', '1')->goldIn($acc('gold_gain_loss'), '22K', '1', '1'), $this->owner->id);
        $rec = $this->report("/app/reports/stock?from={$d}&to={$d}")['reconciliation'];
        $this->assertSame('1.00000', $rec['difference']);
        $this->assertFalse($rec['matches']);
    }

    public function test_stock_age_buckets_follow_the_receive_date(): void
    {
        $old = $this->piece22();
        \Illuminate\Support\Facades\DB::table('items')->where('id', $old->id)->update(['created_at' => now()->subDays(200)]);
        $r = $this->report('/app/reports/stock');
        $ageing = array_column($r['ageing'], null, 'bucket');
        $this->assertSame(1, $ageing['181_365']['count']);
        $this->assertSame('10.69200', $ageing['181_365']['fine_weight']);
        $this->assertSame($old->id, $r['oldest'][0]['id']);
        $this->assertSame(200, $r['oldest'][0]['days']);
    }

    public function test_dues_money_and_gold_are_aged_fifo(): void
    {
        $party = $this->customer(['name' => 'Karim']);
        $this->actAs($this->owner);
        $actions = app(LedgerActions::class);
        $actions->opening($party, ['side' => 'owes_shop', 'kind' => 'money', 'amount' => '10000', 'date' => $this->daysAgo(100)], $this->owner);
        $actions->opening($party, ['side' => 'owes_shop', 'kind' => 'gold', 'purity_id' => $this->purityId($this->shop, '22K'), 'weight' => '12', 'date' => $this->daysAgo(400)], $this->owner);
        $this->vatInvoice($party);                                   // + 40,849.50 due today
        $this->actAs($this->owner);
        $actions->collect($party, ['client_uuid' => (string) Str::uuid(), 'date' => $this->today(), 'amount' => '4000', 'method' => 'cash'], $this->owner);

        $r = $this->report('/app/reports/dues?to='.$this->today());
        $m = $r['money']['rows'][0];
        $this->assertSame('Karim', $m['name']);
        $this->assertSame('46849.50', $m['balance']);            // 10,000 + 40,849.50 − 4,000
        $this->assertSame('6000.00', $m['91_180']);             // the payment cleared the OLDEST debit first
        $this->assertSame('40849.50', $m['0_30']);
        $this->assertSame('0.00', $m['366_plus']);
        $this->assertSame($this->daysAgo(100), $m['oldest_date']);
        $this->assertSame('46849.50', $r['money']['totals']['balance']);

        $g = $r['gold']['rows'][0];
        $this->assertSame('11.00000', $g['balance']);           // 12 g of 22K = 11 g fine
        $this->assertSame('11.00000', $g['366_plus']);

        // as of a day before the sale only the opening balances exist
        $r2 = $this->report('/app/reports/dues?to='.$this->daysAgo(1));
        $this->assertSame('10000.00', $r2['money']['rows'][0]['balance']);
    }

    public function test_old_gold_purchases_and_exchanges_in_the_period(): void
    {
        $party = $this->customer();
        $buy = $this->buy(['party_id' => $party->id, 'lines' => [$this->lineA()], 'payments' => $this->cash('106400')]);
        $gone = $this->buy(['party_id' => $party->id, 'lines' => [$this->lineA()], 'payments' => $this->cash('106400')]);
        $this->actAs($this->owner);
        OldGoldService::cancel($gone, 'ভুল', $this->owner);
        $inv = $this->issue(['items' => [['item_id' => $this->piece22()->id]], 'party_id' => $party->id, 'payments' => $this->cash('13100'), 'old_gold' => ['lines' => [$this->lineA()]]]);

        $r = $this->report('/app/reports/old-gold');
        $this->assertSame(2, $r['totals']['count']);
        $this->assertSame('212800.00', $r['totals']['total_value']);
        $this->assertSame('224000.00', $r['totals']['gross_value']);
        $this->assertSame('11200.00', $r['totals']['deduction_total']);
        $types = array_column($r['by_type'], null, 'type');
        $this->assertSame('106400.00', $types['purchase']['total_value']);
        $this->assertSame('106400.00', $types['exchange']['total_value']);
        $this->assertSame(['purity' => '21K', 'lines' => 2, 'net_weight' => '23.32800', 'fine_weight' => '20.41200', 'value' => '212800.00'], $r['by_purity'][0]);
        $this->assertSame([$buy->id], array_column(array_filter($r['transactions'], fn ($t) => $t['type'] === 'purchase'), 'id'));
        $ex = array_values(array_filter($r['transactions'], fn ($t) => $t['type'] === 'exchange'))[0];
        $this->assertSame($inv->id, $ex['invoice_id']);
        $this->assertSame([$gone->id], array_column($r['cancelled'], 'id'));
    }

    public function test_daily_summary_sales_receipts_expenses_old_gold_and_closing_cash(): void
    {
        $this->issue(['items' => [['item_id' => $this->piece22()->id]], 'payments' => $this->cash('119500')]);
        $this->actAs($this->owner);
        app(LedgerActions::class)->khataEntry(['client_uuid' => (string) Str::uuid(), 'date' => $this->today(), 'type' => 'expense', 'category' => 'rent', 'method' => 'cash', 'amount' => '2000'], $this->owner);
        $this->buy(['party_id' => $this->customer()->id, 'lines' => [$this->lineA()], 'payments' => $this->cash('106400')]);

        $r = $this->report('/app/reports/daily?date='.$this->today());
        $this->assertSame($this->today(), $r['date']);
        $this->assertSame(1, $r['sales']['count']);
        $this->assertSame('119500.00', $r['sales']['grand_total']);
        $this->assertSame([['method' => 'cash', 'count' => 1, 'amount' => '119500.00']], $r['receipts_by_method']);
        $cash = $r['accounts'][0];
        $this->assertSame(['key' => 'cash', 'opening' => '0.00', 'receipts' => '119500.00', 'payments' => '108400.00', 'closing' => '11100.00'],
            array_intersect_key($cash, array_flip(['key', 'opening', 'receipts', 'payments', 'closing'])));
        $this->assertSame('11100.00', $r['closing_cash']);
        $this->assertSame([['key' => 'rent', 'amount' => '2000.00']], array_map(fn ($e) => ['key' => $e['key'], 'amount' => $e['amount']], $r['expenses']));
        $this->assertSame('2000.00', $r['expense_total']);
        $this->assertSame(['count' => 1, 'total_value' => '106400.00', 'paid_total' => '106400.00', 'fine_weight' => '10.20600'], $r['old_gold']);
        $this->assertCount(3, $r['journals']);                      // every cash movement links to its journal

        $prev = $this->report('/app/reports/daily?date='.$this->daysAgo(1));
        $this->assertSame('0.00', $prev['closing_cash']);
        $this->assertSame(0, $prev['sales']['count']);
    }
}
