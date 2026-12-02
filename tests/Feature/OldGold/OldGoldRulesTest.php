<?php

namespace Tests\Feature\OldGold;

use App\Models\ActivityLog;
use App\Models\OldGoldTransaction;
use App\Support\OldGold\OldGoldService;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Business rules: refusals, permissions, idempotency, atomicity, immutability, audit, exchange limits. */
class OldGoldRulesTest extends OldGoldTestCase
{
    private function refused(callable $fn, string $field): void
    {
        try {
            $fn();
            $this->fail("expected a refusal on {$field}");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors(), json_encode($e->errors(), JSON_UNESCAPED_UNICODE));
        }
    }

    private function nothingWritten(): void
    {
        $this->assertSame(0, DB::table('old_gold_transactions')->count());
        $this->assertSame(0, DB::table('old_gold_lines')->count());
        $this->assertSame(0, DB::table('journals')->where('source_type', 'old_gold')->count());
    }

    public function test_no_approved_rate_is_refused_never_guessed(): void
    {
        $p = $this->customer();
        $this->refused(fn () => $this->buy(['party_id' => $p->id, 'lines' => [['purity_id' => $this->purityId($this->shop, '18K'), 'gross_weight' => '5']], 'payments' => $this->cash('1')]), 'lines.0.purity_id');
        $this->nothingWritten();
    }

    public function test_input_refusals(): void
    {
        $p = $this->customer();
        $pay = $this->cash('106400');
        $cases = [
            'party_id' => ['lines' => [$this->lineA()], 'payments' => $pay],
            'payments' => ['party_id' => $p->id, 'lines' => [$this->lineA()], 'payments' => $this->cash('106399.99')],
            'lines' => ['party_id' => $p->id, 'lines' => [], 'payments' => $pay],
            'lines.0.gross_weight' => ['party_id' => $p->id, 'lines' => [$this->lineA(['gross_weight' => 11.664])], 'payments' => $pay],   // floats are refused
            'lines.0.stone_weight' => ['party_id' => $p->id, 'lines' => [$this->lineA(['stone_weight' => '11.664'])], 'payments' => $pay],
            'lines.0.deduction_percent' => ['party_id' => $p->id, 'lines' => [$this->lineA(['deduction_percent' => '100'])], 'payments' => $pay],
            'payments.0.method' => ['party_id' => $p->id, 'lines' => [$this->lineA()], 'payments' => [['method' => 'advance', 'amount' => '106400']]],
        ];
        foreach ($cases as $field => $input) {
            $this->refused(fn () => $this->buy($input), $field);
        }
        $this->refused(fn () => $this->buy(['client_uuid' => 'bad uuid!', 'party_id' => $p->id, 'lines' => [$this->lineA()], 'payments' => $pay]), 'client_uuid');
        $this->nothingWritten();
    }

    public function test_permissions_are_checked_in_the_service(): void
    {
        $p = $this->customer();
        $viewer = $this->createStaff($this->shop, ['oldgold.view', 'pos.sell']);
        $this->refused(fn () => $this->buy(['party_id' => $p->id, 'lines' => [$this->lineA()], 'payments' => $this->cash('106400')], $viewer), 'lines');

        $tx = $this->buy(['party_id' => $p->id, 'lines' => [$this->lineA()], 'payments' => $this->cash('106400')]);
        $this->actAs($viewer);
        $this->refused(fn () => OldGoldService::cancel($tx, 'x', $viewer), 'reason');

        // a seller without oldgold.manage cannot take old gold on a sale
        $piece = $this->piece22();
        $this->refused(fn () => $this->issue(['items' => [['item_id' => $piece->id]], 'party_id' => $p->id, 'payments' => $this->cash('13100'), 'old_gold' => ['lines' => [$this->lineA()]]], $viewer), 'old_gold');
        $this->assertSame(1, OldGoldTransaction::withoutGlobalScopes()->count());
    }

    public function test_a_manual_deduction_is_snapshotted_and_needs_the_manage_permission(): void
    {
        $p = $this->customer();
        $tx = $this->buy(['party_id' => $p->id, 'lines' => [$this->lineA(['deduction_percent' => '2.5'])], 'payments' => $this->cash('109200')]);
        // 112,000 Ã— 2.5 % = 2,800.00 â†’ 109,200.00
        $line = $tx->lines->first();
        $this->assertSame(['2.5000', 'manual', '2800.00', '109200.00'], [$line->deduction_percent, $line->deduction_source, $line->deduction_amount, $line->value]);
        $this->assertTrue(ActivityLog::where('action', 'oldgold.purchase')->latest('id')->first()->meta['manual_deduction'] ?? false);
    }

    public function test_the_same_uuid_posts_once(): void
    {
        $p = $this->customer();
        $in = ['client_uuid' => 'same-1', 'party_id' => $p->id, 'lines' => [$this->lineA()], 'payments' => $this->cash('106400')];
        $a = $this->buy($in);
        $b = $this->buy($in);
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, DB::table('old_gold_transactions')->count());
        $this->assertSame(1, DB::table('journals')->where('source_type', 'old_gold')->count());
    }

    public function test_a_failure_after_the_journal_leaves_nothing_and_gives_the_number_back(): void
    {
        $p = $this->customer();
        OldGoldService::$afterJournal = fn () => throw new RuntimeException('boom');
        try {
            $this->buy(['party_id' => $p->id, 'lines' => [$this->lineA()], 'payments' => $this->cash('106400')]);
            $this->fail('no exception');
        } catch (RuntimeException) {
        }
        OldGoldService::$afterJournal = null;
        $this->nothingWritten();
        $this->assertSame(0, ActivityLog::where('action', 'oldgold.purchase')->count());
        $this->assertSame('OG-'.$this->shop->id.'-000001', $this->buy(['party_id' => $p->id, 'lines' => [$this->lineA()], 'payments' => $this->cash('106400')])->number);
    }

    public function test_rows_are_immutable_even_for_raw_sql(): void
    {
        $p = $this->customer();
        $tx = $this->buy(['party_id' => $p->id, 'lines' => [$this->lineA()], 'payments' => $this->cash('106400')]);
        foreach ([
            fn () => DB::table('old_gold_transactions')->where('id', $tx->id)->update(['total_value' => '1.00']),
            fn () => DB::table('old_gold_transactions')->where('id', $tx->id)->delete(),
            fn () => DB::table('old_gold_lines')->update(['value' => '1.00']),
            fn () => DB::table('old_gold_lines')->delete(),
            fn () => DB::table('old_gold_payments')->update(['amount' => '1.00']),
            fn () => DB::table('old_gold_transactions')->where('id', $tx->id)->update(['status' => 'cancelled']),   // cancel columns missing
        ] as $i => $write) {
            try {
                $write();
                $this->fail("raw write {$i} was allowed");
            } catch (\Illuminate\Database\QueryException) {
            }
        }
        $this->assertSame('106400.00', OldGoldTransaction::withoutGlobalScopes()->find($tx->id)->total_value);
        $this->expectException(\LogicException::class);
        $tx->update(['note' => 'changed']);
    }

    public function test_purchase_and_cancel_are_audited_as_sensitive(): void
    {
        $p = $this->customer();
        $tx = $this->buy(['party_id' => $p->id, 'lines' => [$this->lineA()], 'payments' => $this->cash('106400')]);
        $this->actAs($this->owner);
        OldGoldService::cancel($tx, 'à¦­à§à¦²', $this->owner);
        foreach (['oldgold.purchase', 'oldgold.cancel'] as $action) {
            $row = ActivityLog::where('action', $action)->firstOrFail();
            $this->assertTrue((bool) $row->sensitive, $action);
        }
    }

    public function test_exchange_limits(): void
    {
        $piece = $this->piece22();
        $p = $this->customer();
        // walk-in: refused
        $this->refused(fn () => $this->issue(['items' => [['item_id' => $piece->id]], 'payments' => $this->cash('13100'), 'old_gold' => ['lines' => [$this->lineA()]]]), 'party_id');
        // old gold + payments above the total: refused (no change is paid out by an invoice)
        $this->refused(fn () => $this->issue(['items' => [['item_id' => $piece->id]], 'party_id' => $p->id, 'payments' => $this->cash('13100.01'), 'old_gold' => ['lines' => [$this->lineA()]]]), 'old_gold');
        $this->assertSame(0, DB::table('old_gold_transactions')->count());
        $this->assertSame(0, DB::table('invoices')->count());
        Tenancy::clear();
    }
}
