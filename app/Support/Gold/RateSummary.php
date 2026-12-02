<?php

namespace App\Support\Gold;

use App\Models\Purity;
use App\Support\Tenancy;

/**
 * What the rate book looks like right now, shaped for the places that show it at a glance: the rate chip in the top
 * bar of every page and the rate tiles on the owner's home page.
 *
 * Only REAL, APPROVED rates appear. A purity that is inactive, has no fineness configured, or has no approved rate
 * yet is simply absent — nothing is ever guessed, defaulted or shown as zero. Values stay exact decimal strings; the
 * browser formats them (lakh grouping, Bangla digits) so no float ever touches a rate.
 *
 * Scope: a branch sees its own override if it has one that is currently the newest, otherwise the business-wide rate
 * (the same rule the Rates page and the calculator use, via RateBook::current).
 */
class RateSummary
{
    /**
     * @return list<array{purity: Purity, rate: \App\Models\GoldRate}> in the shop's own purity order
     */
    private static function currentRates(): array
    {
        $shop = Tenancy::shop();
        if (! $shop) {
            return [];
        }

        $branchId = $shop->isBranch() ? $shop->id : null;
        $out = [];

        foreach (Purity::where('is_active', true)->orderBy('sort')->orderBy('id')->get() as $purity) {
            if (! $purity->isConfigured()) {
                continue;
            }
            $rate = RateBook::current($purity, $branchId);
            if ($rate) {
                $out[] = ['purity' => $purity, 'rate' => $rate];
            }
        }

        return $out;
    }

    /**
     * One headline rate for the top bar: the first purity (in the shop's order) that has an approved rate.
     *
     * @return array{label_bn: string, label_en: string, rate: string, updated: string}|null
     */
    public static function chip(): ?array
    {
        $first = self::currentRates()[0] ?? null;
        if (! $first) {
            return null;
        }

        return [
            'label_bn' => $first['purity']->label_bn,
            'label_en' => $first['purity']->label_en,
            'rate' => (string) $first['rate']->rate_per_bhori,
            'updated' => $first['rate']->effective_at->format('d M Y, h:i A'),
        ];
    }

    /**
     * One tile per purity that has an approved rate, in the shape DashboardWidgets expects.
     *
     * @return list<array<string, mixed>>
     */
    public static function tiles(): array
    {
        $tiles = [];

        foreach (self::currentRates() as ['purity' => $purity, 'rate' => $rate]) {
            $change = RateBook::change($rate);

            $tiles[] = [
                'key' => 'rate.'.$purity->code,
                'label_bn' => $purity->label_bn,
                'label_en' => $purity->label_en,
                'value' => (string) $rate->rate_per_bhori,
                'format' => 'money',
                'sub' => ['key' => 'home.rate.sub', 'params' => ['time' => $rate->effective_at->format('d M, h:i A')]],
                'trend' => $change ? ['direction' => $change['direction'], 'percent' => $change['percent']] : null,
            ];
        }

        return $tiles;
    }
}
