<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12 (production-readiness) indexes — only what a query plan justified.
 *
 * shops.parent_shop_id: every shop-app request resolves the business's shop ids with
 * `WHERE id = ? OR parent_shop_id = ?` (Tenancy::businessShopIds, the branch switcher). On SQLite EXPLAIN QUERY PLAN
 * showed `SCAN shops` (a full table scan per request) because the FK column had no index. MySQL/InnoDB already
 * creates an index for the foreign key, so adding one there would only duplicate it — this migration is a no-op
 * on MySQL. Proven by tests/Feature/Performance/IndexPlanTest.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite' || Schema::hasIndex('shops', 'shops_parent_shop_id_index')) {
            return;
        }
        Schema::table('shops', fn ($t) => $t->index('parent_shop_id', 'shops_parent_shop_id_index'));
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite' && Schema::hasIndex('shops', 'shops_parent_shop_id_index')) {
            Schema::table('shops', fn ($t) => $t->dropIndex('shops_parent_shop_id_index'));
        }
    }
};
