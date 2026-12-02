<?php

namespace App\Support\Gold;

use App\Models\Shop;
use App\Support\Gold\Pricing\TaxBase;
use App\Support\Gold\Pricing\TaxPolicy;
use App\Support\Gold\Pricing\RoundingPolicy;
use App\Support\Math\Decimal;
use App\Support\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Turns a shop's SETTINGS and a form's raw input into the exact value objects the pricing library takes.
 * The single place where "this shop's VAT / rounding rules" are read, so the calculator, POS, invoices and
 * quotations can never disagree.
 *
 * Nothing here assumes a legal rule: no VAT unless the shop configured a rate, and a configured rate without a
 * chosen base is refused rather than guessed.
 */
final class ShopPricing
{
    public static function taxPolicy(Shop $shop): TaxPolicy
    {
        $rate = $shop->setting('pricing.vat_rate');
        $rate = ($rate === null || $rate === '') ? null : (string) $rate;

        if ($rate === null) {
            return TaxPolicy::none();
        }

        $base = $shop->setting('pricing.vat_base');
        if (! $base) {
            throw new ShopPricingException('ভ্যাটের হার দেওয়া আছে কিন্তু ভ্যাট কোন অংশের উপর হবে তা নির্বাচন করা নেই। সেটিংস ▸ মূল্য ও কর থেকে ঠিক করুন।');
        }

        return TaxPolicy::exclusive($rate, TaxBase::from($base));
    }

    public static function rounding(Shop $shop): RoundingPolicy
    {
        $mode = match ($shop->setting('pricing.rounding_mode', 'half_up')) {
            'half_even' => RoundingMode::HalfEven,
            'down' => RoundingMode::Down,
            'up' => RoundingMode::Up,
            default => RoundingMode::HalfUp,
        };

        $step = $shop->setting('pricing.round_step');
        $step = ($step === null || $step === '') ? null : (string) $step;
        if ($step !== null && Decimal::of($step)->isZero()) {
            $step = null;
        }

        return new RoundingPolicy(2, $mode, $step, $mode);
    }

    /**
     * A weight from form input: either plain grams, or the jeweller's bhori / ana / ratti / point.
     *
     * @param  array{mode?: string, gram?: mixed, bhori?: mixed, ana?: mixed, ratti?: mixed, point?: mixed}  $in
     */
    public static function weight(array $in): Weight
    {
        $v = fn (string $k) => self::clean($in[$k] ?? null);

        try {
            if (($in['mode'] ?? 'gram') === 'traditional') {
                return Weight::fromBhoriAnaRattiPoint($v('bhori'), $v('ana'), $v('ratti'), $v('point'));
            }

            return Weight::fromGrams($v('gram'));
        } catch (InvalidArgumentException) {
            throw new ShopPricingException('ওজন একটি সঠিক সংখ্যা হতে হবে (ঋণাত্মক নয়)।');
        }
    }

    /**
     * Blank/null → "0"; numbers become strings (Decimal refuses floats on purpose). Anything that is not a
     * scalar (an array or object smuggled into a numeric field) is refused outright.
     */
    public static function clean(mixed $value): string
    {
        if ($value === null) {
            return '0';
        }
        if (! is_scalar($value) || is_bool($value)) {
            throw new ShopPricingException('সংখ্যার ঘরে সঠিক সংখ্যা লিখুন।');
        }
        $s = trim((string) $value);

        return $s === '' ? '0' : $s;
    }
}
