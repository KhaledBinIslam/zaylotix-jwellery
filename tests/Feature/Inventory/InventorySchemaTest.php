<?php

namespace Tests\Feature\Inventory;

use App\Models\Item;
use App\Models\StockMovement;
use App\Support\Gold\Pricing\MakingChargeType;
use App\Support\Gold\Pricing\WastageType;
use App\Support\Inventory\CategoryCatalog;
use App\Support\Inventory\StockService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsInventory;
use Tests\TestCase;

/** What the DATABASE itself refuses, even around the application (raw SQL). */
class InventorySchemaTest extends TestCase
{
    use RefreshDatabase, BuildsInventory;

    private function row(object $shop, object $owner, array $over = []): array
    {
        return $over + [
            'shop_id' => $shop->id, 'business_id' => $shop->businessRootId(), 'tag_no' => 'RAW-'.uniqid(), 'barcode' => 'RAW-'.uniqid(),
            'category_id' => $this->categoryId($shop), 'purity_id' => $this->purityId($shop, '22K'),
            'gross_weight' => '10', 'stone_weight' => '1', 'net_weight' => '9', 'fine_weight' => '8', 'status' => 'in_stock',
            'created_at' => now(), 'updated_at' => now(),
        ];
    }

    private function refused(callable $fn, string $pattern): void
    {
        try {
            $fn();
            $this->fail("the database should have refused ({$pattern})");
        } catch (QueryException $e) {
            $this->assertMatchesRegularExpression($pattern, $e->getMessage());
        }
    }

    public function test_a_consistent_raw_row_is_accepted_and_the_check_constraints_refuse_the_rest(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        DB::table('items')->insert($this->row($shop, $owner));   // 10 − 1 = 9, fine ≤ net: fine
        // float noise must not trip the net = gross − stone check: 0.3 − 0.1 = 0.2
        DB::table('items')->insert($this->row($shop, $owner, ['gross_weight' => '0.3', 'stone_weight' => '0.1', 'net_weight' => '0.2', 'fine_weight' => '0.1']));

        $bad = [
            'net ≠ gross − stone' => [['net_weight' => '8.5'], '/items_weights_consistent/'],
            'stone > gross' => [['stone_weight' => '11', 'net_weight' => '-1'], '/items_weights_consistent/'],
            'gross = 0' => [['gross_weight' => '0', 'stone_weight' => '0', 'net_weight' => '0', 'fine_weight' => '0'], '/items_weights_consistent/'],
            'negative stone' => [['stone_weight' => '-1', 'net_weight' => '11'], '/items_weights_consistent/'],
            'fine > net' => [['fine_weight' => '9.5'], '/items_fine_weight_in_range/'],
            'unknown status' => [['status' => 'lost'], '/items_status_allowed/'],
            'bad making type' => [['making_type' => 'magic'], '/items_pricing_config_valid/'],
            'bad wastage type' => [['wastage_type' => 'magic'], '/items_pricing_config_valid/'],
            'negative cost' => [['cost_price' => '-1'], '/items_pricing_config_valid/'],
            'negative stone charge' => [['stone_charge' => '-1'], '/items_pricing_config_valid/'],
        ];
        foreach ($bad as $label => [$over, $pattern]) {
            $this->refused(fn () => DB::table('items')->insert($this->row($shop, $owner, $over)), $pattern);
        }
    }

    public function test_every_library_making_and_wastage_type_is_accepted(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        foreach (MakingChargeType::cases() as $c) {
            DB::table('items')->insert($this->row($shop, $owner, ['making_type' => $c->value]));
        }
        foreach (WastageType::cases() as $c) {
            DB::table('items')->insert($this->row($shop, $owner, ['wastage_type' => $c->value]));
        }
        $this->assertSame(8, DB::table('items')->count());
    }

    public function test_tag_and_barcode_are_unique_per_business_by_index(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        DB::table('items')->insert($this->row($shop, $owner, ['tag_no' => 'T1', 'barcode' => 'B1']));

        $this->refused(fn () => DB::table('items')->insert($this->row($shop, $owner, ['tag_no' => 'T1'])), '/UNIQUE|Duplicate/i');
        $this->refused(fn () => DB::table('items')->insert($this->row($shop, $owner, ['barcode' => 'B1'])), '/UNIQUE|Duplicate/i');
    }

    public function test_an_item_stays_inside_its_business_and_is_never_deleted_or_retagged(): void
    {
        [$shopA, $ownerA] = $this->inventoryBusiness();
        [$shopB] = $this->inventoryBusiness();
        $item = $this->stock($ownerA);

        $this->refused(fn () => DB::table('items')->insert($this->row($shopA, $ownerA, ['shop_id' => $shopB->id])), '/shop_id must be/');
        $this->refused(fn () => DB::table('items')->where('id', $item->id)->update(['shop_id' => $shopB->id]), '/same business/');
        $this->refused(fn () => DB::table('items')->where('id', $item->id)->update(['business_id' => $shopB->id]), '/can never change/');
        $this->refused(fn () => DB::table('items')->where('id', $item->id)->update(['tag_no' => 'NEW']), '/can never change/');
        $this->refused(fn () => DB::table('items')->where('id', $item->id)->delete(), '/cannot be deleted/');
    }

    public function test_the_stock_ledger_is_append_only_even_with_raw_sql(): void
    {
        [, $owner] = $this->inventoryBusiness();
        $item = $this->stock($owner);
        $m = StockMovement::firstOrFail();

        $this->refused(fn () => DB::table('stock_movements')->where('id', $m->id)->update(['gross_after' => '1']), '/append-only/');
        $this->refused(fn () => DB::table('stock_movements')->where('id', $m->id)->update(['reason' => 'edited']), '/append-only/');
        $this->refused(fn () => DB::table('stock_movements')->where('id', $m->id)->delete(), '/append-only/');
        $this->assertSame('11.66400', $m->fresh()->gross_after);

        try {
            $m->update(['reason' => 'x']);
            $this->fail('the model must refuse too');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_a_movement_needs_a_valid_type_a_reason_when_required_and_the_right_business(): void
    {
        [$shopA, $ownerA] = $this->inventoryBusiness();
        [$shopB] = $this->inventoryBusiness();
        $item = $this->stock($ownerA);
        $base = ['shop_id' => $shopA->id, 'business_id' => $shopA->id, 'item_id' => $item->id, 'type' => 'released', 'created_by' => $ownerA->id, 'created_at' => now()];

        DB::table('stock_movements')->insert($base);   // valid
        $this->refused(fn () => DB::table('stock_movements')->insert([...$base, 'type' => 'teleported']), '/type_allowed/');
        $this->refused(fn () => DB::table('stock_movements')->insert([...$base, 'type' => 'adjustment']), '/reason_required/');
        $this->refused(fn () => DB::table('stock_movements')->insert([...$base, 'type' => 'written_off', 'reason' => '']), '/reason_required/');
        $this->refused(fn () => DB::table('stock_movements')->insert([...$base, 'status_after' => 'gone']), '/status_allowed/');
        $this->refused(fn () => DB::table('stock_movements')->insert([...$base, 'shop_id' => $shopB->id]), '/must belong to business_id/');
        $this->refused(fn () => DB::table('stock_movements')->insert([...$base, 'business_id' => $shopB->id, 'shop_id' => $shopB->id]), '/item must belong/');
    }

    public function test_one_sale_per_item_and_reference_by_index(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $item = $this->stock($owner);
        $row = ['shop_id' => $shop->id, 'business_id' => $shop->id, 'item_id' => $item->id, 'type' => 'sold', 'reference_type' => 'invoice', 'reference_id' => '1', 'created_by' => $owner->id, 'created_at' => now()];
        DB::table('stock_movements')->insert($row);

        $this->refused(fn () => DB::table('stock_movements')->insert($row), '/UNIQUE|Duplicate/i');
    }

    public function test_a_decided_adjustment_is_frozen_and_never_deleted(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $item = $this->stock($owner);
        $this->actAs($owner);
        $adj = StockService::requestAdjustment($item, ['gross_weight' => '12'], 'r', $owner->id);

        $this->refused(fn () => DB::table('stock_adjustments')->where('id', $adj->id)->update(['proposed_gross_weight' => '99']), '/cannot be edited/');
        $this->refused(fn () => DB::table('stock_adjustments')->where('id', $adj->id)->update(['reason' => 'edited']), '/cannot be edited/');
        $this->refused(fn () => DB::table('stock_adjustments')->where('id', $adj->id)->update(['status' => 'approved', 'decided_by' => $owner->id, 'decided_at' => now()]), '/must name its stock movement/');
        $this->refused(fn () => DB::table('stock_adjustments')->where('id', $adj->id)->delete(), '/cannot be deleted/');

        StockService::rejectAdjustment($adj, $owner);
        $this->refused(fn () => DB::table('stock_adjustments')->where('id', $adj->id)->update(['status' => 'approved']), '/re-decided/');
        $this->refused(fn () => DB::table('stock_adjustments')->where('id', $adj->id)->update(['decision_note' => 'x']), '/re-decided/');
    }

    public function test_a_decided_transfer_is_frozen_and_never_deleted(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $branch = $this->createBranch($shop);
        $item = $this->stock($owner);
        $this->actAs($owner);
        $t = StockService::requestTransfer($item, $branch->id, 'n', $owner->id);

        $this->refused(fn () => DB::table('stock_transfers')->where('id', $t->id)->update(['to_shop_id' => $shop->id]), '/cannot be edited/');
        $this->refused(fn () => DB::table('stock_transfers')->where('id', $t->id)->delete(), '/cannot be deleted/');
        StockService::cancelTransfer($t, null, $owner->id);
        $this->refused(fn () => DB::table('stock_transfers')->where('id', $t->id)->update(['status' => 'accepted']), '/cannot be changed/');
    }

    public function test_default_categories_are_a_small_idempotent_list_and_a_new_business_has_no_items(): void
    {
        [$shop] = $this->inventoryBusiness();
        $before = DB::table('item_categories')->where('shop_id', $shop->id)->count();
        DB::table('item_categories')->where('shop_id', $shop->id)->where('code', 'ring')->update(['name_bn' => 'আংটি (আমার)']);
        CategoryCatalog::seedFor($shop);
        CategoryCatalog::seedFor($shop);

        $this->assertSame(10, $before);
        $this->assertSame(10, DB::table('item_categories')->where('shop_id', $shop->id)->count());
        $this->assertSame('আংটি (আমার)', DB::table('item_categories')->where('code', 'ring')->value('name_bn'), 'the shop\'s edit survives a re-seed');
        $this->assertSame(0, Item::withoutGlobalScopes()->count());
        $this->assertSame(0, DB::table('stock_movements')->count());
    }
}
