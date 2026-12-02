<?php

namespace Tests\Feature\Inventory;

use App\Models\Item;
use App\Models\Purity;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Support\Inventory\StockService;
use App\Support\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsInventory;
use Tests\TestCase;

/**
 * The stock rules, exercised on the service directly. Every number is worked out by hand in the comment beside it.
 */
class StockServiceTest extends TestCase
{
    use RefreshDatabase, BuildsInventory;

    private function refuses(callable $fn, string $field): void
    {
        try {
            $fn();
            $this->fail("expected a validation error on {$field}");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    // ------------------------------------------------------------------ receive

    public function test_receiving_computes_net_and_a_fine_weight_snapshot_and_writes_one_movement_and_one_audit_row(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();

        // 1 bhori 22K, 0 stone: net 11.664; fine 11.664 × 0.9166666667 = 10.69200 (5 dp)
        $item = $this->stock($owner);
        $this->assertSame('11.66400', $item->net_weight);
        $this->assertSame('10.69200', $item->fine_weight);
        $this->assertSame('in_stock', $item->status);
        $this->assertSame($shop->id, $item->shop_id);
        $this->assertSame($shop->id, $item->business_id);
        $this->assertSame('000001', $item->tag_no);
        $this->assertSame('000001', $item->barcode, 'the barcode defaults to the tag number');

        $m = StockMovement::firstOrFail();
        $this->assertSame('received', $m->type);
        $this->assertNull($m->gross_before);
        $this->assertSame('11.66400', $m->gross_after);
        $this->assertSame('10.69200', $m->fine_after);
        $this->assertSame([null, 'in_stock'], [$m->status_before, $m->status_after]);

        $log = DB::table('audit_logs')->where('action', 'inventory.item.receive')->get();
        $this->assertCount(1, $log);
        $this->assertSame(1, (int) $log[0]->sensitive);
    }

    public function test_stone_is_deducted_and_21k_fine_weight_is_exact(): void
    {
        [, $owner] = $this->inventoryBusiness();
        $shop = $owner->shop;
        // gross 25 − stone 1.25 = net 23.75 ; 21K = 0.875 → fine 20.78125
        $item = $this->stock($owner, ['gross_weight' => '25', 'stone_weight' => '1.25', 'purity_id' => $this->purityId($shop, '21K')]);
        $this->assertSame(['25.00000', '1.25000', '23.75000', '20.78125'], [$item->gross_weight, $item->stone_weight, $item->net_weight, $item->fine_weight]);
    }

    public function test_receive_refuses_bad_input(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $this->actAs($owner);
        $base = ['category_id' => $this->categoryId($shop), 'purity_id' => $this->purityId($shop, '22K'), 'gross_weight' => '10'];

        $this->refuses(fn () => StockService::receive([...$base, 'stone_weight' => '10'], $owner->id), 'stone_weight');   // stone = gross
        $this->refuses(fn () => StockService::receive([...$base, 'stone_weight' => '11'], $owner->id), 'stone_weight');
        $this->refuses(fn () => StockService::receive([...$base, 'gross_weight' => '0'], $owner->id), 'gross_weight');
        $this->refuses(fn () => StockService::receive([...$base, 'gross_weight' => '-1'], $owner->id), 'gross_weight');
        $this->refuses(fn () => StockService::receive([...$base, 'gross_weight' => '1.123456'], $owner->id), 'gross_weight');
        $this->refuses(fn () => StockService::receive([...$base, 'gross_weight' => '1e3'], $owner->id), 'gross_weight');
        $this->refuses(fn () => StockService::receive([...$base, 'making_type' => 'bogus'], $owner->id), 'making_type');
        $this->refuses(fn () => StockService::receive([...$base, 'wastage_type' => 'percent', 'wastage_value' => '101'], $owner->id), 'wastage_value');
        $this->refuses(fn () => StockService::receive([...$base, 'cost_price' => '-5'], $owner->id), 'cost_price');
        $this->refuses(fn () => StockService::receive([...$base, 'category_id' => 99999], $owner->id), 'category_id');
        // the traditional purity is unconfigured and inactive: never guessed
        $this->refuses(fn () => StockService::receive([...$base, 'purity_id' => $this->purityId($shop, 'TRAD')], $owner->id), 'purity_id');
        $this->assertSame(0, Item::count());
        $this->assertSame(0, StockMovement::count());
    }

    public function test_an_active_purity_without_a_fineness_is_refused(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $this->actAs($owner);
        $trad = Purity::findOrFail($this->purityId($shop, 'TRAD'));
        DB::table('purities')->where('id', $trad->id)->update(['is_active' => true]);   // active but fineness still NULL

        $this->refuses(fn () => StockService::receive([
            'category_id' => $this->categoryId($shop), 'purity_id' => $trad->id, 'gross_weight' => '5',
        ], $owner->id), 'purity_id');
    }

    public function test_weights_and_status_cannot_be_smuggled_through_receive_or_update(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $item = $this->stock($owner);
        $this->actAs($owner);
        $base = ['category_id' => $this->categoryId($shop), 'purity_id' => $this->purityId($shop, '22K'), 'gross_weight' => '5'];

        foreach (['status' => 'sold', 'shop_id' => 999, 'net_weight' => '1', 'fine_weight' => '1'] as $k => $v) {
            try {
                StockService::receive([...$base, $k => $v], $owner->id);
                $this->fail("{$k} must not be accepted");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach (['gross_weight' => '9', 'purity_id' => 1, 'cost_price' => '5', 'status' => 'sold', 'tag_no' => 'X'] as $k => $v) {
            try {
                StockService::update($item, [$k => $v]);
                $this->fail("{$k} must not be editable");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_item_model_refuses_direct_weight_or_status_edits(): void
    {
        [, $owner] = $this->inventoryBusiness();
        $item = $this->stock($owner);
        $this->actAs($owner);

        foreach (['gross_weight' => '99', 'status' => 'sold', 'cost_price' => '5'] as $k => $v) {
            try {
                $item->fresh()->update([$k => $v]);
                $this->fail("{$k}");
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\LogicException::class);
        $item->fresh()->delete();
    }

    public function test_duplicate_tag_and_barcode_are_refused_within_a_business_but_not_across(): void
    {
        [$shopA, $ownerA] = $this->inventoryBusiness();
        [$shopB, $ownerB] = $this->inventoryBusiness();
        $this->stock($ownerA, ['barcode' => 'ABC-1', 'tag_no' => 'T-1']);

        $this->actAs($ownerA);
        $base = ['category_id' => $this->categoryId($shopA), 'purity_id' => $this->purityId($shopA, '22K'), 'gross_weight' => '5', 'source' => 'opening'];
        $this->refuses(fn () => StockService::receive([...$base, 'barcode' => 'ABC-1'], $ownerA->id), 'barcode');
        $this->refuses(fn () => StockService::receive([...$base, 'tag_no' => 'T-1'], $ownerA->id), 'tag_no');
        $this->refuses(fn () => StockService::receive([...$base, 'barcode' => 'bad barcode'], $ownerA->id), 'barcode');   // a space
        $this->refuses(fn () => StockService::receive([...$base, 'barcode' => 'বাংলা'], $ownerA->id), 'barcode');       // not Code 128

        $other = $this->stock($ownerB, ['barcode' => 'ABC-1', 'tag_no' => 'T-1']);   // another business may reuse them
        $this->assertSame('ABC-1', $other->barcode);
    }

    public function test_update_changes_only_descriptive_fields_and_keeps_the_barcode_unique(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $a = $this->stock($owner);
        $b = $this->stock($owner);
        $this->actAs($owner);

        $u = StockService::update($a, ['name_bn' => 'সোনার আংটি', 'design_no' => 'D-7', 'making_type' => 'per_gram', 'making_value' => '350', 'category_id' => $this->categoryId($shop, 'chain')]);
        $this->assertSame('সোনার আংটি', $u->name_bn);
        $this->assertSame('350.00000', $u->making_value);
        $this->assertSame('11.66400', $u->gross_weight);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'inventory.item.update')->where('sensitive', 0)->count());

        $this->refuses(fn () => StockService::update($a, ['barcode' => $b->barcode]), 'barcode');
        StockService::update($a, ['name_bn' => 'সোনার আংটি']);   // nothing changed → no second audit row
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'inventory.item.update')->count());
    }

    // ------------------------------------------------------------------ the fine weight is a snapshot

    public function test_editing_a_purity_fineness_never_changes_existing_stock(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $item = $this->stock($owner);
        $this->assertSame('10.69200', $item->fine_weight);

        DB::table('purities')->where('id', $this->purityId($shop, '22K'))->update(['fineness' => '0.9000000000']);

        $this->assertSame('10.69200', $item->fresh()->fine_weight, 'stock keeps the fine weight it was received with');
        // but a NEW piece uses the new fineness: 11.664 × 0.9 = 10.4976
        $this->assertSame('10.49760', $this->stock($owner)->fine_weight);
    }

    // ------------------------------------------------------------------ adjustments (maker–checker)

    public function test_adjustment_flow_a_different_person_approves_and_the_movement_carries_before_and_after(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $staff = $this->createStaff($shop, ['inventory.view', 'inventory.adjust']);
        $item = $this->stock($owner);

        $this->actAs($staff);
        // gross 11.664 → 11.700 : net 11.700 ; fine 11.7 × 0.9166666667 = 10.72500 (10.7250000004 → 10.72500)
        $adj = StockService::requestAdjustment($item, ['gross_weight' => '11.7'], 'পুনরায় ওজন করা হয়েছে', $staff->id);
        $this->assertSame('pending', $adj->status);
        $this->assertSame('11.66400', $item->fresh()->gross_weight, 'nothing changes until approved');

        $this->actAs($owner);
        $done = StockService::approveAdjustment($adj, $owner, 'ঠিক আছে');
        $this->assertSame('approved', $done->status);

        $fresh = $item->fresh();
        $this->assertSame(['11.70000', '11.70000', '10.72500'], [$fresh->gross_weight, $fresh->net_weight, $fresh->fine_weight]);
        $m = StockMovement::where('type', 'adjustment')->firstOrFail();
        $this->assertSame(['11.66400', '11.70000'], [$m->gross_before, $m->gross_after]);
        $this->assertSame(['10.69200', '10.72500'], [$m->fine_before, $m->fine_after]);
        $this->assertSame([$staff->id, $owner->id], [$m->created_by, $m->approved_by]);
        $this->assertSame($m->id, $done->movement_id);
    }

    public function test_the_requester_can_never_approve_their_own_adjustment(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $both = $this->createStaff($shop, ['inventory.view', 'inventory.adjust', 'inventory.approve_adjust']);
        $item = $this->stock($owner);
        $this->actAs($both);
        $adj = StockService::requestAdjustment($item, ['gross_weight' => '12'], 'x', $both->id);

        $this->refuses(fn () => StockService::approveAdjustment($adj, $both), 'adjustment');
        $this->assertSame('11.66400', $item->fresh()->gross_weight);

        // even with approval switched off a STAFF member never approves their own
        $shop->update(['settings' => ['inventory' => ['require_adjust_approval' => false]]]);
        Tenancy::forgetShopCache();
        $this->refuses(fn () => StockService::approveAdjustment($adj, $both), 'adjustment');
    }

    public function test_the_owner_may_approve_their_own_request_only_when_the_setting_is_off(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $item = $this->stock($owner);
        $this->actAs($owner);
        $adj = StockService::requestAdjustment($item, ['gross_weight' => '12'], 'x', $owner->id);

        $this->refuses(fn () => StockService::approveAdjustment($adj, $owner), 'adjustment');   // default: approval required, even for the owner

        $shop->update(['settings' => ['inventory' => ['require_adjust_approval' => false]]]);
        Tenancy::forgetShopCache();
        $this->actAs($owner);
        StockService::approveAdjustment($adj, $owner);
        $this->assertSame('12.00000', $item->fresh()->gross_weight);
    }

    public function test_adjustments_cover_purity_and_cost_and_refuse_a_no_op_a_second_pending_and_a_bad_item_state(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $checker = $this->createStaff($shop, ['inventory.approve_adjust']);
        $item = $this->stock($owner);
        $this->actAs($owner);

        $this->refuses(fn () => StockService::requestAdjustment($item, [], 'nothing', $owner->id), 'item');                      // no change
        $this->refuses(fn () => StockService::requestAdjustment($item, ['gross_weight' => '12'], '  ', $owner->id), 'reason');   // reason required
        $this->refuses(fn () => StockService::requestAdjustment($item, ['purity_id' => $this->purityId($shop, 'TRAD')], 'x', $owner->id), 'purity_id');

        // 11.664 of 22K → 21K (0.875): fine = 11.664 × 0.875 = 10.206 ; cost recorded
        $adj = StockService::requestAdjustment($item, ['purity_id' => $this->purityId($shop, '21K'), 'cost_price' => '95000.50'], 'ভুল পিউরিটি', $owner->id);
        $this->refuses(fn () => StockService::requestAdjustment($item, ['gross_weight' => '13'], 'again', $owner->id), 'item');   // one pending at a time
        $this->refuses(fn () => StockService::markSold($item, 'invoice', '1', $owner->id), 'item');                              // cannot sell with a pending correction
        $this->refuses(fn () => StockService::writeOff($item, 'lost', $owner->id), 'item');

        $this->actAs($checker);
        StockService::approveAdjustment($adj, $checker);
        $f = $item->fresh();
        $this->assertSame([$this->purityId($shop, '21K'), '10.20600', '95000.50'], [$f->purity_id, $f->fine_weight, $f->cost_price]);
        $this->refuses(fn () => StockService::approveAdjustment($adj, $checker), 'adjustment');   // decided once

        // a sold piece cannot be adjusted
        $this->actAs($owner);
        StockService::markSold($item, 'invoice', '1', $owner->id);
        $this->refuses(fn () => StockService::requestAdjustment($item, ['gross_weight' => '13'], 'x', $owner->id), 'item');
    }

    public function test_a_rejected_adjustment_changes_nothing_and_the_requester_may_withdraw(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $item = $this->stock($owner);
        $this->actAs($owner);
        $adj = StockService::requestAdjustment($item, ['gross_weight' => '12'], 'x', $owner->id);

        $r = StockService::rejectAdjustment($adj, $owner, 'ভুল');
        $this->assertSame('rejected', $r->status);
        $this->assertSame('11.66400', $item->fresh()->gross_weight);
        $this->assertSame(0, StockMovement::where('type', 'adjustment')->count());
        $this->refuses(fn () => StockService::rejectAdjustment($adj, $owner), 'adjustment');
        // and a fresh request is possible again
        StockService::requestAdjustment($item, ['gross_weight' => '12'], 'y', $owner->id);
        $this->assertSame(1, StockAdjustment::where('status', 'pending')->count());
    }

    // ------------------------------------------------------------------ transfers

    public function test_a_transfer_moves_the_item_on_acceptance_with_two_movements(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $branch = $this->createBranch($shop);
        $item = $this->stock($owner);

        $this->actAs($owner);
        $t = StockService::requestTransfer($item, $branch->id, 'দোকানে পাঠান', $owner->id);
        $this->assertSame('transferring', $item->fresh()->status);
        $this->assertSame(0, StockMovement::whereIn('type', ['transfer_out', 'transfer_in'])->count());
        $this->refuses(fn () => StockService::markSold($item, 'invoice', '9', $owner->id), 'item');
        $this->refuses(fn () => StockService::requestAdjustment($item, ['gross_weight' => '12'], 'x', $owner->id), 'item');

        // accepting from the ORIGIN is refused; it must be the destination branch
        $this->refuses(fn () => StockService::acceptTransfer($t, $owner->id), 'transfer');

        $this->actAs($owner, $branch);
        $done = StockService::acceptTransfer($t, $owner->id);
        $this->assertSame('accepted', $done->status);

        $moved = Item::withoutGlobalScopes()->findOrFail($item->id);
        $this->assertSame([$branch->id, 'in_stock'], [$moved->shop_id, $moved->status]);
        $out = StockMovement::where('type', 'transfer_out')->firstOrFail();
        $in = StockMovement::where('type', 'transfer_in')->firstOrFail();
        $this->assertSame([$shop->id, $branch->id, 'transferring'], [$out->shop_id, $out->counterpart_shop_id, $out->status_after]);
        $this->assertSame([$branch->id, $shop->id, 'in_stock'], [$in->shop_id, $in->counterpart_shop_id, $in->status_after]);
        $this->assertSame('11.66400', $in->gross_after);
    }

    public function test_reject_and_cancel_restore_the_item_and_only_from_the_right_side(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $branch = $this->createBranch($shop);
        $a = $this->stock($owner);
        $b = $this->stock($owner);

        $this->actAs($owner);
        $ta = StockService::requestTransfer($a, $branch->id, null, $owner->id);
        $tb = StockService::requestTransfer($b, $branch->id, null, $owner->id);

        $this->refuses(fn () => StockService::rejectTransfer($ta, null, $owner->id), 'transfer');   // origin cannot reject
        StockService::cancelTransfer($ta, 'ভুল', $owner->id);
        $this->assertSame(['cancelled', 'in_stock'], [$ta->fresh()->status, $a->fresh()->status]);

        $this->actAs($owner, $branch);
        $this->refuses(fn () => StockService::cancelTransfer($tb, null, $owner->id), 'transfer');   // destination cannot cancel
        StockService::rejectTransfer($tb, 'না', $owner->id);
        $this->assertSame(['rejected', 'in_stock', $shop->id], [$tb->fresh()->status, $b->fresh()->status, $b->fresh()->shop_id]);
        $this->refuses(fn () => StockService::acceptTransfer($tb, $owner->id), 'transfer');   // decided once
    }

    public function test_transfers_cannot_cross_businesses_or_go_nowhere(): void
    {
        [$shopA, $ownerA] = $this->inventoryBusiness();
        [$shopB] = $this->inventoryBusiness();
        $branchA = $this->createBranch($shopA);
        $item = $this->stock($ownerA);
        $this->actAs($ownerA);

        $this->refuses(fn () => StockService::requestTransfer($item, $shopB->id, null, $ownerA->id), 'to_shop_id');
        $this->refuses(fn () => StockService::requestTransfer($item, $shopA->id, null, $ownerA->id), 'to_shop_id');   // same branch
        $branchA->update(['status' => 'inactive']);
        $this->refuses(fn () => StockService::requestTransfer($item, $branchA->id, null, $ownerA->id), 'to_shop_id');
        $this->assertSame('in_stock', $item->fresh()->status);

        // and the database refuses it too, even around the service
        $this->expectException(QueryException::class);
        DB::table('stock_transfers')->insert([
            'business_id' => $shopA->id, 'from_shop_id' => $shopA->id, 'to_shop_id' => $shopB->id, 'item_id' => $item->id,
            'status' => 'pending', 'requested_by' => $ownerA->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ------------------------------------------------------------------ state machine

    public function test_reserve_release_sell_return_and_write_off_follow_the_state_machine(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $item = $this->stock($owner);
        $this->actAs($owner);

        $this->refuses(fn () => StockService::release($item, null, $owner->id), 'item');           // not reserved
        StockService::reserve($item, 'গ্রাহক রহিম', $owner->id);
        $this->assertSame('reserved', $item->fresh()->status);
        $this->refuses(fn () => StockService::reserve($item, null, $owner->id), 'item');           // already reserved
        $this->refuses(fn () => StockService::writeOff($item, 'x', $owner->id), 'item');           // release first
        $this->refuses(fn () => StockService::requestTransfer($item, $this->createBranch($shop)->id, null, $owner->id), 'item');
        StockService::release($item, null, $owner->id);

        StockService::markSold($item, 'invoice', '501', $owner->id);
        $this->assertSame('sold', $item->fresh()->status);
        foreach ([fn () => StockService::reserve($item, null, $owner->id), fn () => StockService::release($item, null, $owner->id),
            fn () => StockService::writeOff($item, 'x', $owner->id), fn () => StockService::markSold($item, 'invoice', '502', $owner->id)] as $illegal) {
            $this->refuses($illegal, 'item');
        }

        StockService::markReturned($item, 'sales_return', '77', $owner->id);
        $this->assertSame('in_stock', $item->fresh()->status);
        $this->refuses(fn () => StockService::markReturned($item, 'sales_return', '78', $owner->id), 'item');   // not sold any more

        StockService::writeOff($item, 'গলে গেছে', $owner->id);
        $this->assertSame('written_off', $item->fresh()->status);
        foreach ([fn () => StockService::reserve($item, null, $owner->id), fn () => StockService::markSold($item, 'invoice', '9', $owner->id),
            fn () => StockService::requestTransfer($item, $this->createBranch($shop)->id, null, $owner->id), fn () => StockService::markReturned($item, 'x', '1', $owner->id),
            fn () => StockService::update($item, ['name_bn' => 'x'])] as $illegal) {
            $this->refuses($illegal, 'item');
        }
        $this->assertSame('গলে গেছে', StockMovement::where('type', 'written_off')->firstOrFail()->reason);
    }

    public function test_mark_sold_and_mark_returned_are_idempotent_per_reference(): void
    {
        [, $owner] = $this->inventoryBusiness();
        $item = $this->stock($owner);
        $this->actAs($owner);

        StockService::markSold($item, 'invoice', '900', $owner->id);
        StockService::markSold($item, 'invoice', '900', $owner->id);   // a retry of the same call
        $this->assertSame(1, StockMovement::where('type', 'sold')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'inventory.item.sold')->count());

        StockService::markReturned($item, 'sales_return', '12', $owner->id);
        StockService::markReturned($item, 'sales_return', '12', $owner->id);
        $this->assertSame(1, StockMovement::where('type', 'returned')->count());
        $this->assertSame('in_stock', $item->fresh()->status);

        // the replay of the old sale does not sell it again
        StockService::markSold($item, 'invoice', '900', $owner->id);
        $this->assertSame('in_stock', $item->fresh()->status);
        $this->assertSame(1, StockMovement::where('type', 'sold')->count());
    }

    public function test_a_return_lands_in_the_branch_that_takes_it_back(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $branch = $this->createBranch($shop);
        $item = $this->stock($owner);
        $this->actAs($owner);
        StockService::markSold($item, 'invoice', '1', $owner->id);

        $this->actAs($owner, $branch);
        StockService::markReturned($item, 'sales_return', '1', $owner->id);
        $f = Item::withoutGlobalScopes()->find($item->id);
        $this->assertSame([$branch->id, 'in_stock'], [$f->shop_id, $f->status]);
        $m = StockMovement::where('type', 'returned')->firstOrFail();
        $this->assertSame([$branch->id, $shop->id], [$m->shop_id, $m->counterpart_shop_id]);
    }

    public function test_a_branch_cannot_sell_or_change_another_branchs_item(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $branch = $this->createBranch($shop);
        $item = $this->stock($owner);

        $this->actAs($owner, $branch);
        $this->refuses(fn () => StockService::markSold($item, 'invoice', '1', $owner->id), 'item');
        $this->refuses(fn () => StockService::update($item, ['name_bn' => 'x']), 'item');
        $this->assertSame('in_stock', Item::withoutGlobalScopes()->find($item->id)->status);
    }

    // ------------------------------------------------------------------ atomicity

    public function test_a_failure_part_way_through_leaves_nothing_behind_and_the_tag_number_is_reused(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $first = $this->stock($owner);
        $this->assertSame('000001', $first->tag_no);

        $this->actAs($owner);
        $attrs = ['category_id' => $this->categoryId($shop), 'purity_id' => $this->purityId($shop, '22K'), 'gross_weight' => '5', 'source' => 'opening'];
        try {
            // an unknown acting user makes the movement insert fail AFTER the item and the counter were written
            StockService::receive($attrs, 987654);
            $this->fail('the movement insert should have failed');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(1, Item::count());
        $this->assertSame(1, StockMovement::count());
        $this->assertSame(1, (int) DB::table('item_tag_counters')->value('last_number'), 'the counter rolled back with the item');
        $this->assertSame('000002', StockService::receive($attrs, $owner->id)->tag_no, 'no gap');
    }

    public function test_tag_numbers_are_sequential_per_business_and_honour_the_prefix_setting(): void
    {
        [$shopA, $ownerA] = $this->inventoryBusiness(['settings' => ['inventory' => ['tag_prefix' => 'RJ-']]]);
        [, $ownerB] = $this->inventoryBusiness();

        $this->assertSame(['RJ-000001', 'RJ-000002'], [$this->stock($ownerA)->tag_no, $this->stock($ownerA)->tag_no]);
        $this->assertSame('000001', $this->stock($ownerB)->tag_no, 'every business counts on its own');
        $branch = $this->createBranch($shopA);
        $this->assertSame('RJ-000003', $this->stock($ownerA, [], $branch)->tag_no, 'a branch shares the business counter and prefix');
    }
}
