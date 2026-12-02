<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Deliberately inert.
 *
 * Zaylotix Jewellery ERP must start with NO shops, customers, suppliers, stock,
 * sales, purchases, mortgages, karigars, transactions or demo users. A bare
 * `php artisan db:seed` therefore does nothing.
 *
 * What exists instead:
 *  - `php artisan zaylotix:install` — the explicit, interactive setup that
 *    creates the first platform administrator with a strong password.
 *  - Per-business reference data (the purity catalogue: 24K, 22K, 21K, 18K active, plus Traditional and Silver
 *    inactive until the shop sets their fineness) is created when a business is provisioned — see
 *    App\Support\ShopProvisioner / App\Support\Gold\PurityCatalog — never by a seeder.
 *  - The optional-feature catalogue (`features`) starts EMPTY on purpose. A feature is only added in the same
 *    change that ships the module it unlocks (mortgage, karigar, custom orders, …), so the administrator can never
 *    sell a package whose screens do not exist. The super administrator can also add one from Admin → Features.
 *
 * The seeders inherited from the original POS (admin with a default password, demo shops, grocery/pharmacy
 * business types, a catalogue of retail features) were removed on purpose.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->command?->warn('Nothing to seed. Use `php artisan zaylotix:install` to create the first administrator.');
    }
}
