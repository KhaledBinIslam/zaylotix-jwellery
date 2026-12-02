<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Support\Activity;
use App\Support\Karigar\KarigarService;
use App\Support\Math\RoundingMode;
use App\Support\Mortgage\AllocationOrder;
use App\Support\Mortgage\DayCount;
use App\Support\Mortgage\InterestMethod;
use App\Support\Mortgage\MortgageService;
use App\Support\Sales\InvoiceService;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Per-shop settings.
 *
 * Business rules that vary per shop (VAT, rounding, rate approval, document layout …) live in
 * `shops.settings` (JSON) and are validated here against an explicit schema. IMPORTANT: there are
 * NO built-in legal or tax defaults. `pricing.vat_rate` is null until the shop (with its
 * accountant) sets it; an unset VAT means "no VAT line" on invoices, never an assumed rate.
 *
 * A branch reads its main shop's settings (see Shop::setting()), so settings are edited on the
 * main shop; editing from a branch is refused to avoid two diverging copies.
 */
class SettingController extends Controller
{
    /** 0 ≤ x < 100, at most 2 decimals (also satisfies OldGoldService::PERCENT). */
    private const PERCENT_BELOW_100 = '/^\d{1,2}(\.\d{1,2})?$/';

    /** 0 ≤ x ≤ 100, at most 4 decimals. */
    private const PERCENT_UP_TO_100 = '/^(100(\.0{1,4})?|\d{1,2}(\.\d{1,4})?)$/';

    /** Same shapes MortgageService accepts for a rate / a taka amount. */
    private const RATE = '/^\d{1,3}(\.\d{1,4})?$/';

    private const MONEY = '/^\d{1,14}(\.\d{1,2})?$/';

    private const TEXT_MAX = 5000;

    private const BOOLEAN_KEYS = ['inventory.require_adjust_approval'];

    private const TRIMMED_KEYS = ['inventory.tag_prefix', 'invoicing.number_prefix', 'mortgage.number_prefix', 'mortgage.agreement_text', 'mortgage.receipt_text', 'karigar.number_prefix'];

    /** Keys whose change is money- or legal-relevant: their audit rows are marked sensitive. */
    private const SENSITIVE_PREFIXES = ['pricing.', 'oldgold.', 'mortgage.', 'karigar.', 'invoicing.', 'invoice.prefix', 'inventory.require_adjust_approval', 'rates.'];

    public function edit()
    {
        $shop = Tenancy::shop();

        return Inertia::render('App/Settings/Index', [
            'shop' => $shop->toArrayForUser(Auth::guard('web')->user()),
            'settings' => $this->effectiveSettings($shop),
            'isBranch' => $shop->isBranch(),
        ]);
    }

    public function updateLang(Request $request)
    {
        $data = $request->validate(['lang' => ['required', Rule::in(['bn', 'en'])]]);

        Auth::guard('web')->user()->update(['lang' => $data['lang']]);

        return back();
    }

    public function updateBusinessInfo(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'area' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'website' => ['nullable', 'string', 'max:255'],
            'trade_license_no' => ['nullable', 'string', 'max:100'],
            'tin_no' => ['nullable', 'string', 'max:100'],
            'bin_no' => ['nullable', 'string', 'max:100'],
            'receipt_footer' => ['nullable', 'string', 'max:500'],
        ]);

        $shop = Tenancy::shop();
        $shop->update($data);
        Activity::log('settings.business', 'ব্যবসার তথ্য হালনাগাদ', $shop, ['fields' => array_keys($data)]);

        return back()->with('success', 'তথ্য সংরক্ষিত হয়েছে।');
    }

    /**
     * Validated, whitelisted settings sections. Anything not named here is ignored, so a crafted
     * request cannot plant arbitrary keys into the JSON.
     */
    public function updateSettings(Request $request)
    {
        $shop = Tenancy::shop();
        abort_if($shop->isBranch(), 422, 'সেটিংস মূল দোকান থেকে পরিবর্তন করুন — শাখা মূল দোকানের সেটিংস ব্যবহার করে।');

        $data = $request->validate([
            // pricing & tax — NO defaults: null means "not configured / do not apply"
            'pricing.vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'pricing.vat_base' => ['nullable', Rule::in(['all', 'making_and_wastage', 'making_only'])],
            'pricing.rounding_mode' => ['nullable', Rule::in(['half_up', 'half_even', 'down', 'up'])],
            'pricing.round_step' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            // rate governance
            'rates.require_approval' => ['nullable', 'boolean'],
            'rates.alert_change_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            // documents
            'invoice.prefix' => ['nullable', 'string', 'max:10', 'regex:/^[A-Za-z0-9\-]*$/'],
            'invoice.paper' => ['nullable', Rule::in(['a4', 'thermal80', 'thermal58'])],
            // inventory (read by InventorySettings)
            'inventory.tag_prefix' => ['nullable', 'string', 'max:12', 'regex:/^[A-Za-z0-9._-]*$/'],
            'inventory.require_adjust_approval' => ['nullable', 'boolean'],
            // invoicing (read by InvoiceService::prefix) — A–Z and 0–9 only
            'invoicing.number_prefix' => ['nullable', 'string', 'max:12', 'regex:/^[A-Z0-9]*$/'],
            // old gold (read by OldGoldService::shopDeduction) — 0 ≤ x < 100, at most 2 decimals
            'oldgold.deduction_percent' => ['nullable', 'string', 'regex:'.self::PERCENT_BELOW_100],
            // mortgage (read by MortgageService) — NO built-in rate/method: an unset method means "no default policy"
            'mortgage.default_policy' => ['nullable', 'array'],
            'mortgage.default_policy.method' => ['nullable', Rule::in(array_column(InterestMethod::cases(), 'value'))],
            'mortgage.default_policy.monthly_rate_percent' => ['nullable', 'string', 'regex:'.self::RATE,
                Rule::requiredIf(fn () => in_array($request->input('mortgage.default_policy.method'), ['simple_on_outstanding', 'flat_on_original'], true))],
            'mortgage.default_policy.fixed_monthly_amount' => ['nullable', 'string', 'regex:'.self::MONEY,
                Rule::requiredIf(fn () => $request->input('mortgage.default_policy.method') === 'fixed_per_month')],
            'mortgage.default_policy.day_count' => ['nullable', 'required_with:mortgage.default_policy.method', Rule::in(array_column(DayCount::cases(), 'value'))],
            'mortgage.default_policy.allocation' => ['nullable', 'required_with:mortgage.default_policy.method', Rule::in(array_column(AllocationOrder::cases(), 'value'))],
            'mortgage.default_policy.grace_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'mortgage.default_policy.minimum_charge_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'mortgage.default_policy.rounding_scale' => ['nullable', 'integer', 'min:0', 'max:8'],
            'mortgage.default_policy.rounding_mode' => ['nullable', Rule::in(array_column(RoundingMode::cases(), 'value'))],
            'mortgage.agreement_text' => ['nullable', 'string', 'max:'.self::TEXT_MAX],
            'mortgage.receipt_text' => ['nullable', 'string', 'max:'.self::TEXT_MAX],
            'mortgage.due_soon_days' => ['nullable', 'integer', 'min:1', 'max:60'],
            'mortgage.number_prefix' => ['nullable', 'string', 'max:12', 'regex:/^[A-Z0-9]*$/'],
            // karigar — optional; empty = no default wastage
            'karigar.default_wastage_percent' => ['nullable', 'string', 'regex:'.self::PERCENT_UP_TO_100],
            'karigar.number_prefix' => ['nullable', 'string', 'max:12', 'regex:/^[A-Z0-9]*$/'],
        ]);

        // the mortgage policy is replaced as one object (never half-merged), normalised to exact strings
        $policyGiven = Arr::has($data, 'mortgage.default_policy');
        $policy = $policyGiven ? $this->normalisePolicy((array) Arr::get($data, 'mortgage.default_policy')) : null;
        Arr::forget($data, 'mortgage.default_policy');

        $before = $shop->settings ?? [];
        $merged = $before;
        $touched = [];
        foreach (Arr::dot($data) as $key => $value) {
            // numeric settings are stored as STRINGS: they feed exact Decimal arithmetic (VAT, rounding step,
            // alert %), which refuses floats, and a JSON round-trip would otherwise turn "7.50" into 7.5
            if ($value === '') {
                $value = null;
            } elseif (in_array($key, self::BOOLEAN_KEYS, true)) {
                $value = $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN);
            } elseif (is_numeric($value) && ! is_bool($value) && $key !== 'rates.require_approval') {
                $value = (string) $value;
            }
            if (in_array($key, self::TRIMMED_KEYS, true) && is_string($value)) {
                $value = trim($value) === '' ? null : $value;
            }
            Arr::set($merged, $key, $value);
            $touched[] = $key;
        }
        if ($policyGiven) {
            Arr::set($merged, 'mortgage.default_policy', $policy);
            $touched[] = 'mortgage.default_policy';
        }
        $shop->update(['settings' => $merged]);

        // every settings change is audited with before/after of the touched keys only;
        // money/legal keys make the row sensitive
        $changed = [];
        $sensitive = false;
        foreach ($touched as $key) {
            $from = Arr::get($before, $key);
            $to = Arr::get($merged, $key);
            $changed[$key] = ['from' => $from, 'to' => $to];
            if ($from !== $to && Str::startsWith($key, self::SENSITIVE_PREFIXES)) {
                $sensitive = true;
            }
        }
        Activity::log('settings.update', 'সেটিংস পরিবর্তন', $shop, ['changes' => $changed], sensitive: $sensitive);

        return back()->with('success', 'সেটিংস সংরক্ষিত হয়েছে।');
    }

    public function updateLogo(Request $request)
    {
        $request->validate(['logo' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048']]);

        $shop = Tenancy::shop();
        $path = $request->file('logo')->store('shop-logos', 'public');

        if ($shop->logo_path) {
            Storage::disk('public')->delete($shop->logo_path);
        }
        $shop->update(['logo_path' => $path]);

        return back()->with('success', 'লোগো আপডেট হয়েছে।');
    }

    /** Stored settings plus the keys the UI renders, each explicitly null when unset (never an assumed value). */
    private function effectiveSettings(Shop $shop): array
    {
        return [
            'pricing' => [
                'vat_rate' => $shop->setting('pricing.vat_rate'),
                'vat_base' => $shop->setting('pricing.vat_base'),
                'rounding_mode' => $shop->setting('pricing.rounding_mode', 'half_up'),
                'round_step' => $shop->setting('pricing.round_step'),
            ],
            'rates' => [
                'require_approval' => (bool) $shop->setting('rates.require_approval', true),
                'alert_change_percent' => $shop->setting('rates.alert_change_percent'),
            ],
            'invoice' => [
                'prefix' => $shop->setting('invoice.prefix', 'INV'),
                'paper' => $shop->setting('invoice.paper', 'a4'),
            ],
            'inventory' => [
                'tag_prefix' => $this->str($shop->setting('inventory.tag_prefix')),
                'require_adjust_approval' => filter_var($shop->setting('inventory.require_adjust_approval', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true,
            ],
            'invoicing' => [
                'number_prefix' => $this->str($shop->setting(InvoiceService::NUMBER_PREFIX_SETTING)),
                'default_prefix' => InvoiceService::DEFAULT_PREFIX,
            ],
            'oldgold' => [
                'deduction_percent' => $this->str($shop->setting('oldgold.deduction_percent')),
            ],
            'mortgage' => [
                'default_policy' => $this->policyForForm((array) $shop->setting('mortgage.default_policy', [])),
                'agreement_text' => $this->str($shop->setting('mortgage.agreement_text')),
                'receipt_text' => $this->str($shop->setting('mortgage.receipt_text')),
                'due_soon_days' => $this->str($shop->setting('mortgage.due_soon_days')),
                'effective_due_soon_days' => MortgageService::dueSoonDays($shop),
                'number_prefix' => $this->str($shop->setting('mortgage.number_prefix')),
                'default_prefix' => MortgageService::DEFAULT_PREFIX,
                'text_max' => self::TEXT_MAX,
            ],
            'karigar' => [
                'default_wastage_percent' => $this->str($shop->setting('karigar.default_wastage_percent')),
                'number_prefix' => $this->str($shop->setting('karigar.number_prefix')),
                'default_prefix' => KarigarService::DEFAULT_PREFIX,
            ],
        ];
    }

    private function str(mixed $v): ?string
    {
        return is_scalar($v) && ! is_bool($v) && trim((string) $v) !== '' ? (string) $v : null;
    }

    /** @param  array<string, mixed>  $d */
    private function policyForForm(array $d): array
    {
        return [
            'method' => $this->str($d['method'] ?? null),
            'monthly_rate_percent' => $this->str($d['monthly_rate_percent'] ?? null),
            'fixed_monthly_amount' => $this->str($d['fixed_monthly_amount'] ?? null),
            'day_count' => $this->str($d['day_count'] ?? null),
            'allocation' => $this->str($d['allocation'] ?? null),
            'grace_days' => $this->str($d['grace_days'] ?? null),
            'minimum_charge_days' => $this->str($d['minimum_charge_days'] ?? null),
            'rounding_scale' => $this->str($d['rounding_scale'] ?? null),
            'rounding_mode' => $this->str($d['rounding_mode'] ?? null),
        ];
    }

    /**
     * The stored default policy: null when no method is chosen (nothing is invented); otherwise only the
     * field matching the method is kept, numbers are exact strings and capitalisation is always "none"
     * (monthly capitalisation is legally sensitive and is not offered as a default).
     *
     * @param  array<string, mixed>  $p
     */
    private function normalisePolicy(array $p): ?array
    {
        $method = $p['method'] ?? null;
        if ($method === null || $method === '') {
            return null;
        }
        $s = fn (string $k, ?string $fallback = null) => isset($p[$k]) && $p[$k] !== '' ? (string) $p[$k] : $fallback;
        $fixed = $method === InterestMethod::FixedPerMonth->value;

        return [
            'method' => $method,
            'monthly_rate_percent' => $fixed ? null : $s('monthly_rate_percent'),
            'fixed_monthly_amount' => $fixed ? $s('fixed_monthly_amount') : null,
            'day_count' => $s('day_count'),
            'allocation' => $s('allocation'),
            'grace_days' => $s('grace_days', '0'),
            'minimum_charge_days' => $s('minimum_charge_days', '0'),
            'capitalization' => 'none',
            'rounding_scale' => $s('rounding_scale', '2'),
            'rounding_mode' => $s('rounding_mode', RoundingMode::HalfUp->value),
        ];
    }
}
