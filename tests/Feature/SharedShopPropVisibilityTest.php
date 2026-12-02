<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * Security: the `shop` prop HandleInertiaRequests shares on every page (and the API's /me) must never
 * hand a staff member data the owner keeps private. Shop::toArrayForUser() is the single gate.
 *
 * With the slim jewellery Shop there is no running balance to leak (balances are derived from the
 * ledgers behind their own permissions); the sensitive field left on the model is the subscription
 * fee the platform charges the business.
 */
class SharedShopPropVisibilityTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    public function test_owner_sees_the_subscription_fee(): void
    {
        [$shop, $owner] = $this->createShopWithOwner(['monthly_fee' => 999]);

        $this->actingAs($owner, 'web')->get('/app/home')->assertInertia(fn ($page) => $page
            ->where('shop.monthly_fee', '999.00')
        );
    }

    public function test_staff_never_see_the_subscription_fee_whatever_permissions_they_hold(): void
    {
        [$shop] = $this->createShopWithOwner(['monthly_fee' => 999]);
        // even a staff member holding EVERY permission is not the owner
        $everything = $this->createStaff($shop, array_keys(config('staff_permissions')));

        $this->actingAs($everything, 'web')->get('/app/home')->assertInertia(fn ($page) => $page
            ->where('shop.name', $shop->name) // ordinary fields still present, page isn't broken
            ->missing('shop.monthly_fee')
        );
    }

    public function test_the_shared_shop_prop_never_contains_credentials_or_internal_settings_keys(): void
    {
        [$shop, $owner] = $this->createShopWithOwner(['monthly_fee' => 999]);

        $this->actingAs($owner, 'web')->get('/app/home')->assertInertia(fn ($page) => $page
            ->missing('shop.password')
            ->missing('auth.user.password')
            ->missing('auth.user.remember_token')
        );
    }

    /** Same leak, mobile API — Api\AuthController::me()/login() must not ship the raw model either. */
    public function test_mobile_api_me_also_redacts_the_fee_for_staff(): void
    {
        [$shop] = $this->createShopWithOwner(['monthly_fee' => 999]);
        $staff = $this->createStaff($shop, ['rates.view']);

        $response = $this->actingAs($staff, 'sanctum')->getJson('/api/me');

        $response->assertOk();
        $this->assertArrayNotHasKey('monthly_fee', $response->json('shop'));
        $this->assertArrayNotHasKey('password', $response->json('user'));
    }

    public function test_a_deactivated_staff_member_holds_no_permissions_even_with_a_live_session(): void
    {
        [$shop] = $this->createShopWithOwner();
        $staff = $this->createStaff($shop, ['rates.view', 'pos.sell'], ['is_active' => false]);

        $this->assertFalse($staff->hasPermission('rates.view'));
        $this->assertSame([], $staff->permissionKeys());
    }
}
