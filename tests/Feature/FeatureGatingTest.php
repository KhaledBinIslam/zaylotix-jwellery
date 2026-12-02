<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * Proves the feature (package) system and the permission system are enforced SERVER-SIDE, not just hidden
 * in the UI: a shop without a capability granted gets a real 403, granting it (the way the admin
 * "create/edit shop" form does) immediately unlocks the route, and the two layers are independent.
 *
 * Uses a test-only route so the guarantee is independent of any feature module.
 */
class FeatureGatingTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['web', 'shop', 'subscription'])->prefix('app/_test')->group(function () {
            Route::get('feature-only', fn () => response('ok'))->middleware('feature:mortgage');
            Route::get('perm-only', fn () => response('ok'))->middleware('perm:rates.view');
            Route::get('both', fn () => response('ok'))->middleware(['feature:mortgage', 'perm:mortgage.view']);
        });
    }

    public function test_a_shop_without_the_feature_is_forbidden(): void
    {
        [, $owner] = $this->createShopWithOwner();

        $this->actingAs($owner, 'web')->get('/app/_test/feature-only')->assertForbidden();
    }

    public function test_granting_the_feature_unlocks_the_route_immediately(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        $this->actingAs($owner, 'web')->get('/app/_test/feature-only')->assertForbidden();

        $this->grantFeature($shop, 'mortgage');
        $this->actingAs($owner, 'web')->get('/app/_test/feature-only')->assertOk();
    }

    public function test_the_feature_is_per_shop_not_global(): void
    {
        [$shopA, $ownerA] = $this->createShopWithOwner();
        [, $ownerB] = $this->createShopWithOwner();
        $this->grantFeature($shopA, 'mortgage');

        $this->actingAs($ownerA, 'web')->get('/app/_test/feature-only')->assertOk();
        $this->actingAs($ownerB, 'web')->get('/app/_test/feature-only')->assertForbidden();
    }

    public function test_a_branch_inherits_nothing_implicitly_its_own_grants_decide(): void
    {
        [$main, $owner] = $this->createShopWithOwner();
        $branch = $this->createBranch($main);
        $this->grantFeature($main, 'mortgage');

        // the owner "is" the main shop until they switch into the branch
        $this->actingAs($owner, 'web')->get('/app/_test/feature-only')->assertOk();

        $this->actingAs($owner, 'web')->post("/app/branches/{$branch->id}/switch")->assertRedirect();
        $this->get('/app/_test/feature-only')->assertForbidden();

        $this->grantFeature($branch, 'mortgage');
        $this->get('/app/_test/feature-only')->assertOk();
    }

    public function test_the_feature_gate_and_the_permission_gate_are_independent_layers(): void
    {
        [$shop] = $this->createShopWithOwner();
        $staff = $this->createStaff($shop, ['mortgage.view']);

        // permission without the feature -> blocked by the package
        $this->actingAs($staff, 'web')->get('/app/_test/both')->assertForbidden();

        // feature without the permission -> blocked by the owner's grant
        $this->grantFeature($shop, 'mortgage');
        $noPerm = $this->createStaff($shop, ['rates.view']);
        $this->actingAs($noPerm, 'web')->get('/app/_test/both')->assertForbidden();

        // both -> allowed
        $this->actingAs($staff, 'web')->get('/app/_test/both')->assertOk();
    }

    public function test_the_perm_gate_blocks_staff_without_the_key_and_lets_the_owner_through(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $without = $this->createStaff($shop, ['sales.view']);
        $with = $this->createStaff($shop, ['rates.view']);

        $this->actingAs($without, 'web')->get('/app/_test/perm-only')->assertForbidden();
        $this->actingAs($with, 'web')->get('/app/_test/perm-only')->assertOk();
        $this->actingAs($owner, 'web')->get('/app/_test/perm-only')->assertOk();
    }
}
