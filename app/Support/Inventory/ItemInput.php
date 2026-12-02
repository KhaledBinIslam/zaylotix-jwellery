<?php

namespace App\Support\Inventory;

use App\Support\Gold\ShopPricing;
use App\Support\Gold\ShopPricingException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Turns what a form posted (WeightInput objects, nested making/wastage) into the plain string attributes StockService takes. */
final class ItemInput
{
    /** A WeightInput object → exact grams (5 decimals) as a string. */
    public static function grams(mixed $input, string $field): string
    {
        try {
            return ShopPricing::weight((array) $input)->toDatabase();
        } catch (ShopPricingException $e) {
            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }
    }

    /** @return array<string,mixed> */
    public static function receive(Request $r): array
    {
        $a = [
            'category_id' => $r->input('category_id'),
            'purity_id' => $r->input('purity_id'),
            'gross_weight' => self::grams($r->input('gross', []), 'gross_weight'),
            'stone_weight' => self::grams($r->input('stone', []), 'stone_weight'),
            'stone_charge' => $r->input('stone_charge'),
            'cost_price' => $r->input('cost_price'),
            // 'karigar' is never accepted from a form: StockService refuses it unless KarigarService calls
            'source' => $r->input('source'),
            'paid_with' => $r->input('source') === 'purchase' ? $r->input('paid_with') : null,
            'supplier_party_id' => $r->input('source') === 'purchase' ? $r->input('supplier_party_id') : null,
        ];

        return $a + self::descriptive($r);
    }

    /** Fields shared by receive and update. @return array<string,mixed> */
    public static function descriptive(Request $r): array
    {
        $a = [];
        foreach (['name_bn', 'name_en', 'design_no', 'barcode', 'notes'] as $k) {
            if ($r->has($k)) {
                $a[$k] = $r->input($k);
            }
        }
        foreach (['making', 'wastage'] as $k) {
            if ($r->has($k)) {
                $a["{$k}_type"] = $r->input("{$k}.type", 'none');
                $a["{$k}_value"] = $r->input("{$k}.value");
            }
        }

        return $a;
    }
}
