<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Models\Feature;
use App\Models\Purity;
use App\Models\Shop;
use App\Models\User;
use App\Support\Activity;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * The platform administrator's business management: provisioning a business with its owner, the first-password
 * policy, the subscription date boundary, branches, owner sign-in resets, and the "never delete history" rule.
 */
class AdminShopManagementTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    private const STRONG = 'Zx9!kLm2#pQr7vT';

    private function superAdmin(): Admin
    {
        return Admin::create(['name' => 'Platform Owner', 'email' => 'root@example.test', 'password' => 'Str0ng!Admin#Pass', 'role' => 'super_admin']);
    }

    private function supportAdmin(): Admin
    {
        return Admin::create(['name' => 'Support', 'email' => 'support@example.test', 'password' => 'Str0ng!Admin#Pass', 'role' => 'support']);
    }

    private function validShop(array $over = []): array
    {
        return array_merge([
            'name' => 'রহমান জুয়েলার্স',
            'name_en' => 'Rahman Jewellers',
            'phone' => '01711000001',
            'owner_name' => 'আব্দুর রহমান',
            'area' => 'Dhanmondi',
            'lang' => 'bn',
            'plan' => 'trial',
            'account_type' => 'trial',
            'subscription_start' => now()->toDateString(),
            'subscription_expiry' => now()->addDays(7)->toDateString(),
            'owner_password' => self::STRONG,
        ], $over);
    }

    // ------------------------------------------------------------------ provisioning

    public function test_creating_a_business_provisions_the_owner_purities_and_features(): void
    {
        Feature::create(['key' => 'mortgage', 'label_bn' => 'বন্ধক', 'label_en' => 'Mortgage', 'category' => 'modules']);

        $this->actingAs($this->superAdmin(), 'admin')
            ->post('/admin/shops', $this->validShop(['features' => ['mortgage']]))
            ->assertRedirect('/admin/shops')
            ->assertSessionHasNoErrors();

        $shop = Shop::where('phone', '01711000001')->firstOrFail();
        $this->assertNull($shop->parent_shop_id);
        $this->assertSame('active', $shop->status);
        $this->assertTrue($shop->hasFeature('mortgage'));

        $owner = User::withoutGlobalScopes()->where('shop_id', $shop->id)->where('role', 'owner')->firstOrFail();
        $this->assertSame('01711000001', $owner->phone);
        $this->assertTrue(Hash::check(self::STRONG, $owner->password), 'the owner can sign in with the password the administrator set');
        $this->assertNotSame(self::STRONG, $owner->password, 'only a hash is stored');

        $purities = Purity::withoutGlobalScopes()->where('shop_id', $shop->id)->pluck('is_active', 'code')->all();
        $this->assertEqualsCanonicalizing(['24K', '22K', '21K', '18K', 'TRAD', 'SILVER'], array_keys($purities));
        $this->assertTrue($purities['22K']);
        $this->assertFalse($purities['TRAD'], 'traditional purity stays off until the shop sets its fineness');

        $this->assertSame(1, AdminActivityLog::where('action', 'shop.create')->count());
    }

    public function test_a_weak_or_guessable_first_password_is_refused_and_nothing_is_created(): void
    {
        $admin = $this->superAdmin();

        foreach (['1234', 'password123', 'Abcdefgh1!', 'zaylotix-Jewellery1!', '01711000001Aa!x'] as $weak) {
            $this->actingAs($admin, 'admin')
                ->post('/admin/shops', $this->validShop(['owner_password' => $weak]))
                ->assertSessionHasErrors('owner_password');
        }

        $this->assertSame(0, Shop::where('phone', '01711000001')->count());
        $this->assertSame(0, User::withoutGlobalScopes()->count());
    }

    public function test_phone_must_be_unique_and_dates_must_be_in_order(): void
    {
        $admin = $this->superAdmin();
        $this->createShopWithOwner(['phone' => '01711000001']);

        $this->actingAs($admin, 'admin')->post('/admin/shops', $this->validShop())->assertSessionHasErrors('phone');

        $this->actingAs($admin, 'admin')
            ->post('/admin/shops', $this->validShop(['phone' => '01711000002', 'subscription_expiry' => now()->subDay()->toDateString()]))
            ->assertSessionHasErrors('subscription_expiry');

        $this->actingAs($admin, 'admin')
            ->post('/admin/shops', $this->validShop(['phone' => '01711000003', 'plan' => 'weekly']))
            ->assertSessionHasErrors('plan');

        $this->assertSame(0, Shop::whereIn('phone', ['01711000002', '01711000003'])->count());
    }

    public function test_a_shop_user_cannot_reach_the_admin_shop_pages(): void
    {
        [, $owner] = $this->createShopWithOwner();

        $this->actingAs($owner)->get('/admin/shops')->assertRedirect();
        $this->actingAs($owner)->post('/admin/shops', $this->validShop())->assertRedirect();
        $this->assertSame(0, Shop::where('phone', '01711000001')->count());
    }

    // ------------------------------------------------------------------ pages carry exactly the data they render

    public function test_pages_receive_the_props_the_jewellery_screens_use(): void
    {
        $admin = $this->superAdmin();
        [$shop] = $this->createShopWithOwner(['monthly_fee' => '1500', 'account_type' => 'paid']);
        $this->grantFeature($shop, 'mortgage');

        $this->actingAs($admin, 'admin')->get('/admin/shops/create')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Admin/Shops/Create')->has('features')->missing('businessTypes'));

        $this->actingAs($admin, 'admin')->get("/admin/shops/{$shop->id}/edit")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Admin/Shops/Edit')
            ->where('shopFeatureKeys', ['mortgage'])
            ->where('isSuperAdmin', true)
            ->has('owner')
            ->missing('businessTypes')->missing('customization'));

        $this->actingAs($admin, 'admin')->get("/admin/shops/{$shop->id}")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Admin/Shops/Show')
            ->where('hasFinancialHistory', false)
            ->where('isSuperAdmin', true)
            ->where('subscription.is_active', true)
            ->has('subscription.days_left')
            ->has('users', 1)
            ->missing('users.0.password'));

        $this->actingAs($admin, 'admin')->get('/admin/shops')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Admin/Shops/Index')
            ->has('shops', 1)
            ->where('shops.0.monthly_fee', '1500.00') // an exact decimal string, never a float
            ->where('shops.0.users_count', 1));
    }

    public function test_a_support_admin_does_not_get_super_admin_controls(): void
    {
        [$shop] = $this->createShopWithOwner();
        $support = $this->supportAdmin();

        $this->actingAs($support, 'admin')->get("/admin/shops/{$shop->id}")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('isSuperAdmin', false));
        $this->actingAs($support, 'admin')->get("/admin/shops/{$shop->id}/edit")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('isSuperAdmin', false)->where('ambassadors', null));
    }

    // ------------------------------------------------------------------ the subscription date boundary

    public function test_a_subscription_runs_through_its_expiry_date(): void
    {
        [$endsToday] = $this->createShopWithOwner(['subscription_expiry' => now()->toDateString()]);
        [$endedYesterday] = $this->createShopWithOwner(['subscription_expiry' => now()->subDay()->toDateString()]);
        [$endsTomorrow] = $this->createShopWithOwner(['subscription_expiry' => now()->addDay()->toDateString()]);

        $this->assertTrue($endsToday->fresh()->isActive(), 'still usable on the expiry date itself');
        $this->assertSame(0, $endsToday->fresh()->daysLeft());
        $this->assertFalse($endedYesterday->fresh()->isActive());
        $this->assertTrue($endsTomorrow->fresh()->isActive());

        // the nightly job agrees with isActive(): it switches off only the one that ended yesterday
        Artisan::call('zaylotix:expire-subscriptions');
        $this->assertSame('active', $endsToday->fresh()->status);
        $this->assertSame('inactive', $endedYesterday->fresh()->status);
        $this->assertSame('active', $endsTomorrow->fresh()->status);
    }

    public function test_activating_a_business_extends_only_an_expiry_that_has_really_passed(): void
    {
        $admin = $this->superAdmin();
        [$endsToday] = $this->createShopWithOwner(['status' => 'inactive', 'subscription_expiry' => now()->toDateString()]);
        [$endedYesterday] = $this->createShopWithOwner(['status' => 'inactive', 'subscription_expiry' => now()->subDay()->toDateString()]);

        $this->actingAs($admin, 'admin')->post("/admin/shops/{$endsToday->id}/toggle-status")->assertRedirect();
        $this->actingAs($admin, 'admin')->post("/admin/shops/{$endedYesterday->id}/toggle-status")->assertRedirect();

        $this->assertSame('active', $endsToday->fresh()->status);
        $this->assertSame(now()->toDateString(), $endsToday->fresh()->subscription_expiry->toDateString(), 'ends today: still valid, nothing to extend');
        $this->assertSame(now()->addMonth()->toDateString(), $endedYesterday->fresh()->subscription_expiry->toDateString());
    }

    public function test_saving_a_business_as_active_extends_only_an_expiry_that_has_really_passed(): void
    {
        $admin = $this->superAdmin();
        [$endsToday] = $this->createShopWithOwner(['subscription_expiry' => now()->toDateString()]);
        [$endedYesterday] = $this->createShopWithOwner(['subscription_expiry' => now()->subDay()->toDateString()]);

        foreach ([[$endsToday, now()->toDateString()], [$endedYesterday, now()->subDay()->toDateString()]] as [$shop, $expiry]) {
            $this->actingAs($admin, 'admin')->put("/admin/shops/{$shop->id}", [
                'name' => $shop->name, 'phone' => $shop->phone, 'lang' => 'bn', 'plan' => 'monthly', 'status' => 'active',
                'subscription_start' => now()->subDays(30)->toDateString(), 'subscription_expiry' => $expiry,
            ])->assertRedirect('/admin/shops')->assertSessionHasNoErrors();
        }

        $this->assertSame(now()->toDateString(), $endsToday->fresh()->subscription_expiry->toDateString());
        $this->assertSame(now()->addMonth()->toDateString(), $endedYesterday->fresh()->subscription_expiry->toDateString());
    }

    // ------------------------------------------------------------------ branches

    public function test_a_branch_needs_its_own_unique_phone_and_valid_plan_and_dates(): void
    {
        $admin = $this->superAdmin();
        [$main] = $this->createShopWithOwner();
        $this->grantFeature($main, 'mortgage');

        $valid = [
            'name' => 'শাখা ১', 'area' => 'Mirpur', 'phone' => '01811000001', 'plan' => 'monthly', 'monthly_fee' => '800',
            'subscription_start' => now()->toDateString(), 'subscription_expiry' => now()->addMonth()->toDateString(),
        ];

        $without = $valid;
        unset($without['phone']);
        $this->actingAs($admin, 'admin')->post("/admin/shops/{$main->id}/branches", $without)->assertSessionHasErrors('phone');
        $this->actingAs($admin, 'admin')->post("/admin/shops/{$main->id}/branches", [...$valid, 'phone' => $main->phone])->assertSessionHasErrors('phone');
        $this->actingAs($admin, 'admin')->post("/admin/shops/{$main->id}/branches", [...$valid, 'plan' => 'weekly'])->assertSessionHasErrors('plan');
        $this->actingAs($admin, 'admin')->post("/admin/shops/{$main->id}/branches", [...$valid, 'subscription_expiry' => now()->subDay()->toDateString()])->assertSessionHasErrors('subscription_expiry');
        $this->assertSame(0, Shop::where('parent_shop_id', $main->id)->count());

        $this->actingAs($admin, 'admin')->post("/admin/shops/{$main->id}/branches", $valid)->assertSessionHasNoErrors();

        $branch = Shop::where('parent_shop_id', $main->id)->firstOrFail();
        $this->assertSame('01811000001', $branch->phone);
        $this->assertTrue($branch->hasFeature('mortgage'), 'a new branch starts with its main business\'s features');
        $this->assertSame($main->id, $branch->businessRootId());

        // a branch cannot have branches of its own
        $this->actingAs($admin, 'admin')->post("/admin/shops/{$branch->id}/branches", [...$valid, 'phone' => '01811000002'])->assertStatus(422);
    }

    // ------------------------------------------------------------------ owner sign-in reset

    public function test_resetting_an_owners_password_enforces_the_same_policy_and_is_super_admin_only(): void
    {
        [$shop, $owner] = $this->createShopWithOwner(['phone' => '01711000009'], ['phone' => '01711000009']);
        $oldHash = $owner->password;
        $url = "/admin/shops/{$shop->id}/owner-credentials";
        $base = ['phone' => '01711000009', 'email' => null];

        $this->actingAs($this->supportAdmin(), 'admin')->patch($url, [...$base, 'password' => self::STRONG])->assertForbidden();
        $this->assertSame($oldHash, $owner->fresh()->password);

        $admin = $this->superAdmin();
        foreach (['123456', 'short1!A', 'zaylotix-Owner#2026'] as $weak) {
            $this->actingAs($admin, 'admin')->patch($url, [...$base, 'password' => $weak])->assertSessionHasErrors('password');
        }
        $this->assertSame($oldHash, $owner->fresh()->password, 'a refused password changes nothing');

        // blank password: sign-in details change, password stays
        $this->actingAs($admin, 'admin')->patch($url, ['phone' => '01711000010', 'email' => 'owner@example.test', 'password' => ''])->assertSessionHasNoErrors();
        $this->assertSame('01711000010', $owner->fresh()->phone);
        $this->assertSame($oldHash, $owner->fresh()->password);

        $this->actingAs($admin, 'admin')->patch($url, ['phone' => '01711000010', 'email' => 'owner@example.test', 'password' => self::STRONG])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check(self::STRONG, $owner->fresh()->password));
        $this->assertSame(2, AdminActivityLog::where('action', 'shop.ownerCredentials')->count());
    }

    // ------------------------------------------------------------------ deleting: only a business nobody has used

    public function test_a_never_used_business_can_be_deleted_only_after_typing_its_exact_name(): void
    {
        $admin = $this->superAdmin();
        $this->actingAs($admin, 'admin')->post('/admin/shops', $this->validShop());
        $shop = Shop::where('phone', '01711000001')->firstOrFail();
        $ownerId = User::withoutGlobalScopes()->where('shop_id', $shop->id)->value('id');

        $this->actingAs($admin, 'admin')->delete("/admin/shops/{$shop->id}", [])->assertSessionHasErrors('confirm_name');
        $this->actingAs($admin, 'admin')->delete("/admin/shops/{$shop->id}", ['confirm_name' => 'wrong name'])->assertSessionHasErrors('confirm_name');
        $this->assertNotNull(Shop::find($shop->id));

        $this->actingAs($admin, 'admin')->delete("/admin/shops/{$shop->id}", ['confirm_name' => $shop->name])
            ->assertRedirect('/admin/shops')->assertSessionHasNoErrors();

        $this->assertNull(Shop::find($shop->id));
        $this->assertNull(User::withoutGlobalScopes()->find($ownerId), 'its sign-in accounts go with it');
        $this->assertSame(0, Purity::withoutGlobalScopes()->where('shop_id', $shop->id)->count(), 'the system-created purity list goes with it');
        $this->assertSame(1, AdminActivityLog::where('action', 'shop.delete')->count(), 'the deletion itself is recorded');
    }

    public function test_a_business_with_a_kept_record_can_never_be_deleted(): void
    {
        $admin = $this->superAdmin();
        [$shop, $owner] = $this->createShopWithOwner();

        // a record in the platform's own payment history…
        \App\Models\SubscriptionPayment::create([
            'shop_id' => $shop->id, 'plan' => 'monthly', 'amount' => '1500.00', 'month' => now()->format('Y-m'), 'method' => 'cash',
            'paid_on' => now()->toDateString(), 'next_due' => now()->addMonth()->toDateString(),
        ]);

        $this->assertTrue($shop->hasFinancialHistory());
        $this->actingAs($admin, 'admin')->delete("/admin/shops/{$shop->id}", ['confirm_name' => $shop->name])->assertStatus(422);
        $this->assertNotNull(Shop::find($shop->id));
        $this->assertNotNull(User::withoutGlobalScopes()->find($owner->id));

        // …and the audit log is protected the same way
        [$audited] = $this->createShopWithOwner();
        $this->assertFalse($audited->hasFinancialHistory());
        Tenancy::set($audited->id);
        Activity::log('test.action', 'something happened');
        Tenancy::clear();
        $this->assertTrue($audited->fresh()->hasFinancialHistory());
        $this->actingAs($admin, 'admin')->delete("/admin/shops/{$audited->id}", ['confirm_name' => $audited->name])->assertStatus(422);
        $this->assertNotNull(Shop::find($audited->id));
    }

    public function test_a_business_with_branches_must_lose_them_first(): void
    {
        $admin = $this->superAdmin();
        [$main] = $this->createShopWithOwner();
        $branch = $this->createBranch($main);

        $this->actingAs($admin, 'admin')->delete("/admin/shops/{$main->id}", ['confirm_name' => $main->name])->assertStatus(422);
        $this->assertNotNull(Shop::find($main->id));

        $this->actingAs($admin, 'admin')->delete("/admin/shops/{$branch->id}", ['confirm_name' => $branch->name])->assertRedirect('/admin/shops');
        $this->assertNull(Shop::find($branch->id));

        $this->actingAs($admin, 'admin')->delete("/admin/shops/{$main->id}", ['confirm_name' => $main->name])->assertRedirect('/admin/shops');
        $this->assertNull(Shop::find($main->id));
    }

    public function test_only_a_super_admin_can_delete(): void
    {
        [$shop] = $this->createShopWithOwner();

        $this->actingAs($this->supportAdmin(), 'admin')->delete("/admin/shops/{$shop->id}", ['confirm_name' => $shop->name])->assertForbidden();
        $this->assertNotNull(Shop::find($shop->id));
    }

    public function test_every_history_table_named_in_config_has_the_configured_columns(): void
    {
        // A typo here would make hasFinancialHistory() throw (or silently skip a table) the day a module arrives.
        $tables = (array) config('zaylotix.history_tables');
        $this->assertNotEmpty($tables);

        foreach ($tables as $table => $columns) {
            $this->assertIsString($table);
            $this->assertNotEmpty($columns, "{$table} must name at least one shop-id column");
            if (Schema::hasTable($table)) {
                foreach ($columns as $column) {
                    $this->assertTrue(Schema::hasColumn($table, $column), "{$table}.{$column} is configured as a shop-id column but does not exist");
                }
            }
        }

        // the tables that exist today must be covered
        foreach (['subscription_payments', 'gateway_payments', 'audit_logs', 'gold_rates'] as $existing) {
            $this->assertArrayHasKey($existing, $tables);
            $this->assertTrue(Schema::hasTable($existing));
        }
    }
}
