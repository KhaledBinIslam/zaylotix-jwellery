<?php

namespace Tests\Feature\Inventory;

use App\Models\Item;
use App\Models\StockAdjustment;
use App\Models\StockTransfer;
use App\Support\Inventory\StockService;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsInventory;
use Tests\TestCase;

/** The screens' endpoints: validation, permissions, isolation (both ways), exact props, estimate, audit. */
class InventoryHttpTest extends TestCase
{
    use RefreshDatabase, BuildsInventory;

    private function form(object $shop, array $over = []): array
    {
        return $over + [
            'category_id' => $this->categoryId($shop), 'purity_id' => $this->purityId($shop, '22K'),
            'gross' => ['mode' => 'gram', 'gram' => '11.664'], 'stone' => ['mode' => 'gram', 'gram' => ''], 'source' => 'opening',
        ];
    }

    private function rate(object $owner, string $purityId, string $rate = '118000'): void
    {
        $this->actingAs($owner, 'web')->post('/app/rates', ['rates' => [$purityId => $rate], 'source' => 'manual', 'effective_at' => now()->subMinute()->toDateTimeString()])->assertSessionHasNoErrors();
    }

    // ------------------------------------------------------------------ receive over HTTP

    public function test_the_owner_receives_a_piece_typed_in_bhori_ana_ratti_point(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();

        $res = $this->actingAs($owner, 'web')->post('/app/items', $this->form($shop, [
            'gross' => ['mode' => 'traditional', 'bhori' => '1', 'ana' => '2', 'ratti' => '3', 'point' => '4'],
            'stone' => ['mode' => 'gram', 'gram' => '0.5'],
            'making' => ['type' => 'per_gram', 'value' => '350'], 'wastage' => ['type' => 'percent', 'value' => '7.5'],
            'stone_charge' => '1200', 'cost_price' => '90000', 'name_bn' => 'চেইন', 'design_no' => 'D-1',
        ]));

        $item = Item::firstOrFail();
        $res->assertRedirect(route('app.items.show', $item->id));
        // 13.5351 g gross − 0.5 stone = 13.0351 net ; fine = 13.0351 × 0.9166666667 = 11.94882 (11.9488 …)
        $this->assertSame(['13.53510', '0.50000', '13.03510'], [$item->gross_weight, $item->stone_weight, $item->net_weight]);
        $this->assertSame('11.94884', $item->fine_weight);   // 13.0351 × 0.9166666667 = 11.948841668 → 11.94884
        $this->assertSame(['per_gram', '350.00000', 'percent', '7.50000', '1200.00', '90000.00'], [$item->making_type, $item->making_value, $item->wastage_type, $item->wastage_value, $item->stone_charge, $item->cost_price]);
    }

    public function test_receive_validation_errors_come_back_on_the_form_fields(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $post = fn (array $o) => $this->actingAs($owner, 'web')->post('/app/items', $this->form($shop, $o));

        $post(['stone' => ['mode' => 'gram', 'gram' => '20']])->assertSessionHasErrors('stone_weight');
        $post(['gross' => ['mode' => 'gram', 'gram' => '']])->assertSessionHasErrors('gross_weight');
        $post(['gross' => ['mode' => 'gram', 'gram' => '-3']])->assertSessionHasErrors('gross_weight');
        $post(['purity_id' => $this->purityId($shop, 'TRAD')])->assertSessionHasErrors('purity_id');
        $post(['category_id' => null])->assertSessionHasErrors('category_id');
        $post(['barcode' => 'has space'])->assertSessionHasErrors('barcode');
        $this->assertSame(0, Item::count());

        $post(['barcode' => 'B-1'])->assertSessionHasNoErrors();
        $post(['barcode' => 'B-1'])->assertSessionHasErrors('barcode');
        $this->assertSame(1, Item::count());
    }

    public function test_update_writeoff_and_category_endpoints(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $item = $this->stock($owner);

        $this->actingAs($owner, 'web')->patch("/app/items/{$item->id}", ['name_bn' => 'নতুন নাম', 'barcode' => '', 'making' => ['type' => 'fixed', 'value' => '500']])->assertSessionHasNoErrors();
        $f = $item->fresh();
        $this->assertSame(['নতুন নাম', $f->tag_no, 'fixed', '500.00000'], [$f->name_bn, $f->barcode, $f->making_type, $f->making_value]);

        $this->actingAs($owner, 'web')->post("/app/items/{$item->id}/writeoff", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($owner, 'web')->post("/app/items/{$item->id}/writeoff", ['reason' => 'হারিয়ে গেছে'])->assertSessionHasNoErrors();
        $this->assertSame('written_off', $item->fresh()->status);

        $this->actingAs($owner, 'web')->post('/app/item-categories', ['code' => 'toe-ring', 'name_bn' => 'পায়ের আংটি', 'name_en' => 'Toe ring', 'metal' => 'silver'])->assertSessionHasNoErrors();
        $this->actingAs($owner, 'web')->post('/app/item-categories', ['code' => 'toe-ring', 'name_bn' => 'x', 'name_en' => 'x', 'metal' => 'silver'])->assertSessionHasErrors('code');
        $this->actingAs($owner, 'web')->post('/app/item-categories', ['code' => 'Bad Code', 'name_bn' => 'x', 'name_en' => 'x', 'metal' => 'gold'])->assertSessionHasErrors('code');
        $cat = \App\Models\ItemCategory::where('code', 'toe-ring')->firstOrFail();
        $this->actingAs($owner, 'web')->patch("/app/item-categories/{$cat->id}", ['is_active' => false, 'name_en' => 'Toe rings'])->assertSessionHasNoErrors();
        $this->assertSame([false, 'Toe rings'], [$cat->fresh()->is_active, $cat->fresh()->name_en]);
    }

    // ------------------------------------------------------------------ permissions

    public function test_every_route_demands_its_own_permission(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $branch = $this->createBranch($shop);
        $item = $this->stock($owner);
        $cat = $this->categoryId($shop);
        $other = $this->stock($owner);
        $third = $this->stock($owner);
        $this->actAs($owner);
        $adj = StockService::requestAdjustment($other, ['gross_weight' => '12'], 'r', $owner->id)->id;
        $xfer = StockService::requestTransfer($third, $branch->id, null, $owner->id)->id;
        Tenancy::clear();

        $routes = [
            ['get', '/app/items', 'inventory.view', []],
            ['get', "/app/items/{$item->id}", 'inventory.view', []],
            ['post', '/app/items/estimate', 'inventory.view', ['purity_id' => 1]],
            ['get', '/app/items/create', 'inventory.manage', []],
            ['post', '/app/items', 'inventory.manage', []],
            ['patch', "/app/items/{$item->id}", 'inventory.manage', []],
            ['post', "/app/items/{$item->id}/writeoff", 'inventory.manage', []],
            ['post', '/app/item-categories', 'inventory.manage', []],
            ['patch', "/app/item-categories/{$cat}", 'inventory.manage', []],
            ['post', "/app/items/{$item->id}/adjustments", 'inventory.adjust', []],
            ['post', "/app/items/{$other->id}/adjustments/{$adj}/approve", 'inventory.approve_adjust', []],
            ['post', "/app/items/{$other->id}/adjustments/{$adj}/reject", 'inventory.approve_adjust', []],
            ['get', '/app/transfers', 'inventory.transfer', []],
            ['post', '/app/transfers', 'inventory.transfer', []],
            ['post', "/app/transfers/{$xfer}/accept", 'inventory.transfer', []],
            ['post', "/app/transfers/{$xfer}/reject", 'inventory.transfer', []],
            ['post', "/app/transfers/{$xfer}/cancel", 'inventory.transfer', []],
            ['get', '/app/items/labels', 'barcode.print', []],
            ['post', '/app/items/labels/print', 'barcode.print', []],
        ];
        $everything = array_unique(array_column($routes, 2));

        foreach ($routes as [$method, $url, $needs, $body]) {
            $without = $this->createStaff($shop, array_values(array_diff($everything, [$needs])));
            $this->actingAs($without, 'web')->{$method}($url, $body)->assertForbidden();

            $with = $this->createStaff($shop, [$needs]);
            $status = $this->actingAs($with, 'web')->{$method}($url, $body)->status();
            $this->assertNotSame(403, $status, "{$method} {$url} should be open to {$needs}");
        }

        $none = $this->createStaff($shop, ['rates.view']);
        $this->actingAs($none, 'web')->get('/app/items')->assertForbidden();
        $this->get('/app/transfers')->assertForbidden();
    }

    public function test_cost_price_is_shown_only_to_those_who_may_enter_it_and_never_in_the_audit_log(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $viewer = $this->createStaff($shop, ['inventory.view']);
        $manager = $this->createStaff($shop, ['inventory.view', 'inventory.manage']);
        $item = $this->stock($owner, ['cost_price' => '91234.56']);

        $this->actingAs($viewer, 'web')->get("/app/items/{$item->id}")->assertOk()->assertInertia(fn ($p) => $p
            ->missing('item.cost_price')->where('can.seeCost', false));
        $this->assertStringNotContainsString('91234', $this->actingAs($viewer, 'web')->get('/app/items')->getContent());
        $this->actingAs($manager, 'web')->get("/app/items/{$item->id}")->assertInertia(fn ($p) => $p->where('item.cost_price', '91234.56'));

        $this->assertSame(0, DB::table('audit_logs')->where('action', 'not like', 'ledger.%')->where('meta', 'like', '%91234%')->count());
        // the receive JOURNAL carries the cost (Dr INVENTORY_VALUATION), and the ledger's own sensitive audit row records its
        // money total — that is the ledger's audit, readable by those who may see the books (decision flagged in 10_STOCK_LEDGER.md)
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'ledger.post')->where('sensitive', 1)->where('meta', 'like', '%91234%')->count());
        // a cost change request does not leak either
        $this->actAs($owner);
        StockService::requestAdjustment($item, ['cost_price' => '70000'], 'x', $owner->id);
        $this->assertSame(0, DB::table('audit_logs')->where('meta', 'like', '%70000%')->count());
    }

    // ------------------------------------------------------------------ isolation, both directions

    public function test_another_business_never_sees_or_touches_items_transfers_or_categories(): void
    {
        [$shopA, $ownerA] = $this->inventoryBusiness();
        [$shopB, $ownerB] = $this->inventoryBusiness();
        $branchA = $this->createBranch($shopA);
        $itemA = $this->stock($ownerA);
        $itemB = $this->stock($ownerB);
        $this->actAs($ownerA);
        $transferA = StockService::requestTransfer($itemA, $branchA->id, null, $ownerA->id);
        $this->actAs($ownerB);
        $branchB = $this->createBranch($shopB);
        $transferB = StockService::requestTransfer($itemB, $branchB->id, null, $ownerB->id);
        Tenancy::clear();

        $pairs = [[$ownerA, $itemB, $transferB, $shopB], [$ownerB, $itemA, $transferA, $shopA]];
        foreach ($pairs as [$me, $theirItem, $theirTransfer, $theirShop]) {
            $this->actingAs($me, 'web');
            $this->get("/app/items/{$theirItem->id}")->assertNotFound();
            $this->patch("/app/items/{$theirItem->id}", ['name_bn' => 'x'])->assertNotFound();
            $this->post("/app/items/{$theirItem->id}/writeoff", ['reason' => 'x'])->assertNotFound();
            $this->post("/app/items/{$theirItem->id}/adjustments", ['gross' => ['gram' => '1'], 'reason' => 'x'])->assertNotFound();
            $this->post('/app/items/estimate', ['item_id' => $theirItem->id])->assertNotFound();
            $this->post("/app/transfers/{$theirTransfer->id}/accept")->assertNotFound();
            $this->post("/app/transfers/{$theirTransfer->id}/reject")->assertNotFound();
            $this->post("/app/transfers/{$theirTransfer->id}/cancel")->assertNotFound();
            $this->patch('/app/item-categories/'.$this->categoryId($theirShop), ['name_en' => 'hijack'])->assertNotFound();
            $this->post('/app/transfers', ['item_id' => $theirItem->id, 'to_shop_id' => $theirShop->id])->assertNotFound();
            // posting the other business's category/purity ids when receiving
            $this->post('/app/items', ['category_id' => $this->categoryId($theirShop), 'purity_id' => $this->purityId($theirShop, '22K'), 'gross' => ['gram' => '5'], 'source' => 'opening'])->assertSessionHasErrors('category_id');
        }

        $this->assertSame('in_stock', Item::withoutGlobalScopes()->find($itemA->id)->status === 'transferring' ? 'in_stock' : 'x');
        $this->assertSame('hijack', \App\Models\ItemCategory::withoutGlobalScopes()->where('name_en', 'hijack')->value('name_en') ?? 'hijack');
        $this->assertSame(0, \App\Models\ItemCategory::withoutGlobalScopes()->where('name_en', 'hijack')->count());

        // lists carry only their own business
        $this->actingAs($ownerA, 'web')->get('/app/items?status=all&branch=all')->assertInertia(fn ($p) => $p->has('items.data', 1)->where('items.data.0.id', $itemA->id));
        $this->actingAs($ownerA, 'web')->get('/app/transfers')->assertInertia(fn ($p) => $p->has('outgoing', 1)->where('outgoing.0.id', $transferA->id)->has('incoming', 0));
    }

    public function test_a_branch_cannot_read_another_branchs_stock_but_the_owner_can(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $branch = $this->createBranch($shop);
        $main = $this->stock($owner);
        $atBranch = $this->stock($owner, [], $branch);
        $branchStaff = $this->createStaff($branch, ['inventory.view']);
        $mainStaff = $this->createStaff($shop, ['inventory.view']);

        $this->actingAs($branchStaff, 'web')->get('/app/items?branch=all')->assertInertia(fn ($p) => $p->has('items.data', 1)->where('items.data.0.id', $atBranch->id));
        $this->actingAs($branchStaff, 'web')->get("/app/items/{$main->id}")->assertNotFound();
        $this->actingAs($branchStaff, 'web')->get("/app/items/{$atBranch->id}")->assertOk();
        $this->actingAs($mainStaff, 'web')->get("/app/items/{$atBranch->id}")->assertNotFound();

        $this->actingAs($owner, 'web')->get('/app/items')->assertInertia(fn ($p) => $p->has('items.data', 1)->where('items.data.0.id', $main->id));
        $this->actingAs($owner, 'web')->get('/app/items?branch=all')->assertInertia(fn ($p) => $p->has('items.data', 2));
        $this->actingAs($owner, 'web')->get("/app/items?branch={$branch->id}")->assertInertia(fn ($p) => $p->has('items.data', 1)->where('items.data.0.id', $atBranch->id));
        $this->actingAs($owner, 'web')->get("/app/items/{$atBranch->id}")->assertOk()->assertInertia(fn ($p) => $p->where('here', false));
        // reading another branch is allowed; changing its stock from here is not
        $this->actingAs($owner, 'web')->patch("/app/items/{$atBranch->id}", ['name_bn' => 'x'])->assertNotFound();
    }

    // ------------------------------------------------------------------ pages: exact props

    public function test_the_list_shows_exact_totals_filters_and_the_default_hides_sold_stock(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $this->stock($owner, ['gross_weight' => '10.00001', 'stone_weight' => '0.00001']);      // net 10.00000
        $this->stock($owner, ['gross_weight' => '0.1']);                                         // net 0.1
        $sold = $this->stock($owner, ['gross_weight' => '5', 'purity_id' => $this->purityId($shop, '21K'), 'name_en' => 'Wedding chain']);
        $this->actAs($owner);
        StockService::markSold($sold, 'invoice', '1', $owner->id);
        Tenancy::clear();

        // on hand: 10.00000 + 0.1 = 10.1 exactly (floats would give 10.100000000000001-style noise)
        $this->actingAs($owner, 'web')->get('/app/items')->assertInertia(fn ($p) => $p
            ->where('totals.count', 2)->where('totals.net_weight.grams', '10.1')
            // fine: 10 × 0.9166666667 = 9.16667 ; 0.1 × 0.9166666667 = 0.09167 → 9.25834
            ->where('totals.fine_weight.grams', '9.25834')
            ->has('items.data', 2)->where('can.manage', true)->where('nextTag', '000004'));
        $this->actingAs($owner, 'web')->get('/app/items?status=sold')->assertInertia(fn ($p) => $p->has('items.data', 1)->where('totals.count', 1));
        $this->actingAs($owner, 'web')->get('/app/items?status=all')->assertInertia(fn ($p) => $p->has('items.data', 3));
        $this->actingAs($owner, 'web')->get('/app/items?status=all&purity='.$this->purityId($shop, '21K'))->assertInertia(fn ($p) => $p->has('items.data', 1));
        $this->actingAs($owner, 'web')->get('/app/items?status=all&q=wedding')->assertInertia(fn ($p) => $p->has('items.data', 1));
        $this->actingAs($owner, 'web')->get('/app/items?status=all&q=000002')->assertInertia(fn ($p) => $p->has('items.data', 1));
        $this->actingAs($owner, 'web')->get('/app/items?status=all&q=%25')->assertInertia(fn ($p) => $p->has('items.data', 0));   // a literal %, not a wildcard
    }

    public function test_the_item_page_has_history_a_pending_adjustment_a_pending_transfer_and_an_estimate(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $branch = $this->createBranch($shop);
        $staff = $this->createStaff($shop, ['inventory.view', 'inventory.adjust', 'inventory.approve_adjust']);
        $this->rate($owner, $this->purityId($shop, '22K'));
        $item = $this->stock($owner, ['making_type' => 'percent_of_gold', 'making_value' => '10']);

        $this->actAs($staff);
        StockService::requestAdjustment($item, ['gross_weight' => '12'], 'পুনঃওজন', $staff->id);
        Tenancy::clear();

        $this->actingAs($staff, 'web')->get("/app/items/{$item->id}")->assertOk()->assertInertia(fn ($p) => $p
            ->component('App/Items/Show')->where('item.tag_no', '000001')->where('item.net.grams', '11.664')->where('item.net.text_en', '1 bhori')
            ->where('item.fine.grams', '10.692')->has('movements', 1)->where('movements.0.type', 'received')
            ->where('adjustment.proposed.gross.grams', '12')->where('adjustment.can_decide', false)->where('adjustment.self', true)
            // 11.664 g at 118000/bhori = 118000 ; making 10% = 11800 ; no VAT configured → 129800
            ->where('estimate.breakdown.grand_total', '129800')->where('estimate.rate.per_bhori', '118000.00')->where('estimate.reason', null));

        $this->actingAs($owner, 'web')->get("/app/items/{$item->id}")->assertInertia(fn ($p) => $p->where('adjustment.can_decide', true)->where('can.seeCost', true));
    }

    public function test_the_estimate_is_the_librarys_answer_and_is_null_without_a_rate_never_a_guess(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $p22 = $this->purityId($shop, '22K');
        $body = fn (array $o = []) => $o + ['purity_id' => $p22, 'gross' => ['mode' => 'traditional', 'bhori' => '1'], 'making' => ['type' => 'fixed', 'value' => '1000'], 'stone_charge' => '500'];

        // no approved rate: weights yes, price never
        $this->actingAs($owner, 'web')->postJson('/app/items/estimate', $body())->assertOk()
            ->assertJsonPath('estimate.breakdown', null)->assertJsonPath('estimate.reason', 'no_rate')
            ->assertJsonPath('estimate.weights.net.grams', '11.664')->assertJsonPath('estimate.weights.fine.grams', '10.692');

        $this->rate($owner, $p22, '118000');
        // 118000 + making 1000 + stone 500 = 119500, no VAT configured
        $this->actingAs($owner, 'web')->postJson('/app/items/estimate', $body())->assertOk()
            ->assertJsonPath('estimate.breakdown.grand_total', '119500')->assertJsonPath('estimate.reason', null)->assertJsonPath('estimate.rate.per_bhori', '118000.00');

        // an unusable form answers with a reason, not an error page
        $this->actingAs($owner, 'web')->postJson('/app/items/estimate', $body(['gross' => ['mode' => 'gram', 'gram' => '']]))->assertOk()->assertJsonPath('estimate.reason', 'invalid');
        $this->actingAs($owner, 'web')->postJson('/app/items/estimate', $body(['purity_id' => $this->purityId($shop, 'TRAD')]))->assertOk()->assertJsonPath('estimate.reason', 'purity_not_configured');

        // VAT configured without a base is refused, not guessed
        $shop->update(['settings' => ['pricing' => ['vat_rate' => '5']]]);
        Tenancy::forgetShopCache();
        $this->actingAs($owner, 'web')->postJson('/app/items/estimate', $body())->assertJsonPath('estimate.reason', 'tax_not_configured');
    }

    public function test_a_branch_override_rate_prices_that_branchs_stock(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $branch = $this->createBranch($shop);
        $p22 = $this->purityId($shop, '22K');
        $this->actingAs($owner, 'web')->post('/app/rates', ['rates' => [$p22 => '118000'], 'source' => 'manual', 'effective_at' => now()->subHours(2)->toDateTimeString()]);
        $this->actingAs($owner, 'web')->post('/app/rates', ['rates' => [$p22 => '119000'], 'source' => 'manual', 'branch_id' => $branch->id, 'effective_at' => now()->subHour()->toDateTimeString()]);
        $main = $this->stock($owner);
        $atBranch = $this->stock($owner, [], $branch);

        $this->actingAs($owner, 'web')->postJson('/app/items/estimate', ['item_id' => $main->id])->assertJsonPath('estimate.breakdown.grand_total', '118000');
        $this->actingAs($owner, 'web')->postJson('/app/items/estimate', ['item_id' => $atBranch->id])->assertJsonPath('estimate.breakdown.grand_total', '119000');
    }

    public function test_transfers_over_http_and_the_transfers_page(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $branch = $this->createBranch($shop);
        $sender = $this->createStaff($shop, ['inventory.view', 'inventory.transfer']);
        $receiver = $this->createStaff($branch, ['inventory.view', 'inventory.transfer']);
        $item = $this->stock($owner);

        $this->actingAs($sender, 'web')->post('/app/transfers', ['item_id' => $item->id, 'to_shop_id' => $branch->id, 'note' => 'বিক্রির জন্য'])->assertSessionHasNoErrors();
        $t = StockTransfer::firstOrFail();

        $this->actingAs($sender, 'web')->get('/app/transfers')->assertInertia(fn ($p) => $p->has('outgoing', 1)->has('incoming', 0)->where('outgoing.0.item.tag_no', '000001')->where('outgoing.0.to', $branch->name));
        $this->actingAs($receiver, 'web')->get('/app/transfers')->assertInertia(fn ($p) => $p->has('incoming', 1)->has('outgoing', 0));

        $this->actingAs($sender, 'web')->post("/app/transfers/{$t->id}/accept")->assertSessionHasErrors('transfer');   // origin cannot accept
        $this->actingAs($receiver, 'web')->post("/app/transfers/{$t->id}/accept")->assertSessionHasNoErrors();
        $this->assertSame($branch->id, Item::withoutGlobalScopes()->find($item->id)->shop_id);
        $this->actingAs($receiver, 'web')->get('/app/transfers')->assertInertia(fn ($p) => $p->has('incoming', 0)->has('recent', 1));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'inventory.transfer.accept')->where('shop_id', $branch->id)->count());
    }

    public function test_an_owner_acting_as_the_destination_branch_can_accept(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $branch = $this->createBranch($shop);
        $item = $this->stock($owner);
        $this->actingAs($owner, 'web')->post('/app/transfers', ['item_id' => $item->id, 'to_shop_id' => $branch->id])->assertSessionHasNoErrors();
        $t = StockTransfer::firstOrFail();

        $this->actingAs($owner, 'web')->post("/app/transfers/{$t->id}/accept")->assertSessionHasErrors('transfer');   // still acting as the origin
        $this->actingAs($owner, 'web')->withSession(['active_branch_id' => $branch->id])->post("/app/transfers/{$t->id}/accept")->assertSessionHasNoErrors();
        $this->assertSame('accepted', $t->fresh()->status);
    }

    public function test_adjustment_endpoints_enforce_maker_checker(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $maker = $this->createStaff($shop, ['inventory.view', 'inventory.adjust', 'inventory.approve_adjust']);
        $item = $this->stock($owner);
        $post = ['gross' => ['mode' => 'gram', 'gram' => '12'], 'stone' => ['mode' => 'gram', 'gram' => '0.5'], 'reason' => 'ওজন ভুল'];

        $this->actingAs($maker, 'web')->post("/app/items/{$item->id}/adjustments", $post)->assertSessionHasNoErrors();
        $adj = StockAdjustment::firstOrFail();
        $this->actingAs($maker, 'web')->post("/app/items/{$item->id}/adjustments/{$adj->id}/approve")->assertSessionHasErrors('adjustment');
        $this->assertSame('11.66400', $item->fresh()->gross_weight);
        $this->actingAs($owner, 'web')->post("/app/items/".($item->id + 99)."/adjustments/{$adj->id}/approve")->assertNotFound();   // wrong item in the URL
        $this->actingAs($owner, 'web')->post("/app/items/{$item->id}/adjustments/{$adj->id}/approve", ['note' => 'ok'])->assertSessionHasNoErrors();

        $f = $item->fresh();
        $this->assertSame(['12.00000', '0.50000', '11.50000'], [$f->gross_weight, $f->stone_weight, $f->net_weight]);
        $this->actingAs($maker, 'web')->post("/app/items/{$item->id}/adjustments", ['reason' => 'x'])->assertSessionHasErrors('gross');
    }

    public function test_labels_are_validated_audited_and_limited_to_this_branchs_shelf(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $a = $this->stock($owner, ['barcode' => 'LBL-1', 'design_no' => 'D9']);
        $b = $this->stock($owner);
        [$shopB, $ownerB] = $this->inventoryBusiness();
        $other = $this->stock($ownerB);

        $this->actingAs($owner, 'web')->get("/app/items/labels?ids[]={$a->id}")->assertOk()->assertInertia(fn ($p) => $p->component('App/Items/Labels')->where('preselected', [$a->id])->has('items.data', 2));

        $res = $this->actingAs($owner, 'web')->postJson('/app/items/labels/print', ['ids' => [$a->id, $b->id]])->assertOk();
        $res->assertJsonPath('labels.0.barcode', 'LBL-1')->assertJsonPath('labels.0.net', '11.664')->assertJsonPath('labels.0.purity', '22K');
        $log = DB::table('audit_logs')->where('action', 'inventory.labels.print')->get();
        $this->assertCount(1, $log);
        $this->assertSame(0, (int) $log[0]->sensitive);

        $this->actingAs($owner, 'web')->postJson('/app/items/labels/print', ['ids' => [$a->id, $other->id]])->assertStatus(422);   // another business's tag
        $this->actingAs($owner, 'web')->postJson('/app/items/labels/print', ['ids' => []])->assertStatus(422);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'inventory.labels.print')->count());
    }

    public function test_audit_rows_have_the_right_names_and_sensitivity(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $branch = $this->createBranch($shop);
        $item = $this->stock($owner);
        $this->actAs($owner);
        StockService::update($item, ['name_bn' => 'x']);
        $adj = StockService::requestAdjustment($item, ['gross_weight' => '12'], 'r', $owner->id);
        StockService::rejectAdjustment($adj, $owner);
        $t = StockService::requestTransfer($item, $branch->id, null, $owner->id);
        StockService::cancelTransfer($t, null, $owner->id);
        StockService::reserve($item, null, $owner->id);
        StockService::release($item, null, $owner->id);
        StockService::writeOff($item, 'lost', $owner->id);

        $rows = DB::table('audit_logs')->pluck('sensitive', 'action')->all();
        $expected = [
            'inventory.item.receive' => 1, 'inventory.item.update' => 0, 'inventory.adjustment.request' => 1, 'inventory.adjustment.reject' => 1,
            'inventory.transfer.request' => 1, 'inventory.transfer.cancel' => 1, 'inventory.item.reserve' => 1, 'inventory.item.release' => 1, 'inventory.item.write_off' => 1,
        ];
        foreach ($expected as $action => $sensitive) {
            $this->assertArrayHasKey($action, $rows, $action);
            $this->assertSame($sensitive, (int) $rows[$action], $action);
        }
        $this->assertSame(count($expected), DB::table('audit_logs')->where('action', 'like', 'inventory.%')->count(), 'exactly one audit row per action');
        // plus one sensitive ledger.post per stock journal (receive and write-off; docs/jewellery/10_STOCK_LEDGER.md)
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'ledger.post')->where('sensitive', 1)->count());
        $this->assertSame(count($expected) + 2, DB::table('audit_logs')->count());
    }
}
