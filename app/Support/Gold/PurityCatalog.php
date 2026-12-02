<?php

namespace App\Support\Gold;

use App\Models\Purity as PurityModel;
use App\Models\Shop;

/**
 * The purities every new jewellery business starts with. Idempotent: running it again adds only what is missing
 * and never overwrites a shop's own edits.
 *
 *  - 24K, 22K, 21K, 18K are defined exactly (karat/24); the shop may adjust a fineness, e.g. to a hallmark value.
 *  - "Traditional" (সনাতন) and Silver (রুপা) start INACTIVE with NO fineness: their purity is not a fixed fact
 *    this system may assume. The shop sets the fineness it trades at, then activates them.
 */
class PurityCatalog
{
    public static function seedFor(Shop $business): void
    {
        $root = $business->businessRootId();

        $rows = [
            ['code' => '24K', 'bn' => '২৪ ক্যারেট', 'en' => '24 Karat', 'metal' => 'gold', 'karat' => '24', 'active' => true, 'sort' => 10],
            ['code' => '22K', 'bn' => '২২ ক্যারেট', 'en' => '22 Karat', 'metal' => 'gold', 'karat' => '22', 'active' => true, 'sort' => 20],
            ['code' => '21K', 'bn' => '২১ ক্যারেট', 'en' => '21 Karat', 'metal' => 'gold', 'karat' => '21', 'active' => true, 'sort' => 30],
            ['code' => '18K', 'bn' => '১৮ ক্যারেট', 'en' => '18 Karat', 'metal' => 'gold', 'karat' => '18', 'active' => true, 'sort' => 40],
            ['code' => 'TRAD', 'bn' => 'সনাতন', 'en' => 'Traditional (Sanatan)', 'metal' => 'gold', 'karat' => null, 'active' => false, 'sort' => 50],
            ['code' => 'SILVER', 'bn' => 'রুপা', 'en' => 'Silver', 'metal' => 'silver', 'karat' => null, 'active' => false, 'sort' => 60],
        ];

        foreach ($rows as $r) {
            if (PurityModel::withoutGlobalScopes()->where('shop_id', $root)->where('code', $r['code'])->exists()) {
                continue;
            }

            PurityModel::withoutGlobalScopes()->create([
                'shop_id' => $root,
                'code' => $r['code'],
                'label_bn' => $r['bn'],
                'label_en' => $r['en'],
                'metal' => $r['metal'],
                'karat' => $r['karat'],
                'fineness' => $r['karat'] !== null ? Purity::karat($r['karat'])->fineness->toString() : null,
                'is_system' => true,
                'is_active' => $r['active'],
                'sort' => $r['sort'],
            ]);
        }
    }
}
