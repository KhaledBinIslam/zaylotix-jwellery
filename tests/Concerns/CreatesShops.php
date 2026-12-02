<?php

namespace Tests\Concerns;

use App\Models\Feature;
use App\Models\Shop;
use App\Models\User;

/**
 * Test helpers for standing up jewellery businesses, branches and users.
 *
 * Everything here creates rows directly (bypassing request validation such as PasswordPolicy) so a
 * test controls exactly the state it needs. Each helper creates a *business*: no demo data, no
 * customers, no stock — a new shop starts empty, exactly like production.
 */
trait CreatesShops
{
    protected function grantFeature(Shop $shop, string $key): void
    {
        $feature = Feature::firstOrCreate(['key' => $key], [
            'label_bn' => $key, 'label_en' => $key, 'category' => 'general',
        ]);
        $shop->features()->syncWithoutDetaching([$feature->id]);
    }

    /** @return array{0: Shop, 1: User} a main shop and its owner */
    protected function createShopWithOwner(array $shopAttrs = [], array $userAttrs = []): array
    {
        $shop = Shop::create(array_merge([
            'name' => 'Test Jewellers '.uniqid(),
            'phone' => '017'.random_int(10000000, 99999999),
            'lang' => 'bn',
            'plan' => 'trial',
            'status' => 'active',
            'subscription_start' => now()->toDateString(),
            'subscription_expiry' => now()->addMonth()->toDateString(),
            // most tests want a shop that is already "in normal use"; the first-login wizard is exercised explicitly
            'onboarded_at' => now(),
        ], $shopAttrs));

        $user = User::create(array_merge([
            'shop_id' => $shop->id,
            'name' => 'Owner',
            'phone' => $shop->phone,
            'password' => 'password',
            'role' => 'owner',
            'lang' => 'bn',
        ], $userAttrs));

        return [$shop, $user];
    }

    /** The default purity list (24K/22K/21K/18K active; traditional & silver inactive) — what real provisioning installs. */
    protected function seedPurities(Shop $shop): void
    {
        \App\Support\Gold\PurityCatalog::seedFor($shop);
    }

    /** purity id by code for the shop's business, e.g. $this->purityId($shop, '22K'). */
    protected function purityId(Shop $shop, string $code): int
    {
        return (int) \App\Models\Purity::withoutGlobalScopes()->where('shop_id', $shop->businessRootId())->where('code', $code)->value('id');
    }

    /** A branch of $main. Shares the main shop's owner (reached via the branch switcher) — no new user. */
    protected function createBranch(Shop $main, array $attrs = []): Shop
    {
        $main = $main->fresh(); // read the database defaults (plan, account_type …) a just-created model does not carry

        return Shop::create(array_merge([
            'name' => 'Branch '.uniqid(),
            'phone' => '018'.random_int(10000000, 99999999),
            'parent_shop_id' => $main->id,
            'lang' => $main->lang,
            'plan' => $main->plan,
            'account_type' => $main->account_type,
            'status' => 'active',
            'subscription_start' => $main->subscription_start,
            'subscription_expiry' => $main->subscription_expiry,
        ], $attrs));
    }

    /** A staff account on $shop holding exactly the given permission keys. */
    protected function createStaff(Shop $shop, array $permissions = [], array $attrs = []): User
    {
        return User::create(array_merge([
            'shop_id' => $shop->id,
            'name' => 'Staff '.uniqid(),
            'phone' => '019'.random_int(10000000, 99999999),
            'password' => 'password',
            'role' => 'staff',
            'position' => 'custom',
            'permissions' => $permissions,
            'lang' => 'bn',
            'is_active' => true,
        ], $attrs));
    }
}
