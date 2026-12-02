<?php

namespace App\Support;

use App\Models\Feature;
use App\Models\Shop;
use App\Models\User;
use App\Support\Gold\PurityCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates a new jewellery business (a main shop) together with its owner user and
 * its granted features — in ONE database transaction, so a failure leaves nothing
 * half-created. Used by the admin "create shop" flow.
 *
 * Tenancy contract: provision() sets the tenant to the new shop while it works (no
 * shop user is authenticated yet) and clears it again before returning, so a caller
 * is never left with a lingering tenant context. Tenancy::set() takes priority over
 * the real logged-in user's own shop, so leaving it bound would leak into later
 * tenant-scoped code in the same request. A caller that must keep doing tenant-scoped
 * work immediately afterwards uses provisionKeepingTenancy() and clears it itself.
 *
 * There is deliberately NO demo/seed data here: a new shop starts with no customers,
 * suppliers, stock, sales or ledgers. (Reference data such as the chart of accounts and
 * purity list is added here as those modules are built.)
 */
class ShopProvisioner
{
    /** @param  string[]  $featureKeys  keys from the `features` catalog to grant this shop immediately */
    public static function provision(array $shopAttrs, string $ownerName, ?string $ownerPhone, ?string $ownerEmail, string $ownerPassword, array $featureKeys = []): Shop
    {
        $shop = static::provisionKeepingTenancy($shopAttrs, $ownerName, $ownerPhone, $ownerEmail, $ownerPassword, $featureKeys);
        Tenancy::clear();

        return $shop;
    }

    /** @param  string[]  $featureKeys */
    public static function provisionKeepingTenancy(array $shopAttrs, string $ownerName, ?string $ownerPhone, ?string $ownerEmail, string $ownerPassword, array $featureKeys = []): Shop
    {
        return DB::transaction(function () use ($shopAttrs, $ownerName, $ownerPhone, $ownerEmail, $ownerPassword, $featureKeys) {
            // Re-check the unique phone under a row lock inside the transaction — request
            // validation blocks the common case, but two near-simultaneous submits can both
            // pass validation before either INSERT commits; without this that race surfaces
            // as a raw 500 instead of a friendly error.
            if (! empty($shopAttrs['phone'])) {
                $existing = Shop::withoutGlobalScopes()->where('phone', $shopAttrs['phone'])->lockForUpdate()->first();
                if ($existing) {
                    throw ValidationException::withMessages([
                        'phone' => 'এই ফোন নম্বর দিয়ে আগেই একটি অ্যাকাউন্ট আছে।',
                    ]);
                }
            }

            $shop = Shop::create($shopAttrs);

            if ($featureKeys) {
                $shop->features()->sync(Feature::whereIn('key', $featureKeys)->pluck('id'));
            }

            // must set the tenant explicitly — no shop user is authenticated yet
            Tenancy::set($shop->id);

            User::create([
                'shop_id' => $shop->id,
                'name' => $ownerName,
                'phone' => $ownerPhone,
                'email' => $ownerEmail,
                'password' => $ownerPassword,
                'role' => 'owner',
                'lang' => $shop->lang,
            ]);

            // reference data every jewellery business needs from day one (no business records, only the
            // purity list); each module that needs per-business reference data seeds it here, in this transaction
            PurityCatalog::seedFor($shop);
            \App\Support\Ledger\ChartOfAccounts::seedFor($shop); // the business's chart of accounts (no-op for a branch)
            \App\Support\Inventory\CategoryCatalog::seedFor($shop); // default item categories

            return $shop;
        });
    }
}
