<?php

namespace Tests\Feature\Karigar;

use App\Models\GoldIssue;
use App\Models\GoldReceipt;
use App\Models\Item;
use App\Models\KarigarWageEntry;
use App\Models\WorkOrder;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Karigar\KarigarService;
use App\Support\Math\Decimal;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class KarigarServiceTest extends KarigarTestCase
{
    public function test_create_snapshots_terms_and_numbers_gaplessly(): void
    {
        $a = $this->order();
        $b = $this->order(['wage_type' => 'fixed', 'wage_value' => '3000', 'allowed_wastage_percent' => '1.5']);
        $this->assertSame("WO-{$this->shop->id}-000001", $a->number);
        $this->assertSame("WO-{$this->shop->id}-000002", $b->number);
        $this->assertSame('per_gram', $a->wage_type);
        $this->assertSame('100.00', $a->fresh()->wage_value);
        $this->assertSame('1.5000', $b->fresh()->allowed_wastage_percent);
        $this->assertSame(WorkOrder::OPEN, $a->status);
    }

    public function test_allowed_wastage_has_no_built_in_default(): void
    {
        $this->expectException(ValidationException::class);
        $this->order(['allowed_wastage_percent' => '']);
    }

    public function test_allowed_wastage_comes_from_the_shop_setting_and_can_be_overridden(): void
    {
        $this->shop->forceFill(['settings' => array_replace_recursive($this->shop->settings ?? [], ['karigar' => ['default_wastage_percent' => '2.5']])])->save();
        Tenancy::forgetShopCache();
        $this->assertSame('2.5000', $this->order(['allowed_wastage_percent' => ''])->fresh()->allowed_wastage_percent);
        $this->assertSame('0.7500', $this->order(['allowed_wastage_percent' => '0.75'])->fresh()->allowed_wastage_percent);
    }

    public function test_only_an_active_karigar_can_take_an_order(): void
    {
        Tenancy::set($this->shop->id);
        $customer = \App\Models\Party::create(['name' => 'Customer', 'is_customer' => true, 'is_active' => true]);
        Tenancy::clear();
        $this->expectException(ValidationException::class);
        $this->order(['party_id' => $customer->id]);
    }

    public function test_hand_computed_issue_receive_complete(): void
    {
        $o = $this->order();

        // issue 50 g 24K: gold In karigar_gold[karigar] 50 / Out gold_stock 50
        $issue = $this->issue($o);
        $this->assertSame('50.00000', $issue->weight);
        $this->assertSame('50.00000', $issue->fine);
        $j = (int) $issue->journal_id;
        $this->assertSame('50.00000', $this->fineOn($j, T::KARIGAR_GOLD, 'in'));
        $this->assertSame('50.00000', $this->fineOn($j, T::GOLD_STOCK, 'out'));
        $this->assertSame([['purity' => '24K', 'weight' => '50.00000', 'fine' => '50.00000']], $this->goldWith());

        // receive one finished piece 49.5 g into stock: In finished 49.5 / Out karigar 49.5 ; wage 100 x 49.5 = 4,950.00
        [$r] = $this->receiveFinished($o, '49.5', '24K', null, ['to_stock' => true, 'category_id' => $this->categoryId($this->shop)]);
        $j = (int) $r->journal_id;
        $this->assertSame('49.50000', $this->fineOn($j, T::FINISHED_JEWELLERY_GOLD, 'in'));
        $this->assertSame('49.50000', $this->fineOn($j, T::KARIGAR_GOLD, 'out'));
        $this->assertSame('4950.00', $this->moneyOn($j, T::INVENTORY_VALUATION, 'debit'));
        $this->assertSame('4950.00', $this->moneyOn($j, T::KARIGAR_PAYABLE, 'credit'));
        $item = Item::withoutGlobalScopes()->findOrFail($r->item_id);
        $this->assertSame('49.50000', $item->net_weight);
        $this->assertSame('49.50000', $item->fine_weight);
        $this->assertSame(Item::IN_STOCK, $item->status);
        $this->assertSame([['purity' => '24K', 'weight' => '0.50000', 'fine' => '0.50000']], $this->goldWith());

        // complete: 0.5 g wastage = 1.0000% of 50 g (within 2%) ; In wastage_gold 0.5 / Out karigar 0.5
        $done = $this->op('complete', $o, ['date' => '2026-05-21']);
        $this->assertSame(WorkOrder::COMPLETED, $done->status);
        $this->assertSame('0.50000', $done->fresh()->wastage_fine);
        $this->assertFalse($done->fresh()->wastage_over_limit);
        $j = (int) $done->close_journal_id;
        $this->assertSame('0.50000', $this->fineOn($j, T::WASTAGE_GOLD, 'in'));
        $this->assertSame('0.50000', $this->fineOn($j, T::KARIGAR_GOLD, 'out'));
        $pos = KarigarService::position($done->fresh());
        $this->assertSame('1.0000', $pos['wastage_percent']);
        $this->assertSame('4950.00', $pos['wage_due']);
        $this->assertSame([], $this->goldWith(), 'nothing is left with the karigar');

        // conservation: issued 50 = finished 49.5 + wastage 0.5 ; stock -50
        $gold = $this->goldByAccount();
        $this->assertSame('0.00000', $gold[$this->acc(T::KARIGAR_GOLD)->key()] ?? '0.00000');
        $this->assertSame('49.50000', $gold[$this->acc(T::FINISHED_JEWELLERY_GOLD)->key()]);
        $this->assertSame('0.50000', $gold[$this->acc(T::WASTAGE_GOLD)->key()]);
        $this->assertSame('-50.00000', $gold[$this->acc(T::GOLD_STOCK)->key()]);
        $this->assertSame('4950.00', KarigarService::wageOwed($this->karigar->id));

        // pay the wage in two parts; never more than owed
        $this->op('payWage', $done, ['date' => '2026-05-25', 'amount' => '4000', 'method' => 'cash']);
        try {
            $this->op('payWage', $done, ['date' => '2026-05-25', 'amount' => '950.01', 'method' => 'cash']);
            $this->fail('overpayment accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }
        $p = $this->op('payWage', $done, ['date' => '2026-05-26', 'amount' => '950', 'method' => 'bank']);
        $this->assertSame('950.00', $this->moneyOn((int) $p->journal_id, T::KARIGAR_PAYABLE, 'debit'));
        $this->assertSame('950.00', $this->moneyOn((int) $p->journal_id, T::BANK, 'credit'));
        $this->assertSame('0.00', KarigarService::wageOwed($this->karigar->id));
        $this->assertSame('0.00', KarigarService::position($done->fresh())['wage_due']);
    }

    public function test_every_journal_is_balanced_in_money_and_gold(): void
    {
        $o = $this->order();
        $this->issue($o);
        $this->receiveFinished($o);
        $this->op('complete', $o, ['date' => '2026-05-21']);
        $this->op('payWage', $o, ['date' => '2026-05-25', 'amount' => '4950', 'method' => 'cash']);

        $this->actAs($this->owner);
        $ids = DB::table('journals')->where('source_type', 'work_order')->pluck('id');
        $this->assertCount(4, $ids);
        foreach ($ids as $id) {
            $j = $this->ledger()->find((int) $id);
            $this->assertTrue($j->totalDebit()->eq($j->totalCredit()), "journal {$id} money");
            $this->assertTrue($j->totalFineIn()->eq($j->totalFineOut()), "journal {$id} gold");
        }
    }

    public function test_scrap_and_returned_gold_and_per_piece_and_fixed_wages(): void
    {
        $o = $this->order(['wage_type' => 'per_piece', 'wage_value' => '750.50']);
        $this->issue($o, '20', '22K');               // fine 20 x 22/24 = 18.33333 (library rounding)
        $issued = GoldIssue::where('work_order_id', $o->id)->first();
        $rs = $this->op('receive', $o, ['date' => '2026-05-10', 'lines' => [
            ['kind' => 'finished', 'purity_id' => $this->purityId($this->shop, '22K'), 'gross' => '8'],
            ['kind' => 'finished', 'purity_id' => $this->purityId($this->shop, '22K'), 'gross' => '8'],
            ['kind' => 'scrap', 'purity_id' => $this->purityId($this->shop, '22K'), 'gross' => '1'],
            ['kind' => 'returned_gold', 'purity_id' => $this->purityId($this->shop, '22K'), 'gross' => '2.5'],
        ]]);
        $j = (int) $rs[0]->journal_id;
        $this->assertSame('1501.00', $this->moneyOn($j, T::KARIGAR_PAYABLE, 'credit'), '2 pieces x 750.50');
        $this->assertSame('0.91667', $this->fineOn($j, T::OLD_GOLD_STOCK, 'in'));
        $this->assertSame('2.29167', $this->fineOn($j, T::GOLD_STOCK, 'in'));
        $pos = KarigarService::position($o->fresh());
        $remaining = Decimal::of((string) $issued->fine)->sub('7.33333')->sub('7.33333')->sub('0.91667')->sub('2.29167');
        $this->assertSame($remaining->toScale(5), $pos['remaining_fine']);
        $this->assertSame('0.50000', $pos['remaining_weight']);

        $f = $this->order(['wage_type' => 'fixed', 'wage_value' => '3000']);
        $this->issue($f, '10');
        $r = $this->receiveFinished($f, '10');
        $this->assertSame('0.00', $this->moneyOn((int) $r[0]->journal_id, T::KARIGAR_PAYABLE, 'credit'), 'a fixed wage is earned at completion');
        $done = $this->op('complete', $f, ['date' => '2026-05-21']);
        $this->assertSame('3000.00', $this->moneyOn((int) $done->close_journal_id, T::KARIGAR_PAYABLE, 'credit'));
        $this->assertSame('0.00000', $done->fresh()->wastage_fine);
    }

    public function test_receiving_more_than_the_karigar_holds_or_another_purity_is_refused(): void
    {
        $o = $this->order();
        $this->issue($o, '10');
        // (a lower-karat piece made from the issued 24K is now allowed — see KarigarKaratChangeTest; consuming a purity
        // that was never issued is still refused)
        $from22 = ['source_purity_id' => $this->purityId($this->shop, '22K')];
        foreach ([['10.00001', '24K', 'lines.0.gross', []], ['5', '22K', 'lines.0.source_purity_id', $from22]] as [$g, $p, $field, $line]) {
            try {
                $this->receiveFinished($o, $g, $p, null, $line);
                $this->fail("{$g} {$p} accepted");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors());
            }
        }
        $this->assertSame(0, GoldReceipt::withoutGlobalScopes()->count());
    }

    public function test_over_limit_wastage_is_flagged_and_needs_karigar_gold_and_a_confirmation(): void
    {
        $o = $this->order(['allowed_wastage_percent' => '0.5']);
        $this->issue($o);
        $this->receiveFinished($o);                 // 0.5 g of 50 g = 1% > 0.5%

        $clerk = $this->createStaff($this->shop, ['karigar.view', 'karigar.manage']);
        try {
            $this->op('complete', $o, ['date' => '2026-05-21', 'accept_over_limit' => true], $clerk);
            $this->fail('a clerk without karigar.gold accepted over-limit wastage');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('1.0000', $e->errors()['work_order'][0]);
        }
        try {
            $this->op('complete', $o, ['date' => '2026-05-21']);
            $this->fail('over-limit completion without confirmation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('accept_over_limit', $e->errors());
        }
        $this->assertSame(WorkOrder::OPEN, $o->fresh()->status);

        $done = $this->op('complete', $o, ['date' => '2026-05-21', 'accept_over_limit' => true]);
        $this->assertTrue($done->fresh()->wastage_over_limit);
        $this->assertTrue(KarigarService::position($done->fresh())['over_limit']);
        $this->assertTrue(DB::table('audit_logs')->where('action', 'karigar.order.complete')->exists());

        // within the limit a clerk completes without any confirmation
        $ok = $this->order(['allowed_wastage_percent' => '1']);
        $this->issue($ok);
        $this->receiveFinished($ok);                // exactly 1% = the limit: not over
        $this->assertFalse($this->op('complete', $ok, ['date' => '2026-05-21'], $clerk)->fresh()->wastage_over_limit);
    }

    public function test_cancel_reverses_issues_only_before_anything_came_back(): void
    {
        $o = $this->order();
        $this->issue($o);
        $done = $this->op('cancel', $o, ['reason' => 'wrong karigar']);
        $this->assertSame(WorkOrder::CANCELLED, $done->fresh()->status);
        $this->assertSame([], $this->goldWith());
        $gold = $this->goldByAccount();
        $this->assertSame('0.00000', $gold[$this->acc(T::GOLD_STOCK)->key()] ?? '0.00000');

        $b = $this->order();
        $this->issue($b);
        $this->receiveFinished($b, '10');
        $this->expectException(ValidationException::class);
        $this->op('cancel', $b, ['reason' => 'x']);
    }

    public function test_idempotent_by_client_uuid(): void
    {
        $uuid = (string) Str::uuid();
        $a = $this->order(['client_uuid' => $uuid]);
        $b = $this->order(['client_uuid' => $uuid]);
        $this->assertSame($a->id, $b->id);

        $i1 = $this->issue($a, '50', '24K', null, ['client_uuid' => 'iss-1']);
        $i2 = $this->issue($a, '50', '24K', null, ['client_uuid' => 'iss-1']);
        $this->assertSame($i1->id, $i2->id);
        $r1 = $this->receiveFinished($a, '10', '24K', null, [], ['client_uuid' => 'rcv-1']);
        $r2 = $this->receiveFinished($a, '10', '24K', null, [], ['client_uuid' => 'rcv-1']);
        $this->assertSame($r1[0]->id, $r2[0]->id);
        $p1 = $this->op('payWage', $a, ['client_uuid' => 'pay-1', 'date' => '2026-05-25', 'amount' => '100', 'method' => 'cash']);
        $p2 = $this->op('payWage', $a, ['client_uuid' => 'pay-1', 'date' => '2026-05-25', 'amount' => '100', 'method' => 'cash']);
        $this->assertSame($p1->id, $p2->id);

        $this->assertSame(1, GoldIssue::withoutGlobalScopes()->count());
        $this->assertSame(1, GoldReceipt::withoutGlobalScopes()->count());
        $this->assertSame(1, KarigarWageEntry::withoutGlobalScopes()->where('kind', 'payment')->count());
        $this->assertSame(3, DB::table('journals')->where('source_type', 'work_order')->count());
    }

    public function test_atomic_a_failure_after_the_journal_leaves_nothing(): void
    {
        $o = $this->order();
        KarigarService::$afterJournal = fn () => throw new \RuntimeException('boom');
        foreach ([fn () => $this->issue($o), fn () => $this->op('complete', $o, ['date' => '2026-05-21'])] as $i => $fn) {
            try {
                $fn();
            } catch (\RuntimeException|ValidationException) {
            }
        }
        KarigarService::$afterJournal = null;
        $this->issue($o);
        KarigarService::$afterJournal = fn () => throw new \RuntimeException('boom');
        try {
            $this->receiveFinished($o, '49.5', '24K', null, ['to_stock' => true, 'category_id' => $this->categoryId($this->shop)]);
            $this->fail('no exception');
        } catch (\RuntimeException) {
        }
        KarigarService::$afterJournal = null;
        $this->assertSame(1, GoldIssue::withoutGlobalScopes()->count());
        $this->assertSame(0, GoldReceipt::withoutGlobalScopes()->count());
        $this->assertSame(0, Item::withoutGlobalScopes()->count());
        $this->assertSame(1, DB::table('journals')->where('source_type', 'work_order')->count());
        $this->assertSame(WorkOrder::OPEN, $o->fresh()->status);
    }

    public function test_rows_are_immutable_even_for_raw_sql(): void
    {
        $o = $this->order();
        $this->issue($o);
        $this->receiveFinished($o, '10');
        $this->op('payWage', $o, ['date' => '2026-05-25', 'amount' => '100', 'method' => 'cash']);

        foreach (['gold_issues' => 'weight', 'gold_receipts' => 'weight', 'karigar_wage_entries' => 'amount'] as $table => $col) {
            foreach ([fn () => DB::table($table)->update([$col => 1]), fn () => DB::table($table)->delete()] as $sql) {
                try {
                    $sql();
                    $this->fail("{$table} changed");
                } catch (\Illuminate\Database\QueryException $e) {
                    $this->assertMatchesRegularExpression('/immutable|cannot be deleted/', $e->getMessage());
                }
            }
        }
        foreach ([['wage_value' => '1'], ['allowed_wastage_percent' => '50'], ['status' => 'completed']] as $change) {
            try {
                DB::table('work_orders')->where('id', $o->id)->update($change);
                $this->fail('work order changed: '.json_encode($change));
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertStringContainsString('immutable', $e->getMessage());
            }
        }
        $this->expectException(\LogicException::class);
        $o->fresh()->forceFill(['description' => 'changed'])->save();
    }

    public function test_tenant_isolation_both_ways(): void
    {
        $mine = $this->order();
        [$other, $otherOwner] = $this->business();
        $theirKarigar = $this->makeKarigar($other);
        $theirs = $this->order([], $otherOwner, $other, $theirKarigar);

        // my karigar is invisible to the other business, and the other way round
        try {
            $this->order([], $otherOwner, $other, $this->karigar);
            $this->fail('foreign karigar accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('party_id', $e->errors());
        }
        $this->actAs($this->owner);
        $this->assertNull(WorkOrder::find($theirs->id));
        $this->actAs($otherOwner, $other);
        $this->assertNull(WorkOrder::find($mine->id));

        // acting on the other business's order from my tenant is refused
        $this->actAs($this->owner);
        try {
            KarigarService::issueGold($theirs, ['client_uuid' => 'x1', 'date' => '2026-05-02', 'purity_id' => $this->purityId($this->shop, '24K'), 'weight' => '1'], $this->owner);
            $this->fail('foreign order accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('work_order', $e->errors());
        }
        $this->assertSame(0, GoldIssue::withoutGlobalScopes()->count());
    }

    public function test_mutation_checks_the_tests_would_catch(): void
    {
        // 1) a receipt whose Out side is not the karigar's gold leaves the karigar balance wrong
        $o = $this->order();
        $this->issue($o);
        [$r] = $this->receiveFinished($o);
        $this->assertNotSame('0.00000', $this->fineOn((int) $r->journal_id, T::KARIGAR_GOLD, 'out'));
        $this->assertSame('0.00000', $this->fineOn((int) $r->journal_id, T::GOLD_STOCK, 'out'), 'the receipt never takes gold out of stock');

        // 2) the over-limit rule uses ">" not ">=": exactly at the limit is not over, a hair above is
        $this->assertFalse(KarigarService::overLimit(Decimal::of('0.5'), Decimal::of('50'), Decimal::of('1')));
        $this->assertTrue(KarigarService::overLimit(Decimal::of('0.50001'), Decimal::of('50'), Decimal::of('1')));

        // 3) the per-gram wage is rate x FINISHED net weight (scrap does not earn a wage), rounded half-up to paisa
        $w = $this->order(['wage_value' => '33.33']);
        $this->issue($w, '10');
        $rs = $this->op('receive', $w, ['date' => '2026-05-10', 'lines' => [
            ['kind' => 'finished', 'purity_id' => $this->purityId($this->shop, '24K'), 'gross' => '1.23457'],
            ['kind' => 'scrap', 'purity_id' => $this->purityId($this->shop, '24K'), 'gross' => '2'],
        ]]);
        $this->assertSame('41.15', $this->moneyOn((int) $rs[0]->journal_id, T::KARIGAR_PAYABLE, 'credit'), '33.33 x 1.23457 = 41.1482181');
    }

    /** Gold still with the standard karigar per purity, from the ledger. */
    private function goldWith(): array
    {
        $this->actAs($this->owner);

        return KarigarService::goldWithKarigar($this->karigar->id);
    }
}
