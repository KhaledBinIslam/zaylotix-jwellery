<?php

namespace App\Support\Inventory;

use App\Support\Gold\Weight;
use App\Support\Math\Decimal;

/** A stored weight as a screen receives it: exact grams string plus the jeweller's words (bhori/ana/ratti/point) in both languages. */
final class WeightView
{
    private function __construct()
    {
    }

    /** @return array{grams: string, text_bn: string, text_en: string} */
    public static function of(mixed $grams): array
    {
        $g = Decimal::of($grams === null || $grams === '' ? '0' : $grams);
        $w = Weight::fromGrams($g);

        return ['grams' => $g->toString(), 'text_bn' => $w->format('bn'), 'text_en' => $w->format('en')];
    }
}
