<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * A jewellery BUSINESS (a main shop) or one of its BRANCHES.
 *
 * Tenancy model (see docs/jewellery/01_AUDIT_AND_PLAN.md, D1):
 *  - A main shop has parent_shop_id = null and is the tenant root.
 *  - A branch is a child row (parent_shop_id = the main shop). Branches share the
 *    business's customers, ledgers, rates and accounts (business-scoped data) but
 *    hold their own stock and cash drawer (branch-scoped data).
 *  - Isolation boundary = the business root: a business can never see another
 *    business's rows (App\Models\Scopes\BusinessScope / TenantScope are fail-closed).
 *
 * Shop itself is NOT tenant-scoped (it *is* the tenant) — access control happens
 * via ShopPolicy (an owner sees only their own business; the admin guard sees all).
 *
 * Business rules that vary per shop and must NOT be hard-coded (VAT, rounding,
 * mortgage interest defaults, rate approval…) live in the `settings` JSON and are
 * read with setting(); there are deliberately no built-in legal/tax defaults.
 */
class Shop extends Model
{
    protected $fillable = [
        'parent_shop_id', 'brought_by_ambassador_id', 'billing_follows_parent',
        'name', 'name_en', 'owner_name', 'phone', 'email', 'website', 'address', 'area',
        'logo_path', 'trade_license_no', 'tin_no', 'bin_no', 'receipt_footer',
        'lang', 'plan', 'account_type', 'monthly_fee', 'staff_limit', 'status',
        'subscription_start', 'subscription_expiry', 'onboarded_at', 'settings',
    ];

    protected $appends = ['logo_url'];

    protected function casts(): array
    {
        return [
            'billing_follows_parent' => 'boolean',
            'settings' => 'array',
            'subscription_start' => 'date:Y-m-d',
            'subscription_expiry' => 'date:Y-m-d',
            'monthly_fee' => 'decimal:2',
            'onboarded_at' => 'datetime',
        ];
    }

    // ------------------------------------------------------------------ settings

    /** Dot-notation read from the per-shop settings JSON, e.g. setting('pricing.vat.rate'). A branch inherits its main shop's settings. */
    public function setting(string $key, mixed $default = null): mixed
    {
        $own = Arr::get($this->settings ?? [], $key);
        if ($own !== null) {
            return $own;
        }

        if ($this->parent_shop_id) {
            return Arr::get(($this->parentShop?->settings) ?? [], $key, $default);
        }

        return $default;
    }

    // ------------------------------------------------------------------ business / branch structure

    /** Id of the tenant root: this shop's own id for a main shop, its parent's id for a branch. */
    public function businessRootId(): int
    {
        return (int) ($this->parent_shop_id ?? $this->id);
    }

    public function isBranch(): bool
    {
        return $this->parent_shop_id !== null;
    }

    /** Null for a main shop — set for a branch, pointing at its business's main shop. */
    public function parentShop()
    {
        return $this->belongsTo(Shop::class, 'parent_shop_id');
    }

    /** Branches of this (main) shop — empty unless branches were created under it. */
    public function branches()
    {
        return $this->hasMany(Shop::class, 'parent_shop_id');
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function owner()
    {
        return $this->hasOne(User::class)->where('role', 'owner');
    }

    // ------------------------------------------------------------------ financial history

    /**
     * Has this business (or any of its branches) recorded anything that must never be erased?
     * Checked against every table named in config('zaylotix.history_tables') that exists yet. A
     * business with such history can be deactivated but never deleted.
     */
    public function hasFinancialHistory(): bool
    {
        $ids = static::withoutGlobalScopes()->where('id', $this->id)->orWhere('parent_shop_id', $this->id)->pluck('id');

        foreach ((array) config('zaylotix.history_tables', []) as $table => $columns) {
            if (! \Illuminate\Support\Facades\Schema::hasTable($table)) {
                continue;
            }

            foreach ((array) $columns as $column) {
                if (\Illuminate\Support\Facades\DB::table($table)->whereIn($column, $ids)->exists()) {
                    return true;
                }
            }
        }

        return false;
    }

    // ------------------------------------------------------------------ subscription / billing

    /**
     * Opt-in: a branch flagged billing_follows_parent shares one combined
     * subscription with its main shop; every other branch bills independently.
     */
    public function subscriptionShop(): self
    {
        return ($this->parent_shop_id && $this->billing_follows_parent) ? ($this->parentShop ?? $this) : $this;
    }

    public function subscriptionPayments()
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    public function isActive(): bool
    {
        $shop = $this->subscriptionShop();

        if ($shop->status !== 'active') {
            return false;
        }

        if (static::expiryHasPassed($shop->subscription_expiry)) {
            return false;
        }

        return true;
    }

    /**
     * A subscription runs THROUGH its expiry date: a business whose subscription ends today is still active today
     * and is switched off from tomorrow. `subscription_expiry` is a calendar date with no time of day, so comparing
     * it with now() (as the inherited code did) made midnight at the START of the expiry day the deadline — the
     * shop was locked out a day early, while the nightly expire job, the reminders and the "0 days left" display all
     * treated that day as still valid.
     */
    public static function expiryHasPassed(\DateTimeInterface|string|null $expiry): bool
    {
        if ($expiry === null || $expiry === '') {
            return false;
        }

        $date = $expiry instanceof \DateTimeInterface ? Carbon::instance($expiry) : Carbon::parse($expiry);

        return $date->startOfDay()->lt(Carbon::today());
    }

    public function daysLeft(): ?int
    {
        $shop = $this->subscriptionShop();

        if (! $shop->subscription_expiry) {
            return null;
        }

        return now()->startOfDay()->diffInDays($shop->subscription_expiry->startOfDay(), false);
    }

    /** Demo/trial/internal shops exist on the platform but are not paying customers — revenue figures use this scope. */
    public function scopePaidAccounts($query)
    {
        return $query->where('account_type', 'paid');
    }

    // ------------------------------------------------------------------ ambassadors (platform sales agents)

    /** Credited with bringing this shop onto the platform (one-time bonus) — may differ from who is currently assigned (recurring %). */
    public function broughtByAmbassador()
    {
        return $this->belongsTo(Ambassador::class, 'brought_by_ambassador_id');
    }

    public function ambassadorAssignments()
    {
        return $this->hasMany(AmbassadorShopAssignment::class);
    }

    /** The ambassador currently responsible for this shop's recurring commission, if any. */
    public function currentAmbassador(): ?Ambassador
    {
        $assignment = $this->ambassadorAssignments()->whereNull('unassigned_at')->with('ambassador')->first();

        return $assignment?->ambassador;
    }

    // ------------------------------------------------------------------ feature flags

    public function features(): BelongsToMany
    {
        return $this->belongsToMany(Feature::class, 'shop_features');
    }

    /** The single source of truth for "can this shop use capability X" — server-side gate AND the `features` prop shared to the UI. */
    public function hasFeature(string $key): bool
    {
        return $this->featureKeys()->contains($key);
    }

    /** `$this->features` (the relation PROPERTY) so Eloquent caches it on the instance for the rest of the request. */
    public function featureKeys(): Collection
    {
        return $this->features->pluck('key');
    }

    // ------------------------------------------------------------------ presentation

    /**
     * What may be handed to Inertia for a given viewer. The subscription fee is
     * owner-only: a salesperson must not read it out of the page's JSON.
     */
    public function toArrayForUser(?User $user): array
    {
        $data = $this->toArray();

        if (! $user || ! $user->isOwner()) {
            unset($data['monthly_fee']);
        }

        // a branch billed with its parent shows the parent's expiry — the one actually enforced by isActive()
        $data['subscription_expiry'] = $this->subscriptionShop()->subscription_expiry?->toDateString();

        // a demo business (zaylotix:demo:create) shows a permanent "sample data, not market rates" banner; a branch inherits it
        $data['is_demo'] = (bool) $this->setting('demo.is_demo', false);

        return $data;
    }

    protected function logoUrl(): Attribute
    {
        return Attribute::get(fn () => $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null);
    }
}
