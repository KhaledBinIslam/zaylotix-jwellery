<?php

namespace Tests\Feature\OldGold;

use App\Models\OldGoldTransaction;
use App\Models\Shop;
use App\Models\User;
use App\Support\OldGold\OldGoldService;
use Tests\Feature\Sales\SalesTestCase;

/**
 * Old-gold fixtures, valued by hand (1 bhori = 11.664 g; value = NET grams × rate per bhori of the purity ÷ 11.664):
 *   A  21K, gross 11.664 g, no stone, rate 112,000, shop deduction 5 %:
 *        net 11.664, fine 11.664 × 0.875 = 10.206; gross value 112,000.00; deduction 5,600.00; value 106,400.00
 *   B  22K, gross 5.832 g, stone 0.5 g, rate 118,000, shop deduction 5 %:
 *        net 5.332; gross value 5.332 × 118,000 / 11.664 = 629,176 / 11.664 = 53,941.7009… → 53,941.70;
 *        deduction 2,697.085 → 2,697.09 (HALF_UP); value 51,244.61
 */
abstract class OldGoldTestCase extends SalesTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        OldGoldService::$afterJournal = null;
        $this->setShop($this->shop, ['oldgold' => ['deduction_percent' => '5']]);
    }

    protected function tearDown(): void
    {
        OldGoldService::$afterJournal = null;
        parent::tearDown();
    }

    protected function lineA(array $extra = []): array
    {
        return $extra + ['purity_id' => $this->purityId($this->shop, '21K'), 'gross_weight' => '11.664', 'stone_weight' => '0'];
    }

    protected function lineB(array $extra = []): array
    {
        return $extra + ['purity_id' => $this->purityId($this->shop, '22K'), 'gross_weight' => '5.832', 'stone_weight' => '0.5'];
    }

    protected function buy(array $input, ?User $by = null, ?Shop $at = null): OldGoldTransaction
    {
        $by ??= $this->owner;
        $this->actAs($by, $at);
        $input += ['client_uuid' => $this->uuid()];

        return OldGoldService::purchase($input, $by);
    }
}
