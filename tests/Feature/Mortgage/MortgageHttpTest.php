<?php

namespace Tests\Feature\Mortgage;

use App\Models\Mortgage;
use App\Support\Tenancy;
use Illuminate\Support\Str;

class MortgageHttpTest extends MortgageTestCase
{
    private function web($user)
    {
        Tenancy::clear();
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function payload(array $over = []): array
    {
        $in = $this->openInput($over);
        $in['items'][0]['gross'] = ['mode' => 'gram', 'gram' => '11.664'];

        return $in;
    }

    public function test_owner_opens_views_pays_and_prints_through_http(): void
    {
        $this->web($this->owner)->post('/app/mortgages', $this->payload())->assertRedirect();
        $m = Mortgage::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('10.69200', $m->items()->first()->fine_weight);

        $this->web($this->owner)->get('/app/mortgages')->assertOk()->assertInertia(fn ($p) => $p->component('App/Mortgages/Index')
            ->where('mortgages.data.0.principal_outstanding', '50000.00')
            ->where('mortgages.data.0.interest_due', '5033.33')
            ->where('mortgages.data.0.flag', 'overdue'));
        $this->web($this->owner)->get('/app/mortgages/create')->assertOk();
        $this->web($this->owner)->get("/app/mortgages/{$m->id}")->assertOk();
        $this->web($this->owner)->post("/app/mortgages/{$m->id}/pay", ['client_uuid' => (string) Str::uuid(), 'date' => '2026-01-31', 'amount' => '3000', 'method' => 'cash'])->assertRedirect();
        $this->web($this->owner)->get("/app/mortgages/{$m->id}/statement?as_of=2026-03-02")->assertOk()
            ->assertInertia(fn ($p) => $p->where('statement.total_payable_to_redeem', '48960.00'));
        $this->web($this->owner)->get("/app/mortgages/{$m->id}/print?doc=agreement")->assertOk();
    }

    public function test_feature_is_required(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $this->web($owner)->get('/app/mortgages')->assertForbidden();
        $this->grantFeature($shop, 'mortgage');
        $this->web($owner)->get('/app/mortgages')->assertOk();
    }

    public function test_permissions(): void
    {
        $m = $this->open();
        $viewer = $this->createStaff($this->shop, ['mortgage.view']);
        $this->web($viewer)->get("/app/mortgages/{$m->id}")->assertOk();
        $this->web($viewer)->get('/app/mortgages/create')->assertForbidden();
        $this->web($viewer)->post("/app/mortgages/{$m->id}/pay", ['date' => '2026-01-31', 'amount' => '1', 'method' => 'cash'])->assertForbidden();
        $this->web($viewer)->post("/app/mortgages/{$m->id}/redeem", [])->assertForbidden();

        $clerk = $this->createStaff($this->shop, ['mortgage.view', 'mortgage.manage']);
        $this->web($clerk)->post("/app/mortgages/{$m->id}/redeem", [])->assertForbidden();
        $this->web($clerk)->post("/app/mortgages/{$m->id}/cancel", ['reason' => 'x'])->assertForbidden();
        $this->web($clerk)->post("/app/mortgages/{$m->id}/pay", ['client_uuid' => 'c1', 'date' => '2026-01-31', 'amount' => '100', 'method' => 'cash'])->assertRedirect();

        $nobody = $this->createStaff($this->shop, []);
        $this->web($nobody)->get('/app/mortgages')->assertForbidden();
    }

    public function test_another_business_gets_404_both_ways(): void
    {
        $m = $this->open();
        [$other, $otherOwner] = $this->business();
        $this->actAs($otherOwner);
        $theirs = $this->open([], $otherOwner, $other);
        Tenancy::clear();

        foreach (['', '/statement', '/print'] as $suffix) {
            $this->web($otherOwner)->get("/app/mortgages/{$m->id}{$suffix}")->assertNotFound();
            $this->web($this->owner)->get("/app/mortgages/{$theirs->id}{$suffix}")->assertNotFound();
        }
        $this->web($otherOwner)->post("/app/mortgages/{$m->id}/pay", ['client_uuid' => 'x1', 'date' => '2026-01-31', 'amount' => '1', 'method' => 'cash'])->assertNotFound();
        $this->web($otherOwner)->get('/app/mortgages')->assertOk()->assertInertia(fn ($p) => $p->where('mortgages.total', 1));
    }

    protected function open(array $over = [], $by = null, $at = null): Mortgage
    {
        if ($at !== null) {
            $party = $this->customer($at);
            $this->actAs($by, $at);

            return \App\Support\Mortgage\MortgageService::open($this->openInput($over, $at, $party), $by);
        }

        return parent::open($over, $by, $at);
    }
}
