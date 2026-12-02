<?php

namespace Tests\Feature\Isolation;

use App\Models\ActivityLog;
use App\Models\GoldRate;
use App\Models\Purity;
use App\Support\Activity;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * A jewellery business must NEVER be able to read or change another business's data — by URL, by id guessing, by
 * submitting another business's ids, through a branch switch, or through a missing tenant context. Branches of the
 * SAME business share business-level data (rates, purities, audit trail) by design.
 *
 * This is the matrix every new module extends: add the module's model here as it is built.
 */
class BusinessIsolationTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    /** @return array{shop: \App\Models\Shop, owner: \App\Models\User, branch: \App\Models\Shop, p22: int, rate: GoldRate} */
    private function business(string $rate): array
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->seedPurities($shop);
        $branch = $this->createBranch($shop);
        $p22 = $this->purityId($shop, '22K');
        $this->actingAs($owner, 'web')->post('/app/rates', ['rates' => [$p22 => $rate], 'source' => 'manual', 'effective_at' => now()->subMinute()->toDateTimeString()])->assertSessionHasNoErrors();

        return ['shop' => $shop, 'owner' => $owner, 'branch' => $branch, 'p22' => $p22, 'rate' => GoldRate::withoutGlobalScopes()->where('purity_id', $p22)->firstOrFail()];
    }

    // ------------------------------------------------------------------ reading

    public function test_each_business_sees_only_its_own_rates_and_purities(): void
    {
        $a = $this->business('118000');
        $b = $this->business('999000');

        $this->actingAs($a['owner'], 'web')->get('/app/rates')->assertInertia(fn ($page) => $page
            ->has('purities', 6)
            ->where('purities.1.current.rate_per_bhori', '118000.00')
            ->has('history.data', 1)
            ->where('history.data.0.rate_per_bhori', '118000.00'));

        $this->actingAs($b['owner'], 'web')->get('/app/rates')->assertInertia(fn ($page) => $page
            ->where('purities.1.current.rate_per_bhori', '999000.00')
            ->has('history.data', 1));
    }

    public function test_the_same_code_in_two_businesses_resolves_to_each_businesss_own_purity(): void
    {
        $a = $this->business('118000');
        $b = $this->business('999000');

        $this->assertNotSame($a['p22'], $b['p22']);
        $this->actingAs($a['owner'], 'web')->postJson('/app/calculator/quote', ['purity_id' => $b['p22'], 'rate_per_bhori' => '1', 'gross' => ['mode' => 'gram', 'gram' => '1']])
            ->assertStatus(422);   // business B's purity id is simply not found for A
    }

    public function test_branches_of_one_business_share_its_rates_and_purities(): void
    {
        $a = $this->business('118000');
        $staffAtBranch = $this->createStaff($a['branch'], ['rates.view']);

        $this->actingAs($staffAtBranch, 'web')->get('/app/rates')->assertOk()->assertInertia(fn ($page) => $page
            ->has('purities', 6)
            ->where('purities.1.current.rate_per_bhori', '118000.00'));
    }

    public function test_the_audit_trail_is_business_wide_and_never_crosses_businesses(): void
    {
        $a = $this->business('118000');
        $b = $this->business('999000');
        Tenancy::set($b['shop']->id);
        Activity::log('secret.b', 'only business B should ever see this');
        Tenancy::clear();

        $this->actingAs($a['owner'], 'web')->get('/app/activity')->assertOk()->assertInertia(fn ($page) => $page
            ->where('logs.data', fn ($rows) => collect($rows)->every(fn ($r) => $r['action'] !== 'secret.b') && count($rows) >= 1));

        $this->actingAs($b['owner'], 'web')->get('/app/activity')->assertInertia(fn ($page) => $page
            ->where('logs.data', fn ($rows) => collect($rows)->contains(fn ($r) => $r['action'] === 'secret.b')));
    }

    // ------------------------------------------------------------------ writing by id (IDOR)

    public function test_another_businesss_rate_cannot_be_approved_or_rejected_by_id(): void
    {
        $a = $this->business('118000');
        $b = $this->business('999000');
        // make B's rate pending so a decision is "possible" — it must still be unreachable from A
        $pendingB = $this->createStaff($b['shop'], ['rates.view', 'rates.update']);
        $this->actingAs($pendingB, 'web')->post('/app/rates', ['rates' => [$b['p22'] => '1000000'], 'source' => 'manual']);
        $victim = GoldRate::withoutGlobalScopes()->where('shop_id', $b['shop']->id)->where('status', 'pending')->firstOrFail();

        $this->actingAs($a['owner'], 'web')->post("/app/rates/{$victim->id}/approve")->assertNotFound();
        $this->actingAs($a['owner'], 'web')->post("/app/rates/{$victim->id}/reject")->assertNotFound();

        $this->assertSame('pending', $victim->fresh()->status);
    }

    public function test_another_businesss_purity_cannot_be_edited_by_id(): void
    {
        $a = $this->business('118000');
        $b = $this->business('999000');

        $this->actingAs($a['owner'], 'web')->patch("/app/purities/{$b['p22']}", ['fineness' => '0.5'])->assertNotFound();

        $this->assertSame('0.9166666667', Purity::withoutGlobalScopes()->find($b['p22'])->fineness);
    }

    public function test_submitting_another_businesss_purity_id_in_a_rate_entry_is_refused(): void
    {
        $a = $this->business('118000');
        $b = $this->business('999000');
        $before = GoldRate::withoutGlobalScopes()->count();

        $this->actingAs($a['owner'], 'web')->post('/app/rates', ['rates' => [$b['p22'] => '1'], 'source' => 'manual'])->assertSessionHasErrors("rates.{$b['p22']}");

        $this->assertSame($before, GoldRate::withoutGlobalScopes()->count());
    }

    public function test_staff_of_one_business_cannot_touch_another_businesss_staff(): void
    {
        $a = $this->business('118000');
        $b = $this->business('999000');
        $victim = $this->createStaff($b['shop'], ['rates.view'], ['name' => 'B staff']);

        $this->actingAs($a['owner'], 'web')->put("/app/staff/{$victim->id}", ['name' => 'Taken', 'phone' => $victim->phone, 'permissions' => ['settings.manage']])->assertNotFound();
        $this->assertSame('B staff', $victim->fresh()->name);
    }

    // ------------------------------------------------------------------ branch switching

    public function test_an_owner_can_switch_between_their_own_branches_but_never_into_another_business(): void
    {
        $a = $this->business('118000');
        $b = $this->business('999000');

        $this->actingAs($a['owner'], 'web')->post("/app/branches/{$a['branch']->id}/switch")->assertRedirect();
        $this->actingAs($a['owner'], 'web')->post("/app/branches/{$b['shop']->id}/switch")->assertForbidden();
        $this->actingAs($a['owner'], 'web')->post("/app/branches/{$b['branch']->id}/switch")->assertForbidden();
    }

    public function test_a_forged_active_branch_in_the_session_cannot_escape_the_business(): void
    {
        $a = $this->business('118000');
        $b = $this->business('999000');

        // even if a session were tampered to point at another business's shop, Tenancy refuses to follow it
        $this->actingAs($a['owner'], 'web')->withSession(['active_branch_id' => $b['shop']->id])->get('/app/rates')
            ->assertOk()->assertInertia(fn ($page) => $page->where('purities.1.current.rate_per_bhori', '118000.00'));
    }

    public function test_staff_are_pinned_to_their_own_branch_and_cannot_switch(): void
    {
        $a = $this->business('118000');
        $staff = $this->createStaff($a['shop'], ['rates.view']);

        $this->actingAs($staff, 'web')->post("/app/branches/{$a['branch']->id}/switch")->assertForbidden();
    }

    // ------------------------------------------------------------------ fail closed

    public function test_without_a_tenant_nothing_is_visible_even_though_rows_exist(): void
    {
        $this->business('118000');
        $this->business('999000');
        Tenancy::clear();
        auth('web')->logout();

        $this->assertGreaterThan(0, GoldRate::withoutGlobalScopes()->count());
        $this->assertSame(0, GoldRate::count(), 'GoldRate must be invisible without a tenant');
        $this->assertSame(0, Purity::count(), 'Purity must be invisible without a tenant');
        $this->assertSame(0, ActivityLog::count(), 'the audit log must be invisible without a tenant');
    }

    public function test_a_business_scoped_record_refuses_to_be_created_without_a_tenant(): void
    {
        Tenancy::clear();
        auth('web')->logout();

        $this->expectException(LogicException::class);
        Purity::create(['code' => 'X', 'label_bn' => 'x', 'label_en' => 'x', 'metal' => 'gold', 'is_active' => true]);
    }

    public function test_an_unauthenticated_visitor_reaches_nothing(): void
    {
        $this->business('118000');
        // business() signs the owner in (actingAs persists for the whole test) — drop that so we are a stranger
        $this->app['auth']->forgetGuards();

        foreach (['/app/home', '/app/rates', '/app/calculator', '/app/staff', '/app/activity', '/app/settings'] as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }
        $this->post('/app/rates', [])->assertRedirect(route('login'));
    }

    // ------------------------------------------------------------------ the platform admin guard is separate

    public function test_a_shop_user_can_never_reach_the_admin_console(): void
    {
        $a = $this->business('118000');

        foreach (['/admin/dashboard', '/admin/shops', '/admin/backups', '/admin/admins'] as $url) {
            $this->actingAs($a['owner'], 'web')->get($url)->assertRedirect();
        }
    }
}
