<?php

namespace Tests\Concerns;

use App\Models\ItemCategory;
use App\Models\Item;
use App\Models\Shop;
use App\Models\User;
use App\Support\Inventory\CategoryCatalog;
use App\Support\Inventory\StockService;
use App\Support\Tenancy;

/** Inventory fixtures: a business with purities, categories and the ability to stock items through StockService. */
trait BuildsInventory
{
    use CreatesShops;

    /** @return array{0: Shop, 1: User} */
    protected function inventoryBusiness(array $shopAttrs = []): array
    {
        [$shop, $owner] = $this->createShopWithOwner($shopAttrs);
        $this->seedPurities($shop);
        CategoryCatalog::seedFor($shop);
        \App\Support\Ledger\ChartOfAccounts::seedFor($shop);   // stock events post to the ledger (as real provisioning)

        return [$shop, $owner];
    }

    protected function categoryId(Shop $shop, string $code = 'ring'): int
    {
        return (int) ItemCategory::withoutGlobalScopes()->where('shop_id', $shop->businessRootId())->where('code', $code)->value('id');
    }

    /** Stock one piece as $as acting for $at (default: the user's own shop). */
    protected function stock(User $as, array $attrs = [], ?Shop $at = null): Item
    {
        $this->actingAs($as, 'web');
        Tenancy::set($at?->id ?? $as->shop_id);
        $shop = Tenancy::shop();
        $attrs += [
            'category_id' => $this->categoryId($shop),
            'purity_id' => $this->purityId($shop, '22K'),
            'gross_weight' => '11.664',
            'source' => 'opening',
        ];

        try {
            return StockService::receive($attrs, $as->id);
        } finally {
            Tenancy::clear();
        }
    }

    protected function actAs(User $user, ?Shop $at = null): void
    {
        $this->actingAs($user, 'web');
        Tenancy::set($at?->id ?? $user->shop_id);
    }
}
