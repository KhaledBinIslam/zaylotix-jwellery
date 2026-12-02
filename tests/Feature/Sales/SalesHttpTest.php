<?php

namespace Tests\Feature\Sales;

use App\Models\Invoice;
use App\Models\Item;
use App\Support\Sales\InvoiceService;
use App\Support\Tenancy;
use Inertia\Testing\AssertableInertia as Assert;

/** The endpoints: permissions, JSON quote/issue (409 on a stale total), pages, print, and tenant isolation both ways. */
class SalesHttpTest extends SalesTestCase
{
    private function jpost(string $url, array $body, $as = null)
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        Tenancy::clear();

        return $this->actingAs($as ?? $this->owner, 'web')->postJson($url, $body);
    }

    private function page(string $url, $as = null)
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        Tenancy::clear();

        return $this->actingAs($as ?? $this->owner, 'web')->get($url);
    }

    public function test_quote_and_issue_over_http_with_a_stale_total_answered_409(): void
    {
        $a = $this->piece22();
        $this->jpost('/app/pos/quote', ['items' => [['item_id' => $a->id]], 'payments' => $this->cash('100000')])
            ->assertOk()->assertJsonPath('totals.grand_total', '119500.00')->assertJsonPath('totals.due_total', '19500.00')->assertJsonPath('lines.0.rate_per_bhori', '118000.00');

        $uuid = $this->uuid();
        $this->jpost('/app/pos/issue', ['client_uuid' => $uuid, 'items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500'), 'expected_total' => '1.00'])
            ->assertStatus(409)->assertJsonPath('stale', true)->assertJsonPath('quote.totals.grand_total', '119500.00');
        $this->assertSame(0, Invoice::withoutGlobalScopes()->count());

        $res = $this->jpost('/app/pos/issue', ['client_uuid' => $uuid, 'items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500'), 'expected_total' => '119500.00'])->assertOk();
        $id = $res->json('id');
        $this->jpost('/app/pos/issue', ['client_uuid' => $uuid, 'items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500'), 'expected_total' => '119500.00'])
            ->assertOk()->assertJsonPath('id', $id);
        $this->assertSame(1, Invoice::withoutGlobalScopes()->count());

        $this->jpost('/app/pos/issue', ['client_uuid' => $this->uuid(), 'items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500')])
            ->assertStatus(422)->assertJsonValidationErrors('items.0');
    }

    public function test_route_permissions(): void
    {
        $a = $this->piece22();
        $inv = $this->issue(['items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500')]);
        $none = $this->createStaff($this->shop, ['customers.view']);
        foreach (['/app/pos', '/app/invoices', "/app/invoices/{$inv->id}", "/app/invoices/{$inv->id}/print"] as $url) {
            $this->page($url, $none)->assertForbidden();
        }
        $this->jpost('/app/pos/quote', ['items' => [['item_id' => $a->id]]], $none)->assertForbidden();
        $this->jpost('/app/pos/issue', ['items' => [['item_id' => $a->id]]], $none)->assertForbidden();

        $viewer = $this->createStaff($this->shop, ['sales.view']);
        $this->page('/app/invoices', $viewer)->assertOk();
        $this->jpost("/app/invoices/{$inv->id}/cancel", ['reason' => 'x'], $viewer)->assertForbidden();
        $this->assertSame(Invoice::POSTED, $inv->fresh()->status);
    }

    public function test_pages_render_with_snapshot_props_and_cancel_works_over_http(): void
    {
        $this->shop->forceFill(['tin_no' => 'TIN 12-34', 'bin_no' => '000-BIN', 'trade_license_no' => 'TL/9', 'address' => 'Tanti Bazar, Dhaka'])->save();
        $a = $this->piece22(attrs: ['name_bn' => 'সোনার আংটি', 'cost_price' => '90000']);
        $party = $this->customer();
        $inv = $this->issue(['items' => [['item_id' => $a->id]], 'party_id' => $party->id, 'payments' => $this->cash('100000')]);

        $this->page('/app/pos')->assertOk()->assertInertia(fn (Assert $p) => $p->component('App/Pos/Index')
            ->where('can.discount', true)->where('rates.0.code', '24K')->has('methods', 7));
        $this->page('/app/invoices?status=posted')->assertOk()->assertInertia(fn (Assert $p) => $p->component('App/Invoices/Index')
            ->where('totals.count', 1)->where('totals.grand_total', '119500.00')->where('totals.due_total', '19500.00')->where('invoices.data.0.number', $inv->number));
        $this->page('/app/invoices?q=Rahima')->assertOk()->assertInertia(fn (Assert $p) => $p->where('totals.count', 1));
        $this->page('/app/invoices?q=nobody-at-all')->assertOk()->assertInertia(fn (Assert $p) => $p->where('totals.count', 0));
        $this->page("/app/invoices/{$inv->id}")->assertOk()->assertInertia(fn (Assert $p) => $p->component('App/Invoices/Show')
            ->where('invoice.lines.0.name', 'সোনার আংটি')->where('invoice.lines.0.net.grams', '11.664')->where('invoice.due_total', '19500.00')
            ->missing('invoice.lines.0.cost_price')->where('can.cancel', true));

        $this->jpost("/app/invoices/{$inv->id}/cancel", ['reason' => ''])->assertStatus(422);
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->owner, 'web')->post("/app/invoices/{$inv->id}/cancel", ['reason' => 'ভুল'])->assertRedirect("/app/invoices/{$inv->id}");
        $this->assertSame(Invoice::CANCELLED, $inv->fresh()->status);

        // the print shows the snapshot even after the live item changes (back in stock after the cancel, then renamed)
        $this->actAs($this->owner);
        \App\Support\Inventory\StockService::update(Item::find($a->id), ['name_bn' => 'নতুন নাম']);
        $this->page("/app/invoices/{$inv->id}/print?paper=80")->assertOk()->assertInertia(fn (Assert $p) => $p->component('App/Invoices/Print')
            ->where('paper', '80')->where('printLang', 'bn')->where('invoice.lines.0.name', 'সোনার আংটি')
            ->where('shopInfo.tin_no', 'TIN 12-34')->where('shopInfo.bin_no', '000-BIN')->where('shopInfo.trade_license_no', 'TL/9'));
    }

    public function test_lookup_finds_only_in_stock_pieces_of_the_acting_branch_and_customers_of_the_business(): void
    {
        $a = $this->piece22(attrs: ['tag_no' => 'R-1']);
        $branch = $this->createBranch($this->shop);
        $this->piece22(at: $branch, attrs: ['tag_no' => 'B-1']);
        $this->customer(['name' => 'Karim Mia', 'phone' => '01712345678']);
        [$other, $otherOwner] = $this->salesBusiness();
        $this->piece22($otherOwner, attrs: ['tag_no' => 'X-1']);

        $this->page('/app/pos/lookup?q=R-1')->assertOk()->assertJsonPath('exact', true)->assertJsonPath('items.0.id', $a->id);
        $this->page('/app/pos/lookup?q=B-1')->assertOk()->assertJsonCount(0, 'items');
        $this->page('/app/pos/lookup?q=X-1')->assertOk()->assertJsonCount(0, 'items');
        $this->page('/app/pos/lookup?customer=Karim')->assertOk()->assertJsonPath('customers.0.name', 'Karim Mia');
        $this->page('/app/pos/lookup?customer=Karim', $otherOwner)->assertOk()->assertJsonCount(0, 'customers');
    }

    public function test_tenant_isolation_both_ways_items_parties_and_invoices(): void
    {
        $a = $this->piece22();
        $party = $this->customer();
        $inv = $this->issue(['items' => [['item_id' => $a->id]], 'party_id' => $party->id, 'payments' => $this->cash('119500')]);

        [$other, $otherOwner] = $this->salesBusiness();
        $theirs = $this->piece22($otherOwner);
        $theirInv = $this->issue(['items' => [['item_id' => $theirs->id]], 'payments' => $this->cash('119500')], $otherOwner);
        $mine = $this->piece22();

        // their item / their customer cannot be used here, and mine not there
        $this->jpost('/app/pos/quote', ['items' => [['item_id' => $theirs->id]]])->assertStatus(422)->assertJsonValidationErrors('items.0');
        $this->jpost('/app/pos/issue', ['client_uuid' => $this->uuid(), 'items' => [['item_id' => $mine->id]], 'party_id' => $party->id, 'payments' => []], $otherOwner)
            ->assertStatus(422)->assertJsonValidationErrors('items.0');
        $theirs2 = $this->piece22($otherOwner);
        $this->jpost('/app/pos/issue', ['client_uuid' => $this->uuid(), 'items' => [['item_id' => $theirs2->id]], 'party_id' => $party->id, 'payments' => []], $otherOwner)
            ->assertStatus(422)->assertJsonValidationErrors('party_id');

        // invoices: 404 across businesses, both directions; a reused uuid in another business is a different invoice
        $this->page("/app/invoices/{$theirInv->id}")->assertNotFound();
        $this->page("/app/invoices/{$inv->id}", $otherOwner)->assertNotFound();
        $this->page("/app/invoices/{$theirInv->id}/print")->assertNotFound();
        $this->jpost("/app/invoices/{$theirInv->id}/cancel", ['reason' => 'x'])->assertNotFound();
        $this->page('/app/invoices')->assertInertia(fn (Assert $p) => $p->where('totals.count', 1)->where('invoices.data.0.id', $inv->id));

        $same = $this->issue(['client_uuid' => $inv->client_uuid, 'items' => [['item_id' => $theirs2->id]], 'payments' => $this->cash('119500')], $otherOwner);
        $this->assertNotSame($inv->id, $same->id);
    }

    public function test_branches_sell_only_their_own_stock_and_staff_see_only_their_branch(): void
    {
        $branch = $this->createBranch($this->shop);
        $mainPiece = $this->piece22();
        $branchPiece = $this->piece22(at: $branch);
        $this->approveRates($this->owner, $this->shop, ['22K' => '118000']);

        $branchStaff = $this->createStaff($branch, ['pos.sell', 'sales.view']);
        $this->jpost('/app/pos/quote', ['items' => [['item_id' => $mainPiece->id]]], $branchStaff)->assertStatus(422)->assertJsonValidationErrors('items.0');
        $res = $this->jpost('/app/pos/issue', ['client_uuid' => $this->uuid(), 'items' => [['item_id' => $branchPiece->id]], 'payments' => $this->cash('119500')], $branchStaff)->assertOk();
        $branchInv = Invoice::withoutGlobalScopes()->find($res->json('id'));
        $this->assertSame($branch->id, $branchInv->shop_id);
        $this->assertSame($this->shop->id, $branchInv->business_id);

        $mainInv = $this->issue(['items' => [['item_id' => $mainPiece->id]], 'payments' => $this->cash('119500')]);
        $this->page("/app/invoices/{$mainInv->id}", $branchStaff)->assertNotFound();
        $this->page("/app/invoices/{$branchInv->id}", $branchStaff)->assertOk();
        // the owner reads every branch of the business
        $this->page('/app/invoices')->assertInertia(fn (Assert $p) => $p->where('totals.count', 2));
    }

    public function test_journal_branch_is_the_issuing_branch(): void
    {
        $branch = $this->createBranch($this->shop);
        $p = $this->piece22(at: $branch);
        $inv = $this->issue(['items' => [['item_id' => $p->id]], 'payments' => $this->cash('119500')], at: $branch);
        $this->assertSame($branch->id, (int) \Illuminate\Support\Facades\DB::table('journals')->where('id', $inv->journal_id)->value('branch_id'));
        $this->assertSame(InvoiceService::DEFAULT_PREFIX.'-'.$branch->id.'-000001', $inv->number);
    }
}
