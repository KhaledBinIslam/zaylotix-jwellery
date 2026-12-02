<?php

namespace Tests\Feature\Inventory;

use App\Models\Item;
use App\Models\Journal;
use App\Models\Party;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Inventory\StockService;
use App\Support\Karigar\KarigarService;
use App\Support\Ledger\Exceptions\LedgerLockedException;
use App\Support\Ledger\LedgerService;
use App\Support\Math\Decimal;
use App\Support\Reports\ReportScope;
use App\Support\Reports\StockReport;
use App\Support\Sales\InvoiceService;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Sales\SalesTestCase;

/**
 * Every stock-changing event posts one balanced journal so that, per branch, the fine grams of the pieces on hand
 * (in stock / reserved / transferring) == the ledger balance of FINISHED_JEWELLERY_GOLD. docs/jewellery/10_STOCK_LEDGER.md.
 *
 * Hand figures: 22K = 11/12 → 11.664 g gross → fine 10.69200; 12 g → 11.00000; 21K 12 g → 10.50000;
 * the tests read the item's own fine weight and compare the journal to it exactly.
 */
class StockLedgerTest extends SalesTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ helpers

    private function journalOf(string $key): ?int
    {
        $id = DB::table('journals')->where('idempotency_key', $key)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** Ledger FINISHED_JEWELLERY_GOLD fine balance of one branch. */
    private function ledgerFine(Shop $branch): string
    {
        $this->actAs($this->owner);
        $sum = Decimal::zero();
        foreach ((new LedgerService)->goldBalancesByPurity(null, null, $branch->id, $this->acc(T::FINISHED_JEWELLERY_GOLD)) as $b) {
            $sum = $sum->add($b->balanceFine());
        }

        return $sum->toScale(5);
    }

    private function stockFine(Shop $branch): string
    {
        $sum = Decimal::zero();
        foreach (Item::withoutGlobalScopes()->where('shop_id', $branch->id)->whereIn('status', Item::ON_HAND)->pluck('fine_weight') as $f) {
            $sum = $sum->add((string) $f);
        }

        return $sum->toScale(5);
    }

    private function assertInvariant(Shop ...$branches): void
    {
        foreach ($branches as $b) {
            $this->assertSame($this->stockFine($b), $this->ledgerFine($b), "branch {$b->id}: stock fine == ledger FINISHED_JEWELLERY_GOLD");
            $this->actAs($this->owner);
            $rec = StockReport::build(ReportScope::make($this->shop->id, $b->id, [$b->id], ReportScope::today(), ReportScope::today()), ReportScope::today())['reconciliation'];
            $this->assertTrue($rec['matches'], "report reconciliation of branch {$b->id}: difference {$rec['difference']}");
        }
    }

    /** Both kinds balanced (the library guarantees it on post; re-read from the DB to be sure). */
    private function assertBalanced(int $journalId): void
    {
        $j = $this->ledger()->find($journalId);
        if ($j->hasMoney()) {
            $this->assertTrue($j->totalDebit()->eq($j->totalCredit()));
        }
        if ($j->hasGold()) {
            $this->assertTrue($j->totalFineIn()->eq($j->totalFineOut()));
        }
    }

    private function supplier(): Party
    {
        Tenancy::set($this->shop->id);
        $p = Party::create(['name' => 'Mahajan', 'phone' => '01911'.random_int(100000, 999999), 'is_supplier' => true, 'is_active' => true]);
        Tenancy::clear();

        return $p;
    }

    // ------------------------------------------------------------------ receive

    public function test_opening_receive_posts_gold_from_gold_capital_and_cost_against_opening_equity(): void
    {
        $item = $this->piece22(attrs: ['cost_price' => '95000.00']);
        $j = $this->journalOf("item:{$item->id}:receive");
        $this->assertNotNull($j);
        $this->assertBalanced($j);
        $this->assertSame('10.69200', $item->fine_weight);   // 11.664 × 11/12 (22K) = 10.692
        $this->assertSame('10.69200', $this->fineOn($j, T::FINISHED_JEWELLERY_GOLD, 'in'));
        $this->assertSame('10.69200', $this->fineOn($j, T::GOLD_CAPITAL, 'out'));
        $this->assertSame('95000.00', $this->moneyOn($j, T::INVENTORY_VALUATION, 'debit'));
        $this->assertSame('95000.00', $this->moneyOn($j, T::OPENING_BALANCE_EQUITY, 'credit'));
        $row = DB::table('journals')->find($j);
        $this->assertSame(['item', (string) $item->id, $this->shop->id], [$row->source_type, $row->source_id, (int) $row->branch_id]);
        $this->assertTrue(DB::table('audit_logs')->where('action', 'ledger.post')->exists(), 'audited by the ledger');
    }

    public function test_purchase_receive_posts_gold_purchased_and_pays_cash_or_owes_the_supplier(): void
    {
        $cash = $this->piece22(attrs: ['source' => 'purchase', 'cost_price' => '90000', 'paid_with' => 'cash']);
        $j = $this->journalOf("item:{$cash->id}:receive");
        $this->assertSame($cash->fine_weight, $this->fineOn($j, T::GOLD_PURCHASED, 'out'));
        $this->assertSame('90000.00', $this->moneyOn($j, T::CASH_IN_HAND, 'credit'));

        $sup = $this->supplier();
        $credit = $this->piece21(attrs: ['source' => 'purchase', 'cost_price' => '40000', 'paid_with' => 'credit', 'supplier_party_id' => $sup->id]);
        $j2 = $this->journalOf("item:{$credit->id}:receive");
        $this->assertBalanced($j2);
        $this->assertSame('40000.00', $this->moneyOn($j2, T::ACCOUNTS_PAYABLE, 'credit'));
        $line = collect($this->ledger()->find($j2)->moneyLines)->first(fn ($l) => $l->account->key() === $this->acc(T::ACCOUNTS_PAYABLE)->key());
        $this->assertSame((string) $sup->id, (string) $line->party->id);

        // purchase with a cost but no payment way / credit without supplier / payment on opening: refused, nothing written
        $before = [Item::withoutGlobalScopes()->count(), Journal::withoutGlobalScopes()->count()];
        foreach ([
            [['source' => 'purchase', 'cost_price' => '1'], 'paid_with'],
            [['source' => 'purchase', 'cost_price' => '1', 'paid_with' => 'credit'], 'supplier_party_id'],
            [['source' => 'opening', 'paid_with' => 'cash'], 'paid_with'],
            [['source' => 'karigar'], 'source'],
            [['source' => ''], 'source'],
        ] as [$attrs, $field]) {
            try {
                $this->piece22(attrs: $attrs);
                $this->fail("{$field} should be refused");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors());
            }
        }
        $this->assertSame($before, [Item::withoutGlobalScopes()->count(), Journal::withoutGlobalScopes()->count()]);
    }

    public function test_the_http_form_cannot_choose_karigar(): void
    {
        $this->actingAs($this->owner, 'web')->post('/app/items', [
            'category_id' => $this->categoryId($this->shop), 'purity_id' => $this->purityId($this->shop, '22K'),
            'gross' => ['mode' => 'gram', 'gram' => '5'], 'source' => 'karigar',
        ])->assertSessionHasErrors('source');
        $this->assertSame(0, Item::withoutGlobalScopes()->count());
    }

    // ------------------------------------------------------------------ adjust / write off

    public function test_adjustment_posts_the_fine_difference_and_the_cost_difference(): void
    {
        $item = $this->piece22(attrs: ['cost_price' => '1000']);
        $checker = $this->createStaff($this->shop, ['inventory.approve_adjust']);
        $this->actAs($this->owner);
        // 11.664 → 12.000 g 22K: fine 11.00000 − 10.69200 = 0.30800 ; cost 1000 → 1200 = +200
        $adj = StockService::requestAdjustment($item, ['gross_weight' => '12', 'cost_price' => '1200'], 'reweighed', $this->owner->id);
        StockService::approveAdjustment($adj, $checker);
        $j = $this->journalOf("item:{$item->id}:adjust:{$adj->id}");
        $this->assertBalanced($j);
        $this->assertSame('0.30800', $this->fineOn($j, T::FINISHED_JEWELLERY_GOLD, 'in'));
        $this->assertSame('0.30800', $this->fineOn($j, T::GOLD_GAIN_LOSS, 'out'));
        $this->assertSame('200.00', $this->moneyOn($j, T::INVENTORY_VALUATION, 'debit'));
        $this->assertSame('200.00', $this->moneyOn($j, T::OPENING_BALANCE_EQUITY, 'credit'));

        // purity change 22K → 21K at 12 g: old 22K out (10.99200), new 21K in (12 × 0.875 = 10.50000)
        $adj2 = StockService::requestAdjustment($item->fresh(), ['purity_id' => $this->purityId($this->shop, '21K')], 'wrong karat', $this->owner->id);
        StockService::approveAdjustment($adj2, $checker);
        $j2 = $this->journalOf("item:{$item->id}:adjust:{$adj2->id}");
        $this->assertBalanced($j2);
        $this->assertSame('11.00000', $this->fineOn($j2, T::FINISHED_JEWELLERY_GOLD, 'out'));
        $this->assertSame('10.50000', $this->fineOn($j2, T::FINISHED_JEWELLERY_GOLD, 'in'));
        $this->assertInvariant($this->shop);
    }

    public function test_write_off_moves_the_fine_gold_to_wastage_and_the_cost_to_wastage_loss(): void
    {
        $item = $this->piece22(attrs: ['cost_price' => '500']);
        $this->actAs($this->owner);
        StockService::writeOff($item, 'lost', $this->owner->id);
        $j = $this->journalOf("item:{$item->id}:write_off");
        $this->assertBalanced($j);
        $this->assertSame('10.69200', $this->fineOn($j, T::FINISHED_JEWELLERY_GOLD, 'out'));
        $this->assertSame('10.69200', $this->fineOn($j, T::WASTAGE_GOLD, 'in'));
        $this->assertSame('500.00', $this->moneyOn($j, T::WASTAGE_GAIN_LOSS, 'debit'));
        $this->assertSame('0.00000', $this->ledgerFine($this->shop));
    }

    // ------------------------------------------------------------------ sell / return

    public function test_invoice_cancellation_restores_the_gold_once_without_a_second_stock_journal(): void
    {
        $item = $this->piece22();
        $inv = $this->issue(['items' => [['item_id' => $item->id]], 'payments' => $this->cash('119500')]);
        $this->assertSame('0.00000', $this->ledgerFine($this->shop));
        $this->actAs($this->owner);
        InvoiceService::cancel($inv, 'mistake', $this->owner);

        $this->assertSame('in_stock', $item->fresh()->status);
        $this->assertSame(0, DB::table('journals')->where('idempotency_key', 'like', "item:{$item->id}:returned%")->count(), 'no double post');
        $this->assertSame($item->fine_weight, $this->ledgerFine($this->shop));
        $this->assertInvariant($this->shop);
    }

    public function test_a_non_invoice_sale_and_return_post_against_gold_sold(): void
    {
        $item = $this->piece22(attrs: ['cost_price' => '700']);
        $this->actAs($this->owner);
        StockService::markSold($item, 'manual', 'S1', $this->owner->id);
        $this->assertSame('0.00000', $this->ledgerFine($this->shop));
        $this->actAs($this->owner);
        StockService::markReturned($item, 'manual', 'S1', $this->owner->id);
        $j = $this->journalOf("item:{$item->id}:returned:manual:S1");
        $this->assertBalanced($j);
        $this->assertSame('700.00', $this->moneyOn($j, T::INVENTORY_VALUATION, 'debit'));
        $this->assertInvariant($this->shop);
    }

    // ------------------------------------------------------------------ transfers

    public function test_transfer_posts_out_of_the_origin_and_into_the_destination_through_transit_on_acceptance(): void
    {
        $branch = $this->createBranch($this->shop);
        $a = $this->piece22();
        $b = $this->piece22();
        $this->actAs($this->owner);
        $t = StockService::requestTransfer($a, $branch->id, null, $this->owner->id);
        $t2 = StockService::requestTransfer($b, $branch->id, null, $this->owner->id);
        $this->assertInvariant($this->shop, $branch);   // still on the origin's books while in transit
        StockService::cancelTransfer($t2, null, $this->owner->id);
        $this->actAs($this->owner, $branch);
        StockService::acceptTransfer($t, $this->owner->id);

        $out = $this->journalOf("item:{$a->id}:transfer_out:{$t->id}");
        $in = $this->journalOf("item:{$a->id}:transfer_in:{$t->id}");
        $this->assertSame([$this->shop->id, $branch->id], [(int) DB::table('journals')->find($out)->branch_id, (int) DB::table('journals')->find($in)->branch_id]);
        $this->assertSame($a->fine_weight, $this->fineOn($out, T::GOLD_IN_TRANSIT, 'in'));
        $this->assertSame($a->fine_weight, $this->fineOn($in, T::GOLD_IN_TRANSIT, 'out'));
        $this->assertSame(0, DB::table('journals')->where('idempotency_key', 'like', "item:{$b->id}:transfer%")->count(), 'cancel posts nothing');
        $this->assertInvariant($this->shop, $branch);
    }

    // ------------------------------------------------------------------ the invariant over a mixed scenario

    public function test_mixed_scenario_keeps_stock_equal_to_the_ledger_per_branch(): void
    {
        $branch = $this->createBranch($this->shop);
        $this->approveRates($this->owner, $this->shop, ['22K' => '118000', '21K' => '112000'], $branch);
        $this->grantFeature($this->shop, 'karigar');
        $sup = $this->supplier();

        $o1 = $this->piece22(attrs: ['cost_price' => '90000']);
        $o2 = $this->piece21(attrs: ['source' => 'purchase', 'cost_price' => '50000', 'paid_with' => 'credit', 'supplier_party_id' => $sup->id]);
        $o3 = $this->piece22();
        $o4 = $this->piece22(at: $branch);

        // karigar: issue 50 g 24K from gold stock (seeded as opening gold), receive a finished 24K piece of 49.5 g into stock
        $this->actAs($this->owner);
        $this->ledger()->post(\App\Support\Accounting\JournalDraft::on(new \DateTimeImmutable('2026-05-01'), 'opening bullion')
            ->goldIn($this->acc(T::GOLD_STOCK), '24K', '100', '100')->goldOut($this->acc(T::GOLD_CAPITAL), '24K', '100', '100'), $this->owner->id);
        Tenancy::set($this->shop->id);
        $karigar = Party::create(['name' => 'Kalam', 'phone' => '01811'.random_int(100000, 999999), 'is_karigar' => true, 'is_active' => true]);
        $order = KarigarService::createOrder(['client_uuid' => (string) Str::uuid(), 'party_id' => $karigar->id, 'description' => 'Bala',
            'order_date' => '2026-05-01', 'wage_type' => 'per_gram', 'wage_value' => '100', 'allowed_wastage_percent' => '2'], $this->owner);
        KarigarService::issueGold($order->fresh(), ['client_uuid' => (string) Str::uuid(), 'date' => '2026-05-02', 'purity_id' => $this->purityId($this->shop, '24K'), 'weight' => '50'], $this->owner);
        KarigarService::receive($order->fresh(), ['client_uuid' => (string) Str::uuid(), 'date' => '2026-05-20', 'lines' => [[
            'kind' => 'finished', 'purity_id' => $this->purityId($this->shop, '24K'), 'gross' => '49.5', 'description' => 'Bala',
            'to_stock' => true, 'category_id' => $this->categoryId($this->shop),
        ]]], $this->owner);
        $this->assertSame(0, DB::table('journals')->where('source_type', 'item')->whereIn('source_id', Item::withoutGlobalScopes()->where('notes', 'like', 'Work order%')->pluck('id')->map(fn ($i) => (string) $i))->count(), 'karigar piece: no second gold journal');
        $this->assertInvariant($this->shop, $branch);

        // sell two, cancel one invoice
        $inv1 = $this->issue(['items' => [['item_id' => $o1->id]], 'payments' => $this->cash('119500')]);
        $this->issue(['items' => [['item_id' => $o2->id]], 'payments' => $this->cash('62766.40')]);
        $this->actAs($this->owner);
        InvoiceService::cancel($inv1, 'changed mind', $this->owner);
        $this->assertInvariant($this->shop, $branch);

        // adjust, transfer, write off
        $checker = $this->createStaff($this->shop, ['inventory.approve_adjust']);
        $this->actAs($this->owner);
        $adj = StockService::requestAdjustment($o3, ['gross_weight' => '10.5', 'stone_weight' => '0.25'], 'reweighed', $this->owner->id);
        StockService::approveAdjustment($adj, $checker);
        $t = StockService::requestTransfer($o1->fresh(), $branch->id, null, $this->owner->id);
        $this->assertInvariant($this->shop, $branch);
        $this->actAs($this->owner, $branch);
        StockService::acceptTransfer($t, $this->owner->id);
        StockService::writeOff($o4, 'broken', $this->owner->id);

        $this->assertInvariant($this->shop, $branch);
        // whole business: transit nets to zero
        $this->actAs($this->owner);
        foreach ($this->ledger()->goldBalances() as $g) {
            if ($g->account->key() === $this->acc(T::GOLD_IN_TRANSIT)->key()) {
                $this->assertTrue($g->balanceFine()->isZero());
            }
        }
    }

    // ------------------------------------------------------------------ guarantees

    public function test_each_event_posts_once_and_a_repeated_reference_is_a_no_op(): void
    {
        $item = $this->piece22();
        $this->actAs($this->owner);
        StockService::markSold($item, 'manual', 'X', $this->owner->id);
        StockService::markSold($item, 'manual', 'X', $this->owner->id);   // repeat: no-op
        $this->assertSame(1, DB::table('journals')->where('idempotency_key', "item:{$item->id}:sold:manual:X")->count());
        $this->assertSame(2, DB::table('journals')->where('source_type', 'item')->where('source_id', (string) $item->id)->count());
    }

    public function test_a_lock_date_refuses_the_event_and_leaves_stock_and_ledger_unchanged(): void
    {
        $item = $this->piece22();
        $this->setShop($this->shop, ['ledger' => ['locked_through' => ReportScope::today()]]);
        $before = [Journal::withoutGlobalScopes()->count(), StockMovement::withoutGlobalScopes()->count(), Item::withoutGlobalScopes()->count()];
        $this->actAs($this->owner);
        try {
            StockService::writeOff($item, 'lost', $this->owner->id);
            $this->fail('locked');
        } catch (LedgerLockedException) {
            $this->addToAssertionCount(1);
        }
        try {
            $this->piece22();
            $this->fail('locked');
        } catch (LedgerLockedException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame('in_stock', $item->fresh()->status);
        $this->assertSame($before, [Journal::withoutGlobalScopes()->count(), StockMovement::withoutGlobalScopes()->count(), Item::withoutGlobalScopes()->count()]);
    }

    public function test_a_ledger_failure_rolls_the_stock_change_back(): void
    {
        $item = $this->piece22(attrs: ['cost_price' => '100']);
        // deactivate WASTAGE_GOLD: the write-off journal is refused AFTER the item row and movement were written
        DB::table('accounts')->where('shop_id', $this->shop->id)->where('system_key', T::WASTAGE_GOLD)->update(['is_active' => false]);
        \App\Models\Account::flushCache();
        $before = [Journal::withoutGlobalScopes()->count(), StockMovement::withoutGlobalScopes()->count()];
        $this->actAs($this->owner);
        try {
            StockService::writeOff($item, 'lost', $this->owner->id);
            $this->fail('should fail');
        } catch (\App\Support\Ledger\Exceptions\InactiveAccountException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame('in_stock', $item->fresh()->status);
        $this->assertSame($before, [Journal::withoutGlobalScopes()->count(), StockMovement::withoutGlobalScopes()->count()]);
        $this->assertInvariant($this->shop);
    }

    public function test_journals_stay_inside_their_own_business(): void
    {
        $this->piece22();
        [$other, $otherOwner] = $this->salesBusiness();
        $this->stock($otherOwner);
        $this->assertSame(1, DB::table('journals')->where('shop_id', $this->shop->id)->where('source_type', 'item')->count());
        $this->assertSame(1, DB::table('journals')->where('shop_id', $other->id)->where('source_type', 'item')->count());
        $this->assertInvariant($this->shop);
    }
}
