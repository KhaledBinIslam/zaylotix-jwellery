<?php

namespace Tests\Feature\Karigar;

use App\Models\GoldIssue;
use App\Models\Party;
use App\Models\WorkOrder;
use App\Support\Tenancy;
use Illuminate\Support\Str;

class KarigarHttpTest extends KarigarTestCase
{
    private function web($user)
    {
        Tenancy::clear();
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    public function test_owner_runs_a_whole_order_through_http(): void
    {
        $this->web($this->owner)->post('/app/karigars', ['name' => 'Rahim Karigar', 'phone' => '01812345678'])->assertRedirect()->assertSessionHasNoErrors();
        $k = Party::withoutGlobalScopes()->where('name', 'Rahim Karigar')->firstOrFail();
        $this->assertTrue($k->is_karigar);
        $this->assertFalse($k->is_customer);
        $this->web($this->owner)->put("/app/karigars/{$k->id}", ['name' => 'Rahim', 'phone' => '01812345678', 'is_active' => true])->assertRedirect()->assertSessionHasNoErrors();

        $this->web($this->owner)->get('/app/work-orders/create')->assertOk()->assertInertia(fn ($p) => $p->component('App/WorkOrders/Create')->where('defaultWastagePercent', null));
        $this->web($this->owner)->post('/app/work-orders', [
            'client_uuid' => (string) Str::uuid(), 'party_id' => $k->id, 'description' => 'Ring', 'order_date' => '2026-05-01',
            'wage_type' => 'per_gram', 'wage_value' => '100', 'allowed_wastage_percent' => '2',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $o = WorkOrder::withoutGlobalScopes()->firstOrFail();

        $this->web($this->owner)->post("/app/work-orders/{$o->id}/issue", ['client_uuid' => 'i1', 'date' => '2026-05-02', 'purity_id' => $this->purityId($this->shop, '24K'), 'weight' => ['mode' => 'gram', 'gram' => '50']])->assertSessionHasNoErrors();
        $this->web($this->owner)->post("/app/work-orders/{$o->id}/receive", ['client_uuid' => 'r1', 'date' => '2026-05-20', 'lines' => [
            ['kind' => 'finished', 'purity_id' => $this->purityId($this->shop, '24K'), 'gross' => ['mode' => 'gram', 'gram' => '49.5'], 'to_stock' => true, 'category_id' => $this->categoryId($this->shop), 'name_bn' => 'আংটি'],
        ]])->assertSessionHasNoErrors();
        $this->web($this->owner)->get("/app/work-orders/{$o->id}")->assertOk()->assertInertia(fn ($p) => $p->component('App/WorkOrders/Show')
            ->where('position.remaining_fine.grams', '0.5')
            ->where('position.wastage_percent', '1.0000')
            ->where('position.wage_due', '4950.00')
            ->where('karigarGold.0.fine.grams', '0.5'));
        $this->web($this->owner)->post("/app/work-orders/{$o->id}/complete", ['date' => '2026-05-21'])->assertSessionHasNoErrors();
        $this->web($this->owner)->post("/app/work-orders/{$o->id}/pay", ['client_uuid' => 'p1', 'date' => '2026-05-22', 'amount' => '4950', 'method' => 'cash'])->assertSessionHasNoErrors();
        $this->assertSame(WorkOrder::COMPLETED, $o->fresh()->status);

        $this->web($this->owner)->get('/app/work-orders')->assertOk()->assertInertia(fn ($p) => $p->component('App/WorkOrders/Index')->where('orders.data.0.wage_due', '0.00'));
        $this->web($this->owner)->get('/app/karigars')->assertOk()->assertInertia(fn ($p) => $p->component('App/Karigars/Index')->where('karigars.data.1.name', 'Rahim')->where('karigars.data.1.wage_owed', '0.00')->where('karigars.data.1.gold', []));
        $this->web($this->owner)->get("/app/karigars/{$k->id}")->assertOk()->assertInertia(fn ($p) => $p->component('App/Karigars/Show')->where('gold', [])->where('wageOwed', '0.00'));
        $this->web($this->owner)->get("/app/work-orders/{$o->id}/print")->assertOk()->assertInertia(fn ($p) => $p->component('App/WorkOrders/Print'));
    }

    public function test_feature_is_required(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $this->web($owner)->get('/app/work-orders')->assertForbidden();
        $this->web($owner)->get('/app/karigars')->assertForbidden();
        $this->grantFeature($shop, 'karigar');
        $this->web($owner)->get('/app/work-orders')->assertOk();
    }

    public function test_permissions(): void
    {
        $o = $this->order();
        $viewer = $this->createStaff($this->shop, ['karigar.view']);
        $this->web($viewer)->get("/app/work-orders/{$o->id}")->assertOk();
        $this->web($viewer)->get("/app/karigars/{$this->karigar->id}")->assertOk();
        $this->web($viewer)->get('/app/work-orders/create')->assertForbidden();
        $this->web($viewer)->post('/app/karigars', ['name' => 'x'])->assertForbidden();
        $this->web($viewer)->post("/app/work-orders/{$o->id}/issue", [])->assertForbidden();
        $this->web($viewer)->post("/app/work-orders/{$o->id}/pay", [])->assertForbidden();

        $clerk = $this->createStaff($this->shop, ['karigar.view', 'karigar.manage']);
        $this->web($clerk)->post("/app/work-orders/{$o->id}/issue", ['client_uuid' => 'c1', 'date' => '2026-05-02', 'purity_id' => $this->purityId($this->shop, '24K'), 'weight' => '1'])->assertForbidden();
        $this->web($clerk)->post("/app/work-orders/{$o->id}/receive", [])->assertForbidden();
        $this->web($clerk)->get('/app/work-orders/create')->assertOk();

        $gold = $this->createStaff($this->shop, ['karigar.view', 'karigar.gold']);
        $this->web($gold)->post("/app/work-orders/{$o->id}/issue", ['client_uuid' => 'g1', 'date' => '2026-05-02', 'purity_id' => $this->purityId($this->shop, '24K'), 'weight' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(1, GoldIssue::withoutGlobalScopes()->count());

        $nobody = $this->createStaff($this->shop, []);
        $this->web($nobody)->get('/app/work-orders')->assertForbidden();
        $this->web($nobody)->get('/app/karigars')->assertForbidden();
    }

    public function test_another_business_gets_404_both_ways(): void
    {
        $mine = $this->order();
        [$other, $otherOwner] = $this->business();
        $theirK = $this->makeKarigar($other);
        $theirs = $this->order([], $otherOwner, $other, $theirK);
        Tenancy::clear();

        foreach (['', '/print'] as $suffix) {
            $this->web($this->owner)->get("/app/work-orders/{$theirs->id}{$suffix}")->assertNotFound();
            $this->web($otherOwner)->get("/app/work-orders/{$mine->id}{$suffix}")->assertNotFound();
        }
        $this->web($this->owner)->get("/app/karigars/{$theirK->id}")->assertNotFound();
        $this->web($otherOwner)->get("/app/karigars/{$this->karigar->id}")->assertNotFound();
        $this->web($this->owner)->put("/app/karigars/{$theirK->id}", ['name' => 'x'])->assertNotFound();
        $this->web($this->owner)->post("/app/work-orders/{$theirs->id}/issue", ['client_uuid' => 'z', 'date' => '2026-05-02', 'purity_id' => 1, 'weight' => '1'])->assertNotFound();
        $this->web($this->owner)->get('/app/karigars')->assertOk()->assertInertia(fn ($p) => $p->where('karigars.total', 1));
    }

    public function test_a_branch_user_sees_only_their_branch_orders(): void
    {
        $branch = $this->createBranch($this->shop);
        $this->grantFeature($branch, 'karigar');
        $mainOrder = $this->order();
        $staff = $this->createStaff($branch, ['karigar.view', 'karigar.manage']);
        $this->web($staff)->get("/app/work-orders/{$mainOrder->id}")->assertNotFound();
        $this->web($staff)->get('/app/work-orders')->assertOk()->assertInertia(fn ($p) => $p->where('orders.total', 0));
    }
}
