<?php

namespace Tests\Feature\Performance;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 12: the per-request business-shops lookup must not full-scan `shops` (see migration 2026_11_29_000901). */
class IndexPlanTest extends TestCase
{
    use RefreshDatabase;

    public function test_business_shop_lookup_uses_indexes_not_a_table_scan(): void
    {
        $plan = collect(DB::select('EXPLAIN QUERY PLAN select "id" from "shops" where ("id" = ? or "parent_shop_id" = ?)', [1, 1]))
            ->pluck('detail')->implode(' | ');

        $this->assertStringNotContainsString('SCAN shops', preg_replace('/SCAN shops USING/', 'X', $plan), $plan);
        $this->assertStringContainsString('shops_parent_shop_id_index', $plan);
    }
}
