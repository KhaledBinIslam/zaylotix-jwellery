<?php

namespace Tests\Feature\Ornaments;

use App\Models\OrnamentMovement;
use App\Models\OrnamentProduct;
use App\Models\OrnamentStock;
use App\Support\Dashboard\OrnamentWidgets;
use App\Support\Ornaments\OrnamentService;
use App\Support\Reports\ReportScope;
use App\Support\Reports\SalesReport;
use App\Support\Reports\StockReport;
use App\Support\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

/** Screens and endpoints: feature gate, permissions, isolation both ways, immutability triggers, reports and dashboard. */
class OrnamentHttpTest extends OrnamentTestCase
{
    private function as($user = null)
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        Tenancy::clear();

        return $this->actingAs($user ?? $this->owner, 'web');
    }

    public function test_the_list_page_shows_this_branch_totals_exactly(): void
    {
        [$a, $b] = $this->twoProducts();
        $this->as()->get('/app/ornaments')->assertOk()->assertInertia(fn (Assert $p) => $p->component('App/Ornaments/Index')
            ->where('totals.products', 2)->where('totals.pieces', '17')
            ->where('totals.value_cost', '6840.70')                         // 6,000.00 + 840.70
            ->where('totals.value_sale', '17453.50')                        // 10 × 1,500.00 + 7 × 350.50
            ->has('products.data', 2));
        $this->as()->get('/app/ornaments?q=JHM-1')->assertInertia(fn (Assert $p) => $p->has('products.data', 1)->where('products.data.0.code', 'JHM-1'));
        $this->as()->get('/app/ornaments?category=চোকার')->assertInertia(fn (Assert $p) => $p->has('products.data', 1)->where('products.data.0.code', 'CHK-1'));
        $this->actAs($this->owner);
        OrnamentService::updateProduct($b, ['low_stock_level' => '7'], $this->owner);
        $this->as()->get('/app/ornaments?low=1')->assertInertia(fn (Assert $p) => $p->has('products.data', 1)->where('products.data.0.low', true)->where('totals.low', 1));
        $this->as()->get("/app/ornaments/{$a->id}")->assertOk()->assertInertia(fn (Assert $p) => $p->component('App/Ornaments/Show')->where('product.quantity', 10)->has('movements.data', 1));
        $this->as()->getJson('/app/ornaments/lookup?q=CHK-1')->assertOk()->assertJsonPath('exact', true)->assertJsonPath('products.0.quantity', 10)->assertJsonPath('products.0.sale_price', '1500.00');
    }

    public function test_create_receive_adjust_over_http(): void
    {
        $this->as()->post('/app/ornaments', ['name_bn' => 'টিকলি', 'code' => 'TK-1', 'sale_price' => '450', 'cost_price' => '200'])->assertRedirect();
        $p = OrnamentProduct::withoutGlobalScopes()->where('code', 'TK-1')->firstOrFail();
        $uuid = $this->uuid();
        foreach ([1, 2] as $_) {   // a double submit adds once
            $this->as()->post("/app/ornaments/{$p->id}/receive", ['client_uuid' => $uuid, 'quantity' => '12', 'unit_cost' => '200', 'source' => 'opening'])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertSame(12, $this->qtyAt($p));
        $this->as()->post("/app/ornaments/{$p->id}/adjust", ['client_uuid' => $this->uuid(), 'quantity_delta' => '-2', 'reason' => 'ভাঙা'])->assertSessionHasNoErrors();
        $this->assertSame(10, $this->qtyAt($p));
        $this->as()->post("/app/ornaments/{$p->id}/adjust", ['client_uuid' => $this->uuid(), 'quantity_delta' => '-20', 'reason' => 'x'])->assertSessionHasErrors('quantity_delta');
        $this->as()->get("/app/ornaments/labels?ids[]={$p->id}&copies=2")->assertOk()->assertInertia(fn (Assert $x) => $x->component('App/Ornaments/Labels')->where('labels.0.code', 'TK-1')->where('copies', 2));
    }

    public function test_feature_off_is_invisible_and_refused(): void
    {
        [$a] = $this->twoProducts();
        $this->disableOrnaments($this->shop);
        foreach (['/app/ornaments', "/app/ornaments/{$a->id}", '/app/ornaments/lookup?q=x', "/app/ornaments/labels?ids[]={$a->id}"] as $url) {
            $this->as()->get($url)->assertForbidden();
        }
        $this->as()->post('/app/ornaments', ['name_bn' => 'x', 'sale_price' => '1'])->assertForbidden();
        $this->as()->postJson('/app/pos/quote', ['ornaments' => [['product_id' => $a->id, 'quantity' => '1']]])->assertStatus(422)->assertJsonValidationErrors('ornaments');
        $this->as()->get('/app/pos')->assertInertia(fn (Assert $p) => $p->where('ornaments', false));
        $this->actAs($this->owner);
        $this->assertSame([], (new OrnamentWidgets)->widgets());
        try {
            OrnamentService::receive($a, ['client_uuid' => $this->uuid(), 'quantity' => '1', 'source' => 'opening'], $this->owner);
            $this->fail('service refuses too');
        } catch (ValidationException) {
        }
        Tenancy::clear();
        $this->assertSame(10, $this->qtyAt($a));
    }

    public function test_a_business_without_ornaments_has_no_report_sections(): void
    {
        $this->disableOrnaments($this->shop);
        $s = ReportScope::make($this->shop->id, null, [$this->shop->id], now()->subDays(5)->toDateString(), ReportScope::today());
        $this->assertNull(SalesReport::build($s)['ornaments']);
        $this->assertNull(StockReport::build($s)['ornaments']);
    }

    public function test_permissions(): void
    {
        [$a] = $this->twoProducts();
        $viewer = $this->createStaff($this->shop, ['inventory.view']);
        $this->as($viewer)->get('/app/ornaments')->assertOk()->assertInertia(fn (Assert $p) => $p->where('totals.value_cost', null)->where('products.data.0.cost_price', null)->where('can.manage', false));
        $this->as($viewer)->post('/app/ornaments', ['name_bn' => 'x', 'sale_price' => '1'])->assertForbidden();
        $this->as($viewer)->post("/app/ornaments/{$a->id}/receive", ['client_uuid' => $this->uuid(), 'quantity' => '1', 'source' => 'opening'])->assertForbidden();
        $this->as($viewer)->post("/app/ornaments/{$a->id}/adjust", ['client_uuid' => $this->uuid(), 'quantity_delta' => '-1', 'reason' => 'x'])->assertForbidden();
        $this->as($viewer)->getJson('/app/ornaments/lookup?q=CHK')->assertForbidden();
        $none = $this->createStaff($this->shop, ['customers.view']);
        $this->as($none)->get('/app/ornaments')->assertForbidden();
        // the service checks again, whatever the route says
        $this->actAs($viewer);
        try {
            OrnamentService::adjust($a, ['client_uuid' => $this->uuid(), 'quantity_delta' => '-1', 'reason' => 'x'], $viewer);
            $this->fail('needs inventory.adjust');
        } catch (ValidationException) {
        }
        Tenancy::clear();
        $this->assertSame(10, $this->qtyAt($a));
    }

    public function test_isolation_both_ways(): void
    {
        [$a] = $this->twoProducts();
        [$shop2, $owner2] = $this->salesBusiness();
        $this->enableOrnaments($shop2);
        $this->actAs($owner2);
        $b2 = OrnamentService::createProduct(['code' => 'CHK-1', 'name_bn' => 'অন্য দোকান', 'sale_price' => '999'], $owner2);
        OrnamentService::receive($b2, ['client_uuid' => $this->uuid(), 'quantity' => '3', 'unit_cost' => '100', 'source' => 'opening'], $owner2);
        Tenancy::clear();

        $this->as($owner2)->get("/app/ornaments/{$a->id}")->assertNotFound();
        $this->as()->get("/app/ornaments/{$b2->id}")->assertNotFound();
        $this->as($owner2)->get('/app/ornaments')->assertInertia(fn (Assert $p) => $p->where('totals.products', 1)->where('totals.pieces', '3'));
        $this->as()->get('/app/ornaments')->assertInertia(fn (Assert $p) => $p->where('totals.products', 2)->where('totals.pieces', '17'));
        $this->as($owner2)->postJson('/app/pos/quote', ['ornaments' => [['product_id' => $a->id, 'quantity' => '1']]])->assertStatus(422);
        $this->as($owner2)->post("/app/ornaments/{$a->id}/receive", ['client_uuid' => $this->uuid(), 'quantity' => '1', 'source' => 'opening'])->assertNotFound();
        $this->as()->getJson('/app/ornaments/lookup?q=CHK-1')->assertJsonPath('products.0.id', $a->id)->assertJsonCount(1, 'products');
        $this->assertSame(10, $this->qtyAt($a));
        $this->assertSame(3, OrnamentService::quantityAt($b2->id, $shop2->id));
    }

    public function test_pos_issue_and_invoice_pages_over_http(): void
    {
        [$a, $b] = $this->twoProducts();
        $this->as()->get('/app/pos')->assertInertia(fn (Assert $p) => $p->where('ornaments', true));
        $this->as()->postJson('/app/pos/quote', ['ornaments' => [['product_id' => $a->id, 'quantity' => '2']]])->assertOk()->assertJsonPath('totals.grand_total', '3000.00')
            ->assertJsonPath('ornament_lines.0.subtotal', '3000.00');
        $res = $this->as()->postJson('/app/pos/issue', ['client_uuid' => $this->uuid(), 'ornaments' => [['product_id' => $a->id, 'quantity' => '2'], ['product_id' => $b->id, 'quantity' => '1']],
            'payments' => $this->cash('3350.50'), 'expected_total' => '3350.50'])->assertOk();
        $id = $res->json('id');
        $this->as()->get("/app/invoices/{$id}")->assertInertia(fn (Assert $p) => $p->has('invoice.ornament_lines', 2)->where('invoice.ornament_lines.0.code', 'CHK-1')
            ->where('invoice.ornament_lines.1.line_total', '350.50')->missing('invoice.ornament_lines.0.cost_total'));
        foreach (['a4', '80', '58'] as $paper) {
            $this->as()->get("/app/invoices/{$id}/print?paper={$paper}")->assertOk()->assertInertia(fn (Assert $p) => $p->has('invoice.ornament_lines', 2));
        }
    }

    public function test_reports_and_dashboard_include_ornaments_and_reconcile(): void
    {
        $branch = $this->createBranch($this->shop);
        $this->enableOrnaments($branch);
        [$a, $b] = $this->twoProducts();
        $this->actAs($this->owner);
        OrnamentService::transfer($a, $branch->id, '4', $this->uuid(), $this->owner);
        $this->issue(['ornaments' => [['product_id' => $a->id, 'quantity' => '3', 'discount' => '100'], ['product_id' => $b->id, 'quantity' => '2']], 'payments' => $this->cash('5101')]);

        $all = ReportScope::make($this->shop->id, null, [$this->shop->id, $branch->id], now()->subDays(2)->toDateString(), ReportScope::today());
        $sales = SalesReport::build($all)['ornaments'];
        $this->assertSame(['lines' => 2, 'quantity' => '5', 'subtotal' => '5201.00', 'line_discount' => '100.00', 'tax' => '0.00', 'line_total' => '5101.00', 'cost' => '2040.20', 'margin' => '3060.80'], $sales['totals']);
        $stock = StockReport::build($all, ReportScope::today())['ornaments'];
        $this->assertSame('12', $stock['totals']['pieces']);                  // চোকার 3 here + 4 at the branch, ঝুমকা 5
        $this->assertTrue($stock['reconciliation']['matches'], json_encode($stock['reconciliation']));
        $this->assertSame('4800.50', $stock['reconciliation']['ledger_value']); // 6,840.70 − 2,040.20
        $one = ReportScope::make($this->shop->id, $branch->id, [$branch->id], now()->subDays(2)->toDateString(), ReportScope::today());
        $this->assertNull(StockReport::build($one, ReportScope::today())['ornaments']['reconciliation']);
        $this->assertSame('4', StockReport::build($one, ReportScope::today())['ornaments']['totals']['pieces']);

        $this->actAs($this->owner);
        $tiles = collect((new OrnamentWidgets)->widgets())->keyBy('key');
        $this->assertSame('12', $tiles['ornaments.pieces']['value']);
        $this->assertSame('4800.50', $tiles['ornaments.cost']['value']);
        $this->assertSame('12252.50', $tiles['ornaments.value']['value']);    // 7 × 1,500.00 + 5 × 350.50
        Tenancy::clear();
    }

    public function test_immutability_triggers_and_check_constraints(): void
    {
        [$a] = $this->twoProducts();
        $m = OrnamentMovement::withoutGlobalScopes()->firstOrFail();
        $this->issue(['ornaments' => [['product_id' => $a->id, 'quantity' => '1']], 'payments' => $this->cash('1500')]);
        foreach ([
            fn () => DB::table('ornament_movements')->where('id', $m->id)->update(['qty_delta' => 99]),
            fn () => DB::table('ornament_movements')->where('id', $m->id)->delete(),
            fn () => DB::table('invoice_ornament_lines')->update(['quantity' => 99]),
            fn () => DB::table('invoice_ornament_lines')->delete(),
            fn () => DB::table('ornament_stocks')->where('product_id', $a->id)->update(['quantity' => -1]),
            fn () => DB::table('ornament_stocks')->where('product_id', $a->id)->update(['value' => '-0.01']),
        ] as $i => $attempt) {
            try {
                $attempt();
                $this->fail("attempt {$i} must be refused by the database");
            } catch (QueryException) {
            }
        }
        $this->assertSame(9, $this->qtyAt($a));
        $this->expectException(\LogicException::class);
        OrnamentStock::withoutGlobalScopes()->where('product_id', $a->id)->first()->update(['quantity' => 500]);
    }

    public function test_integrity_verifier_knows_the_new_triggers(): void
    {
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('zaylotix:integrity:verify'), \Illuminate\Support\Facades\Artisan::output());
        DB::unprepared('DROP TRIGGER ornament_movements_no_delete');
        $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call('zaylotix:integrity:verify'));
    }
}
