<?php

namespace App\Support\Inventory;

use App\Models\ItemCategory;
use App\Models\Shop;

/** The small standard category list a business starts with. Idempotent; never overwrites a shop's edits. */
class CategoryCatalog
{
    public const ROWS = [
        ['ring', 'আংটি', 'Ring', 'gold', 10],
        ['necklace', 'মালা / হার', 'Necklace', 'gold', 20],
        ['bangle', 'চুড়ি', 'Bangle', 'gold', 30],
        ['chain', 'চেইন', 'Chain', 'gold', 40],
        ['earring', 'কানের দুল', 'Earring', 'gold', 50],
        ['pendant', 'লকেট', 'Pendant', 'gold', 60],
        ['bracelet', 'ব্রেসলেট', 'Bracelet', 'gold', 70],
        ['nose-pin', 'নাকফুল', 'Nose pin', 'gold', 80],
        ['anklet', 'নূপুর / পায়েল', 'Anklet', 'gold', 90],
        ['other', 'অন্যান্য', 'Other', 'other', 100],
    ];

    public static function seedFor(Shop $business): void
    {
        $root = $business->businessRootId();

        foreach (self::ROWS as [$code, $bn, $en, $metal, $sort]) {
            if (ItemCategory::withoutGlobalScopes()->where('shop_id', $root)->where('code', $code)->exists()) {
                continue;
            }
            ItemCategory::withoutGlobalScopes()->create([
                'shop_id' => $root, 'code' => $code, 'name_bn' => $bn, 'name_en' => $en,
                'metal' => $metal, 'is_system' => true, 'is_active' => true, 'sort' => $sort,
            ]);
        }
    }
}
