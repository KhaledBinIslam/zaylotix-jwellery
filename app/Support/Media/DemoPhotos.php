<?php

namespace App\Support\Media;

use App\Models\Shop;
use Illuminate\Support\Facades\DB;

/**
 * Sample pictures for DEMO businesses only: public-domain photographs shipped in resources/demo-photos (sources are
 * listed there). Each business gets its own copy of the library and its products point at the picture that suits their
 * category, so several products share a picture. A real shop's products are never touched.
 */
final class DemoPhotos
{
    /** kind of jewellery => library picture ids */
    private const LIBRARY = [
        'necklace' => ['446767', '446749', '446753', '446763', '242828', '248813'],
        'bridal' => ['446767', '446750', '446753', '446763'],
        'choker' => ['446753', '454086', '452414'],
        'pearl' => ['17575', '19607', '102508'],
        'bangle' => ['446710', '446711', '468419', '255898', '256152'],
        'bracelet' => ['468419', '256240', '242991'],
        'chain' => ['249213', '249214', '193666', '464123'],
        'earring' => ['245881', '250671', '254994', '327506', '245871'],
        'jhumka' => ['446792', '446793', '256216'],
        'ring' => ['465975', '464791', '257579', '712072', '243464'],
        'pendant' => ['447021', '446797', '257431', '454097'],
        'tikli' => ['446773', '446787', '444690'],
        'payel' => ['446724', '446704', '446723', '444648'],
        'nose' => ['444954', '446792', '446793'],
    ];

    /** gold item category code => kind */
    private const GOLD = [
        'ring' => 'ring', 'necklace' => 'necklace', 'bangle' => 'bangle', 'chain' => 'chain', 'earring' => 'earring',
        'pendant' => 'pendant', 'bracelet' => 'bracelet', 'nose-pin' => 'nose', 'other' => 'bridal',
    ];

    /** ornament category (as the demo command names them) => kind */
    private const ORNAMENT = [
        'ব্রাইডাল সেট' => 'bridal', 'কুন্দন সেট' => 'bridal', 'চোকার' => 'choker', 'জড়োয়া হার' => 'necklace', 'মুক্তার মালা' => 'pearl',
        'চুড়ি (জোড়া)' => 'bangle', 'বালা' => 'bangle', 'ঝুমকা' => 'jhumka', 'কানের দুল' => 'earring', 'টিকলি' => 'tikli', 'নথ' => 'nose',
        'পায়েল' => 'payel', 'আংটি' => 'ring', 'ব্রেসলেট' => 'bracelet', 'টায়রা ও সিঁথি' => 'tikli',
    ];

    public static function isDemo(Shop $shop): bool
    {
        return $shop->parent_shop_id === null && $shop->account_type === 'demo' && (bool) data_get($shop->settings, 'demo.is_demo');
    }

    /** Give every product of this demo business that has no picture one that suits it. Returns how many were given. */
    public static function fill(Shop $shop): int
    {
        if (! self::isDemo($shop)) {
            throw new \LogicException('Sample pictures are only ever added to a demo business.');
        }

        $stored = [];
        $path = function (string $kind, int $n) use ($shop, &$stored): string {
            $ids = self::LIBRARY[$kind] ?? self::LIBRARY['necklace'];
            $id = $ids[$n % count($ids)];

            return $stored[$id] ??= ProductPhoto::store((string) file_get_contents(resource_path("demo-photos/{$id}.jpg")), $shop->id, "sample-{$id}");
        };

        $given = 0;
        $seen = [];
        $items = DB::table('items as i')->join('item_categories as c', 'c.id', '=', 'i.category_id')
            ->where('i.business_id', $shop->id)->whereNull('i.photo_path')->orderBy('i.id')->get(['i.id', 'c.code']);
        foreach ($items as $item) {
            $kind = self::GOLD[$item->code] ?? 'necklace';
            $seen[$kind] = ($seen[$kind] ?? -1) + 1;
            ProductPhoto::assign('items', (int) $item->id, $shop->id, $path($kind, $seen[$kind]));
            $given++;
        }

        $seen = [];
        $products = DB::table('ornament_products')->where('business_id', $shop->id)->whereNull('photo_path')->orderBy('id')->get(['id', 'category']);
        foreach ($products as $p) {
            $kind = self::ORNAMENT[$p->category] ?? 'necklace';
            $seen[$kind] = ($seen[$kind] ?? -1) + 1;
            ProductPhoto::assign('ornament_products', (int) $p->id, $shop->id, $path($kind, $seen[$kind]));
            $given++;
        }

        return $given;
    }
}
