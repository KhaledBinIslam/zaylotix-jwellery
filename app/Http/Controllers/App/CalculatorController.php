<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Purity as PurityModel;
use App\Support\Gold\Pricing\Discount;
use App\Support\Gold\Pricing\GoldPriceCalculator;
use App\Support\Gold\Pricing\MakingCharge;
use App\Support\Gold\Pricing\PriceRequest;
use App\Support\Gold\Pricing\Wastage;
use App\Support\Gold\RateBook;
use App\Support\Gold\ShopPricing;
use App\Support\Gold\ShopPricingException;
use App\Support\Gold\Weight;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * Gold weight & price calculator (Module 3).
 *
 * ALL arithmetic happens on the server with exact decimals (App\Support\Gold\Pricing); the browser only sends
 * what the user typed and renders what comes back — no JavaScript number ever touches a weight or a price.
 * The shop's own VAT/rounding settings apply; the rate is the current APPROVED rate for the purity (branch-aware),
 * or a rate typed by hand, which is clearly labelled as manual in the result.
 */
class CalculatorController extends Controller
{
    public function index()
    {
        $shop = Tenancy::shop();
        $branchId = $shop->isBranch() ? $shop->id : null;

        $purities = PurityModel::where('is_active', true)->whereNotNull('fineness')->orderBy('sort')->get()->map(function (PurityModel $p) use ($branchId) {
            $rate = RateBook::current($p, $branchId);

            return [
                'id' => $p->id, 'code' => $p->code, 'label_bn' => $p->label_bn, 'label_en' => $p->label_en, 'metal' => $p->metal,
                'rate' => $rate ? ['per_bhori' => $rate->rate_per_bhori, 'per_gram' => RateBook::perGram($rate->rate_per_bhori), 'effective_at' => $rate->effective_at->format('d M Y, h:i A')] : null,
            ];
        });

        return Inertia::render('App/Calculator/Index', [
            'purities' => $purities,
            'tax' => ['configured' => $shop->setting('pricing.vat_rate') !== null && $shop->setting('pricing.vat_rate') !== '', 'rate' => $shop->setting('pricing.vat_rate'), 'base' => $shop->setting('pricing.vat_base')],
            'rounding' => ['mode' => $shop->setting('pricing.rounding_mode', 'half_up'), 'step' => $shop->setting('pricing.round_step')],
        ]);
    }

    public function quote(Request $request)
    {
        // NOTE: Laravel excludes nested keys that have no rule of their own from validated(), so every nested weight and
        // amount field is given a rule here AND is read from the raw input below. (An earlier version read
        // $data['gross'] and silently priced every weight as zero.) Numeric fields are validated by the exact
        // Decimal parser inside ShopPricing / the pricing library, which refuses anything that is not a number.
        $data = $request->validate([
            'purity_id' => ['required', 'integer'],
            'rate_per_bhori' => ['nullable', 'max:20'],
            'gross' => ['required', 'array'],
            'gross.mode' => ['nullable', Rule::in(['gram', 'traditional'])],
            'gross.*' => ['nullable', 'max:20'],
            'stone' => ['nullable', 'array'],
            'stone.mode' => ['nullable', Rule::in(['gram', 'traditional'])],
            'stone.*' => ['nullable', 'max:20'],
            'wastage' => ['nullable', 'array'],
            'wastage.type' => ['nullable', Rule::in(['none', 'percent', 'grams'])],
            'wastage.value' => ['nullable', 'max:20'],
            'making' => ['nullable', 'array'],
            'making.type' => ['nullable', Rule::in(['none', 'per_gram', 'per_bhori', 'fixed', 'percent_of_gold'])],
            'making.value' => ['nullable', 'max:20'],
            'discount' => ['nullable', 'array'],
            'discount.type' => ['nullable', Rule::in(['none', 'fixed', 'percent'])],
            'discount.value' => ['nullable', 'max:20'],
            'stone_charge' => ['nullable', 'max:20'],
        ]);

        $shop = Tenancy::shop();
        $purity = PurityModel::where('is_active', true)->find($data['purity_id']);
        if (! $purity || ! $purity->isConfigured()) {
            return $this->fail('এই পিউরিটির বিশুদ্ধতার অনুপাত (fineness) নির্ধারণ করা নেই। রেট ▸ পিউরিটি থেকে ঠিক করুন।');
        }

        try {
            // the rate: typed by hand (an estimate) or the current approved rate for this purity and branch
            // blank = "use the current approved rate"; anything typed (even 0, which is then refused) is a manual rate
            $manual = isset($data['rate_per_bhori']) && is_scalar($data['rate_per_bhori']) && trim((string) $data['rate_per_bhori']) !== '';
            $current = RateBook::current($purity, $shop->isBranch() ? $shop->id : null);
            if (! $manual && ! $current) {
                return $this->fail('এই পিউরিটির কোনো অনুমোদিত রেট নেই। রেট পেজে রেট দিন, অথবা এখানে হাতে রেট লিখুন।');
            }
            $rate = $manual ? ShopPricing::clean($data['rate_per_bhori']) : $current->rate_per_bhori;

            $gross = ShopPricing::weight((array) $request->input('gross', []));
            $stone = ShopPricing::weight((array) $request->input('stone', []));

            $price = GoldPriceCalculator::quote(new PriceRequest(
                grossWeight: $gross,
                purity: $purity->toValue(),
                ratePerBhori: $rate,
                stoneWeight: $stone,
                wastage: $this->wastage($request),
                makingCharge: $this->making($request),
                stoneCharge: ShopPricing::clean($data['stone_charge'] ?? null),
                discount: $this->discount($request),
                taxPolicy: ShopPricing::taxPolicy($shop),
                roundingPolicy: ShopPricing::rounding($shop),
            ));
        } catch (ShopPricingException $e) {
            return $this->fail($e->getMessage());
        } catch (InvalidArgumentException $e) {
            return $this->fail('হিসাবের তথ্য সঠিক নয়: '.$this->friendly($e->getMessage()));
        }

        return response()->json([
            'breakdown' => $price->toArray(),
            'weights' => [
                'gross' => $this->weightView($price->grossWeight),
                'stone' => $this->weightView($price->stoneWeight),
                'net' => $this->weightView($price->netWeight),
                'billable' => $this->weightView($price->billableWeight),
                'fine' => $this->weightView($price->fineWeight),
            ],
            'rate' => [
                'per_bhori' => $price->ratePerBhori->toString(),
                'per_gram' => RateBook::perGram($price->ratePerBhori->toString()),
                'manual' => $manual,
                'effective_at' => (! $manual && $current) ? $current->effective_at->format('d M Y, h:i A') : null,
            ],
            'tax' => ['configured' => $shop->setting('pricing.vat_rate') !== null && $shop->setting('pricing.vat_rate') !== ''],
        ]);
    }

    // ------------------------------------------------------------------ input mapping

    private function wastage(Request $r): Wastage
    {
        $v = ShopPricing::clean($r->input('wastage.value'));

        return match ($r->input('wastage.type', 'none')) {
            'percent' => Wastage::percent($v),
            'grams' => Wastage::grams($v),
            default => Wastage::none(),
        };
    }

    private function making(Request $r): MakingCharge
    {
        $v = ShopPricing::clean($r->input('making.value'));

        return match ($r->input('making.type', 'none')) {
            'per_gram' => MakingCharge::perGram($v),
            'per_bhori' => MakingCharge::perBhori($v),
            'fixed' => MakingCharge::fixed($v),
            'percent_of_gold' => MakingCharge::percentOfGold($v),
            default => MakingCharge::none(),
        };
    }

    private function discount(Request $r): Discount
    {
        $v = ShopPricing::clean($r->input('discount.value'));

        return match ($r->input('discount.type', 'none')) {
            'fixed' => Discount::fixed($v),
            'percent' => Discount::percent($v),
            default => Discount::none(),
        };
    }

    /** Grams exactly as computed, plus the jeweller's notation (ভরি/আনা/রতি/পয়েন্ট) in both languages. */
    private function weightView(Weight $w): array
    {
        return [
            'grams' => $w->grams()->toString(),
            'bhori' => $w->bhori(4)->toString(),
            'text_bn' => $w->format('bn'),
            'text_en' => $w->format('en'),
        ];
    }

    private function fail(string $message)
    {
        return response()->json(['message' => $message], 422);
    }

    /** Library messages are developer-facing English; show a short, safe summary instead of leaking internals. */
    private function friendly(string $m): string
    {
        return match (true) {
            str_contains($m, 'stone') && str_contains($m, 'gross') => 'পাথরের ওজন মোট ওজনের বেশি হতে পারে না।',
            str_contains($m, 'discount') => 'ডিসকাউন্ট মোট মূল্যের বেশি হতে পারে না।',
            str_contains($m, 'rate') => 'রেট শূন্যের বেশি হতে হবে।',
            default => 'সংখ্যাগুলো আবার দেখে নিন।',
        };
    }
}
