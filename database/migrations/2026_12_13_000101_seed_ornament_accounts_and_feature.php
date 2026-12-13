<?php

use App\Models\Shop;
use App\Support\Ledger\ChartOfAccounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gives EXISTING businesses the two new system accounts of the ornaments module (1235 Ornament Inventory,
 * 4015 Sales - Ornaments). The `ornaments` feature row is NOT seeded here (no migration seeds
 * feature rows): an admin adds key `ornaments` (category modules) in the Admin console and grants it per shop;
 * the demo command creates it when missing. Idempotent: ChartOfAccounts::seedFor() only adds system accounts that are missing and never
 * touches a shop's own edits, so running it again changes nothing.
 * New businesses get the accounts from the template at provisioning, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roots = DB::table('accounts')->distinct()->pluck('shop_id');
        foreach ($roots as $id) {
            $shop = Shop::withoutGlobalScopes()->find($id);
            if ($shop && $shop->parent_shop_id === null) {
                ChartOfAccounts::seedFor($shop);
            }
        }
    }

    public function down(): void
    {
        // accounts may already carry postings; they are never removed automatically
    }
};
