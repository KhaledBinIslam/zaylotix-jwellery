<?php

namespace Tests\Feature\OldGold;

use App\Models\OldGoldTransaction;
use App\Models\Party;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

/** Routes, route permissions, JSON endpoints, and tenant isolation in both directions. */
class OldGoldHttpTest extends OldGoldTestCase
{
    public function test_pages_and_endpoints_work_for_the_owner(): void
    {
        $p = $this->customer();
        $this->actingAs($this->owner, 'web')->get('/app/old-gold/create')->assertOk()->assertInertia(fn ($page) => $page->component('App/OldGold/Create')->where('deductionPercent', '5'));
        $this->actingAs($this->owner, 'web')->postJson('/app/old-gold/quote', ['lines' => [$this->lineA()]])->assertOk()->assertJsonPath('totals.total_value', '106400.00');

        $r = $this->actingAs($this->owner, 'web')->postJson('/app/old-gold', ['client_uuid' => $this->uuid(), 'party_id' => $p->id, 'lines' => [$this->lineA()],
            'payments' => [['method' => 'cash', 'amount' => '106400']], 'expected_total' => '106400.00'])->assertOk();
        $id = $r->json('id');
        $this->actingAs($this->owner, 'web')->postJson('/app/old-gold', ['client_uuid' => $this->uuid(), 'party_id' => $p->id, 'lines' => [$this->lineA()],
            'payments' => [['method' => 'cash', 'amount' => '106400']], 'expected_total' => '100000.00'])->assertStatus(409)->assertJsonPath('quote.totals.total_value', '106400.00');

        $this->actingAs($this->owner, 'web')->get('/app/old-gold')->assertOk()->assertInertia(fn ($page) => $page->component('App/OldGold/Index')->has('transactions.data', 1));
        $this->actingAs($this->owner, 'web')->get("/app/old-gold/{$id}")->assertOk()->assertInertia(fn ($page) => $page->where('can.cancel', true)->where('transaction.total_value', '106400.00'));
        $this->actingAs($this->owner, 'web')->get("/app/old-gold/{$id}/print?paper=80")->assertOk()->assertInertia(fn ($page) => $page->component('App/OldGold/Print')->where('paper', '80'));
        $this->actingAs($this->owner, 'web')->post("/app/old-gold/{$id}/cancel", ['reason' => 'ভুল'])->assertRedirect("/app/old-gold/{$id}");
        $this->assertSame('cancelled', DB::table('old_gold_transactions')->where('id', $id)->value('status'));
    }

    public function test_route_permissions(): void
    {
        $viewer = $this->createStaff($this->shop, ['oldgold.view']);
        $nobody = $this->createStaff($this->shop, ['pos.sell']);
        $this->actingAs($viewer, 'web')->get('/app/old-gold')->assertOk();
        $this->actingAs($viewer, 'web')->get('/app/old-gold/create')->assertForbidden();
        $this->actingAs($viewer, 'web')->postJson('/app/old-gold', [])->assertForbidden();
        $this->actingAs($viewer, 'web')->postJson('/app/old-gold/quote', [])->assertForbidden();
        $this->actingAs($nobody, 'web')->get('/app/old-gold')->assertForbidden();
        // the POS offers the old-gold section only to oldgold.manage
        $this->actingAs($nobody, 'web')->get('/app/pos')->assertOk()->assertInertia(fn ($page) => $page->where('oldGold', null));
        $this->actingAs($this->owner, 'web')->get('/app/pos')->assertOk()->assertInertia(fn ($page) => $page->has('oldGold.purities'));
    }

    public function test_pos_issue_with_old_gold_over_http(): void
    {
        $piece = $this->piece22();
        $p = $this->customer();
        $this->actingAs($this->owner, 'web')->postJson('/app/pos/quote', ['items' => [['item_id' => $piece->id]], 'old_gold' => ['lines' => [$this->lineA()]]])
            ->assertOk()->assertJsonPath('totals.due_total', '13100.00')->assertJsonPath('old_gold.totals.total_value', '106400.00');
        $this->actingAs($this->owner, 'web')->postJson('/app/pos/issue', ['client_uuid' => $this->uuid(), 'items' => [['item_id' => $piece->id]], 'party_id' => $p->id,
            'payments' => [['method' => 'cash', 'amount' => '13100']], 'old_gold' => ['lines' => [$this->lineA()]], 'expected_total' => '119500.00'])->assertOk();
        $this->assertSame(1, DB::table('old_gold_transactions')->where('type', 'exchange')->count());
    }

    private function fresh(): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        Tenancy::clear();
    }

    public function test_tenant_isolation_both_ways(): void
    {
        [$otherShop, $otherOwner] = $this->salesBusiness();
        $mine = $this->buy(['party_id' => $this->customer()->id, 'lines' => [$this->lineA()], 'payments' => $this->cash('106400')]);

        Tenancy::set($otherShop->id);
        $theirParty = Party::create(['name' => 'Other', 'phone' => '01811000222', 'is_customer' => true, 'is_active' => true]);
        Tenancy::clear();
        $theirs = $this->buy(['party_id' => $theirParty->id, 'lines' => [['purity_id' => $this->purityId($otherShop, '21K'), 'gross_weight' => '11.664']], 'payments' => $this->cash('112000')], $otherOwner);

        $this->fresh(); $this->actingAs($this->owner, 'web')->get("/app/old-gold/{$theirs->id}")->assertNotFound();
        $this->fresh(); $this->actingAs($otherOwner, 'web')->get("/app/old-gold/{$mine->id}")->assertNotFound();
        $this->fresh();
        $this->actingAs($this->owner, 'web')->post("/app/old-gold/{$theirs->id}/cancel", ['reason' => 'x'])->assertNotFound();
        $this->actingAs($this->owner, 'web')->get('/app/old-gold')->assertInertia(fn ($page) => $page->has('transactions.data', 1)->where('transactions.data.0.id', $mine->id));

        // another business's customer or purity is refused
        $this->actingAs($this->owner, 'web')->postJson('/app/old-gold', ['client_uuid' => $this->uuid(), 'party_id' => $theirParty->id, 'lines' => [$this->lineA()], 'payments' => [['method' => 'cash', 'amount' => '106400']]])
            ->assertStatus(422)->assertJsonValidationErrors('party_id');
        $this->actingAs($this->owner, 'web')->postJson('/app/old-gold/quote', ['lines' => [['purity_id' => $this->purityId($otherShop, '21K'), 'gross_weight' => '1']]])
            ->assertStatus(422)->assertJsonValidationErrors('lines.0.purity_id');
        $this->assertSame(2, OldGoldTransaction::withoutGlobalScopes()->count());
    }
}
