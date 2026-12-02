<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * The owner-to-staff permission layer. A shop owner adds staff accounts (up to the shop's staff_limit)
 * and decides which actions each may perform. Every permission is enforced SERVER-SIDE by the
 * `perm:<key>` route middleware — a staff member without a grant gets a real 403, not just a hidden button.
 * Staff & permission management itself is owner-only and can never be delegated.
 */
class StaffPermissionTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    private const STRONG = 'Tr1ckyGold#Pass';

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Cashier One',
            'phone' => '01900001111',
            'password' => self::STRONG,
            'permissions' => ['rates.view', 'pos.sell'],
        ], $overrides);
    }

    // ------------------------------------------------------------------ creating staff

    public function test_owner_can_create_staff_with_specific_permissions_and_it_is_audited(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        $this->actingAs($owner, 'web')->post('/app/staff', $this->payload())->assertRedirect()->assertSessionHasNoErrors();

        $staff = User::where('shop_id', $shop->id)->where('role', 'staff')->firstOrFail();
        $this->assertSame(['rates.view', 'pos.sell'], $staff->permissions);
        $this->assertTrue($staff->is_active);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'staff.create')->where('shop_id', $shop->id)->count());
    }

    public function test_a_weak_password_is_refused(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        foreach (['secret1', 'password', '1234', 'Cashier One 1'] as $weak) {
            $this->actingAs($owner, 'web')->post('/app/staff', $this->payload(['password' => $weak]))->assertSessionHasErrors('password');
        }

        $this->assertSame(0, User::where('shop_id', $shop->id)->where('role', 'staff')->count());
    }

    public function test_a_role_preset_fills_the_permissions_when_none_are_ticked(): void
    {
        [$shop, $owner] = $this->createShopWithOwner(['staff_limit' => 5]);
        $data = $this->payload(['position' => 'cashier']);
        unset($data['permissions']);

        $this->actingAs($owner, 'web')->post('/app/staff', $data)->assertRedirect()->assertSessionHasNoErrors();

        $staff = User::where('shop_id', $shop->id)->where('role', 'staff')->firstOrFail();
        $this->assertSame('cashier', $staff->position);
        $this->assertEqualsCanonicalizing(config('staff_roles.cashier.permissions'), $staff->permissions);
    }

    public function test_permissions_outside_the_catalogue_are_refused(): void
    {
        [, $owner] = $this->createShopWithOwner();

        $this->actingAs($owner, 'web')->post('/app/staff', $this->payload(['permissions' => ['rates.view', 'root.everything']]))
            ->assertSessionHasErrors('permissions.1');
    }

    public function test_the_staff_list_shows_every_staff_member_with_the_catalogue_and_presets(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->createStaff($shop, []);
        $this->createStaff($shop, ['rates.view']);

        $this->actingAs($owner, 'web')->get('/app/staff')->assertOk()->assertInertia(fn ($page) => $page
            ->component('App/Staff/Index')
            ->has('staff', 2)
            ->has('permissionCatalog')
            ->has('rolePresets')
            ->where('staffCount', 2)
        );
    }

    // ------------------------------------------------------------------ enforcement

    public function test_the_perm_gate_returns_403_without_the_grant_and_200_with_it(): void
    {
        [$shop] = $this->createShopWithOwner();
        $without = $this->createStaff($shop, ['rates.view']);
        $with = $this->createStaff($shop, ['settings.manage']);

        $this->actingAs($without, 'web')->get('/app/settings')->assertForbidden();
        $this->actingAs($with, 'web')->get('/app/settings')->assertOk();
    }

    public function test_staff_can_never_manage_staff_even_when_holding_every_permission(): void
    {
        [$shop] = $this->createShopWithOwner();
        $staff = $this->createStaff($shop, array_keys(config('staff_permissions')));

        $this->actingAs($staff, 'web')->get('/app/staff')->assertForbidden();
        $this->actingAs($staff, 'web')->post('/app/staff', $this->payload())->assertForbidden();
        $this->actingAs($staff, 'web')->get('/app/activity')->assertForbidden();
        $this->actingAs($staff, 'web')->get('/app/subscription-renewal')->assertForbidden();
    }

    public function test_the_owner_holds_every_permission_implicitly(): void
    {
        [, $owner] = $this->createShopWithOwner();

        foreach (array_keys(config('staff_permissions')) as $key) {
            $this->assertTrue($owner->hasPermission($key), $key);
        }
    }

    // ------------------------------------------------------------------ the staff cap

    public function test_creating_staff_beyond_the_default_cap_is_blocked(): void
    {
        [$shop, $owner] = $this->createShopWithOwner(); // staff_limit null -> DEFAULT_STAFF_CAP (2)
        $this->createStaff($shop);
        $this->createStaff($shop);

        $this->actingAs($owner, 'web')->post('/app/staff', $this->payload(['phone' => '01900033333']))->assertSessionHasErrors();

        $this->assertSame(2, User::where('shop_id', $shop->id)->where('role', 'staff')->count());
    }

    public function test_an_admin_raised_staff_limit_allows_more_staff_than_the_default(): void
    {
        [$shop, $owner] = $this->createShopWithOwner(['staff_limit' => 10]);
        $this->createStaff($shop);
        $this->createStaff($shop);

        $this->actingAs($owner, 'web')->post('/app/staff', $this->payload(['phone' => '01900066666']))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(3, User::where('shop_id', $shop->id)->where('role', 'staff')->count());
    }

    // ------------------------------------------------------------------ isolation

    public function test_an_owner_cannot_edit_or_deactivate_another_businesses_staff(): void
    {
        [, $ownerA] = $this->createShopWithOwner();
        [$shopB] = $this->createShopWithOwner();
        $staffB = $this->createStaff($shopB, ['rates.view'], ['name' => 'B Staff']);

        $this->actingAs($ownerA, 'web')->put("/app/staff/{$staffB->id}", ['name' => 'Hacked', 'phone' => $staffB->phone, 'permissions' => ['settings.manage']])->assertNotFound();
        $this->actingAs($ownerA, 'web')->delete("/app/staff/{$staffB->id}")->assertNotFound();

        $fresh = $staffB->fresh();
        $this->assertSame('B Staff', $fresh->name);
        $this->assertSame(['rates.view'], $fresh->permissions);
        $this->assertTrue($fresh->is_active);
    }

    // ------------------------------------------------------------------ editing

    /** Real incident in the product this was built from: a partial edit that did not re-send permissions[] silently wiped them. */
    public function test_editing_without_the_permissions_key_keeps_the_permissions(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $staff = $this->createStaff($shop, ['rates.view', 'pos.sell'], ['phone' => '01900004444']);

        $this->actingAs($owner, 'web')->put("/app/staff/{$staff->id}", ['name' => 'Renamed', 'phone' => '01900004444'])->assertRedirect();

        $this->assertSame('Renamed', $staff->fresh()->name);
        $this->assertSame(['rates.view', 'pos.sell'], $staff->fresh()->permissions);
    }

    public function test_editing_with_the_permissions_key_replaces_them_and_the_diff_is_audited(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $staff = $this->createStaff($shop, ['rates.view'], ['phone' => '01900004444']);

        $this->actingAs($owner, 'web')->put("/app/staff/{$staff->id}", [
            'name' => $staff->name, 'phone' => '01900004444', 'permissions' => ['pos.sell', 'sales.view'],
        ])->assertRedirect();

        $this->assertSame(['pos.sell', 'sales.view'], $staff->fresh()->permissions);
        $log = DB::table('audit_logs')->where('action', 'staff.update')->latest('id')->first();
        $meta = json_decode($log->meta, true);
        $this->assertEqualsCanonicalizing(['pos.sell', 'sales.view'], $meta['permissions_added']);
        $this->assertSame(['rates.view'], $meta['permissions_removed']);
    }

    public function test_an_explicit_empty_permission_list_clears_them(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $staff = $this->createStaff($shop, ['rates.view'], ['phone' => '01900004444']);

        $this->actingAs($owner, 'web')->put("/app/staff/{$staff->id}", ['name' => $staff->name, 'phone' => '01900004444', 'permissions' => []])->assertRedirect();

        $this->assertSame([], $staff->fresh()->permissions);
    }

    // ------------------------------------------------------------------ removal = deactivation

    public function test_removing_staff_deactivates_them_and_never_deletes_the_record(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $staff = $this->createStaff($shop, ['rates.view'], ['phone' => '01900007777']);

        $this->actingAs($owner, 'web')->delete("/app/staff/{$staff->id}")->assertRedirect();

        $this->assertDatabaseHas('users', ['id' => $staff->id, 'is_active' => false]);
        $this->assertSame([], $staff->fresh()->permissionKeys());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'staff.deactivate')->count());
    }

    public function test_a_deactivated_staff_member_cannot_sign_in(): void
    {
        [$shop] = $this->createShopWithOwner();
        $this->createStaff($shop, ['rates.view'], ['phone' => '01900008888', 'password' => self::STRONG, 'is_active' => false]);

        $this->post('/login', ['login' => '01900008888', 'password' => self::STRONG])->assertSessionHasErrors('login');
        $this->assertGuest('web');
    }

    public function test_an_active_staff_member_can_sign_in(): void
    {
        [$shop] = $this->createShopWithOwner();
        $this->createStaff($shop, ['rates.view'], ['phone' => '01900009999', 'password' => self::STRONG]);

        $this->post('/login', ['login' => '01900009999', 'password' => self::STRONG])->assertRedirect();
        $this->assertAuthenticated('web');
    }

    // ------------------------------------------------------------------ catalogue integrity

    public function test_every_role_preset_only_references_real_permissions_and_never_grants_owner_only_controls(): void
    {
        $catalogue = array_keys(config('staff_permissions'));

        foreach (config('staff_roles') as $role => $def) {
            $this->assertNotEmpty($def['permissions'], $role);
            $this->assertSame([], array_values(array_diff($def['permissions'], $catalogue)), "preset '{$role}' references unknown permissions");
            // segregation of duties: the person who enters a rate / stock adjustment must not be able to approve it
            foreach (['rates.approve', 'inventory.approve_adjust', 'accounts.journal', 'accounts.correct', 'audit.view'] as $ownerOnly) {
                $this->assertNotContains($ownerOnly, $def['permissions'], "preset '{$role}' must not hold {$ownerOnly}");
            }
        }
    }

    public function test_sensitive_actions_each_have_their_own_key_so_they_can_be_withheld_independently(): void
    {
        $sensitive = collect(config('staff_permissions'))->filter(fn ($p) => ! empty($p['sensitive']))->keys()->all();

        // the actions Module 15 says must require authorization
        foreach (['rates.update', 'inventory.adjust', 'sales.discount', 'sales.cancel', 'mortgage.edit', 'ledger.adjust', 'accounts.correct'] as $key) {
            $this->assertContains($key, $sensitive, "{$key} must exist and be flagged sensitive");
        }
    }

    public function test_every_catalogue_entry_has_bilingual_labels_and_a_category(): void
    {
        foreach (config('staff_permissions') as $key => $def) {
            $this->assertNotEmpty($def['label_bn'] ?? null, "{$key} label_bn");
            $this->assertNotEmpty($def['label_en'] ?? null, "{$key} label_en");
            $this->assertNotEmpty($def['category'] ?? null, "{$key} category");
        }
    }
}
