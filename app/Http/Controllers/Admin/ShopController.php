<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreShopRequest;
use App\Http\Requests\Admin\UpdateShopRequest;
use App\Models\Feature;
use App\Models\Shop;
use App\Support\AdminActivity;
use App\Support\Security\PasswordPolicy;
use App\Support\ShopProvisioner;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ShopController extends Controller
{
    public function index()
    {
        $shops = Shop::withCount(['users'])
            ->orderByDesc('id')
            ->get()
            ->map(fn (Shop $shop) => [
                'id' => $shop->id,
                'name' => $shop->name,
                'phone' => $shop->phone,
                'parent_shop_id' => $shop->parent_shop_id,
                'plan' => $shop->plan,
                'account_type' => $shop->account_type,
                'monthly_fee' => $shop->monthly_fee, // exact decimal string ("1500.00"), never a float
                'users_count' => $shop->users_count,
                'status' => $shop->status,
                // effective (resolved) value — a billing_follows_parent branch
                // shows its parent's own expiry here, not its own unused column
                'subscription_expiry' => $shop->subscriptionShop()->subscription_expiry?->toDateString(),
                'days_left' => $shop->daysLeft(),
                'is_active' => $shop->isActive(),
                'created_at' => $shop->created_at->toDateString(),
            ]);

        return Inertia::render('Admin/Shops/Index', ['shops' => $shops]);
    }

    public function create()
    {
        return Inertia::render('Admin/Shops/Create', [
            'features' => Feature::where('is_active', true)->orderBy('category')->get(),
        ]);
    }

    public function store(StoreShopRequest $request)
    {
        $data = $request->validated();

        $shop = ShopProvisioner::provision(
            shopAttrs: [
                'name' => $data['name'],
                'name_en' => $data['name_en'] ?? $data['name'],
                'phone' => $data['phone'],
                'area' => $data['area'] ?? null,
                'address' => $data['address'] ?? null,
                'owner_name' => $data['owner_name'] ?? null,
                'lang' => $data['lang'],
                'plan' => $data['plan'],
                'account_type' => $data['account_type'] ?? 'paid',
                'monthly_fee' => $data['monthly_fee'] ?? null,
                'staff_limit' => $data['staff_limit'] ?? null,
                'status' => 'active',
                'subscription_start' => $data['subscription_start'],
                'subscription_expiry' => $data['subscription_expiry'],
            ],
            ownerName: $data['owner_name'] ?? $data['name'],
            ownerPhone: $data['phone'],
            ownerEmail: null,
            ownerPassword: $data['owner_password'],
            featureKeys: $data['features'] ?? [],
        );

        AdminActivity::log('shop.create', "Created shop '{$shop->name}'.", $shop);

        return redirect()->route('admin.shops.index')->with('success', "Shop '{$shop->name}' created.");
    }

    public function edit(Shop $shop)
    {
        // Ambassador tracking is super-admin-only -- a 'support' admin editing a
        // shop never even receives this data, not just a hidden section.
        $isSuperAdmin = Auth::guard('admin')->user()?->isSuperAdmin();

        return Inertia::render('Admin/Shops/Edit', [
            'shop' => $shop,
            'features' => Feature::where('is_active', true)->orderBy('category')->get(),
            'shopFeatureKeys' => $shop->featureKeys(),
            // only a main shop (parent_shop_id null) can have branches of
            // its own -- a branch's edit page just never shows this section
            'branches' => $shop->parent_shop_id ? null : $shop->branches()->get(['id', 'name', 'area', 'status', 'created_at']),
            // only meaningful for a branch — lets the edit form show
            // "follows <parent>'s subscription, expires <date>" instead of
            // a stale, no-longer-consulted date field when the checkbox is on
            'parentShopInfo' => $shop->parentShop ? [
                'id' => $shop->parentShop->id,
                'name' => $shop->parentShop->name,
                'subscription_expiry' => $shop->parentShop->subscription_expiry?->toDateString(),
            ] : null,
            'ambassadors' => $isSuperAdmin ? \App\Models\Ambassador::where('status', 'active')->orderBy('name')->get(['id', 'name', 'employee_id']) : null,
            'currentAmbassadorId' => $isSuperAdmin ? $shop->currentAmbassador()?->id : null,
            'isSuperAdmin' => $isSuperAdmin,
            // owner's own login phone/email — never the password itself
            // (User::$hidden already strips it, this is belt-and-suspenders
            // since a super admin can only ever SET a new one below, never
            // read the existing one)
            'owner' => $shop->owner()->first(['id', 'name', 'phone', 'email']),
        ]);
    }

    public function update(UpdateShopRequest $request, Shop $shop)
    {
        $data = $request->validated();
        $featureKeys = $data['features'] ?? [];
        unset($data['features']);
        $data['account_type'] ??= $shop->account_type;

        // same "Active should actually mean active" fix as toggleStatus()
        // — picking Active in this form's dropdown without also moving the
        // expiry date saves fine but the shop keeps showing Inactive,
        // since Shop::isActive() checks both
        if (($data['status'] ?? $shop->status) === 'active') {
            $expiry = $data['subscription_expiry'] ?? $shop->subscription_expiry;
            if (! $expiry || Shop::expiryHasPassed($expiry)) {
                $data['subscription_expiry'] = now()->addMonth()->toDateString();
            }
        }

        $shop->update($data);

        $beforeIds = $shop->features()->pluck('features.id');
        $ids = Feature::whereIn('key', $featureKeys)->pluck('id');
        $shop->features()->sync($ids);

        // A feature newly granted to a MAIN shop (never a branch editing its
        // own features — those stay independently customizable after
        // createBranch()'s one-time copy, same as the rest of this class's
        // branch-divergence design) propagates to every branch automatically
        // — Khaled's explicit ask, so a branch never silently misses a
        // feature just because nobody remembered to tick it there too.
        // Deliberately one-directional: a feature REMOVED from the main shop
        // is never auto-removed from a branch, in case that branch still
        // genuinely needs it for its own reasons.
        $newlyGranted = $ids->diff($beforeIds);
        if (! $shop->parent_shop_id && $newlyGranted->isNotEmpty()) {
            $branches = Shop::withoutGlobalScopes()->where('parent_shop_id', $shop->id)->get();
            foreach ($branches as $branch) {
                $branch->features()->syncWithoutDetaching($newlyGranted);
            }
        }

        AdminActivity::log('shop.update', "Updated shop '{$shop->name}'.", $shop);

        return redirect()->route('admin.shops.index')->with('success', 'Shop updated.');
    }

    /**
     * Admin-only — a shop owner can never self-create a branch. Reuses the SAME
     * owner (no new login/user row); the owner reaches it afterwards via the
     * branch switcher (see BranchController). A branch starts empty: it shares
     * the business's customers, ledgers and rates, and holds its own stock and
     * cash drawer, starting at zero.
     */
    public function createBranch(Request $request, Shop $shop)
    {
        abort_if($shop->parent_shop_id, 422, 'একটি শাখার অধীনে আরেকটি শাখা তৈরি করা যাবে না।');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'area' => ['nullable', 'string', 'max:255'],
            // required: shops.phone is NOT NULL and UNIQUE, so a branch without its own number could never be stored
            'phone' => ['required', 'string', 'max:20', 'unique:shops,phone'],
            'plan' => ['required', 'in:trial,monthly,yearly'],
            'monthly_fee' => ['nullable', 'numeric', 'min:0'],
            'subscription_start' => ['required', 'date'],
            'subscription_expiry' => ['required', 'date', 'after_or_equal:subscription_start'],
        ]);

        $branch = DB::transaction(function () use ($data, $shop) {
            $branch = Shop::create([
                ...$data,
                'parent_shop_id' => $shop->id,
                'name_en' => $data['name'],
                'owner_name' => $shop->owner_name,
                'lang' => $shop->lang,
                'account_type' => $shop->account_type, // a branch shares its main shop's classification
                'status' => 'active',
                // company-level identity (same legal entity as the main shop);
                // name/area/phone stay branch-specific (already in $data).
                // Settings are NOT copied: a branch inherits its main shop's
                // settings at read time (see Shop::setting()).
                'email' => $shop->email, 'website' => $shop->website,
                'bin_no' => $shop->bin_no, 'trade_license_no' => $shop->trade_license_no, 'tin_no' => $shop->tin_no,
            ]);

            $branch->features()->sync($shop->features()->pluck('features.id'));

            return $branch;
        });

        AdminActivity::log('shop.createBranch', "Created branch '{$branch->name}' under '{$shop->name}'.", $branch);

        return back()->with('success', "শাখা '{$branch->name}' তৈরি হয়েছে।");
    }

    /**
     * Super-admin-only reset of a shop owner's own login ID (phone/email)
     * and/or password — for when an owner is locked out and can't be
     * reached any other way. Route is already behind `super.admin`
     * middleware; every call is written to the audit log since this
     * directly grants login access to the shop.
     */
    public function updateOwnerCredentials(Request $request, Shop $shop)
    {
        $owner = $shop->owner;
        abort_if(! $owner, 404, 'এই শপের কোনো owner অ্যাকাউন্ট পাওয়া যায়নি।');

        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20', Rule::unique('users', 'phone')->ignore($owner->id)],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($owner->id)],
            // the same policy as the first password (length, mixed classes, no common words) — this account guards
            // a business's gold and money records, so a reset must not be a way around it
            'password' => ['nullable', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($owner, $request) {
                $personal = array_filter([(string) $owner->name, (string) $request->input('phone'), (string) $request->input('email')]);
                foreach (PasswordPolicy::violations((string) $value, $personal) as $violation) {
                    $fail("The password {$violation}.");
                }
            }],
        ]);

        $owner->update([
            'phone' => $data['phone'],
            'email' => $data['email'] ?? null,
            ...(! empty($data['password']) ? ['password' => $data['password']] : []),
        ]);

        AdminActivity::log('shop.ownerCredentials', "Reset login credentials for shop '{$shop->name}''s owner.", $shop);

        return back()->with('success', "'{$shop->name}' — owner login credentials updated.");
    }

    public function toggleStatus(Shop $shop)
    {
        $newStatus = $shop->status === 'active' ? 'inactive' : 'active';
        $update = ['status' => $newStatus];

        // Shop::isActive() (what the list's Active/Inactive pill and every
        // login/subscription check actually read) requires BOTH status
        // and a future subscription_expiry — a shop whose trial/plan
        // already ran out otherwise keeps showing Inactive right after
        // clicking "Activate", with nothing explaining why the button
        // appeared to do nothing. Push expiry forward too whenever
        // activating would otherwise still leave it expired.
        if ($newStatus === 'active' && (! $shop->subscription_expiry || Shop::expiryHasPassed($shop->subscription_expiry))) {
            $update['subscription_expiry'] = now()->addMonth()->toDateString();
        }

        $shop->update($update);

        AdminActivity::log('shop.toggleStatus', "Shop '{$shop->name}' is now {$shop->status}.", $shop);

        return back()->with('success', "Shop is now {$shop->status}.");
    }

    /**
     * Read-only support view of a business: structure, subscription and users.
     * Deliberately does NOT list a shop's financial records — platform staff
     * troubleshoot via impersonation (which is audit-logged), never by browsing
     * or deleting a shop's ledgers.
     */
    public function show(Shop $shop)
    {
        return Inertia::render('Admin/Shops/Show', [
            'shop' => $shop->load('features', 'branches:id,parent_shop_id,name,area,status'),
            'users' => $shop->users()->get(['id', 'name', 'phone', 'email', 'role', 'created_at']),
            'subscription' => [
                // resolved through subscriptionShop(): a branch that follows its parent shows the parent's dates
                'expiry' => $shop->subscriptionShop()->subscription_expiry?->toDateString(),
                'days_left' => $shop->daysLeft(),
                'is_active' => $shop->isActive(),
                'follows_parent' => $shop->parent_shop_id && $shop->billing_follows_parent,
            ],
            'hasFinancialHistory' => $shop->hasFinancialHistory(),
            'isSuperAdmin' => (bool) Auth::guard('admin')->user()?->isSuperAdmin(),
        ]);
    }

    /**
     * Permanently deletes a business — ONLY while nothing has ever been recorded against it. Anything in
     * config('zaylotix.history_tables') (platform payments, audit log, rate book, and every jewellery ledger as
     * its module arrives) makes the business undeletable: completed records are corrected with reversals, never
     * erased, and the immutable audit log's foreign keys forbid it anyway. Such a business is deactivated instead
     * (toggleStatus). What remains deletable is a business nobody has used — a mistaken sign-up or a test business.
     * A business that still has branches cannot be deleted before them. Irreversible, so the admin must type the
     * business's exact name to confirm.
     */
    public function destroy(Request $request, Shop $shop)
    {
        abort_if(
            $shop->hasFinancialHistory(),
            422,
            'এই ব্যবসায় লেনদেন/রেকর্ড আছে — মুছে ফেলা যাবে না। এর বদলে নিষ্ক্রিয় করুন।'
        );
        abort_if(
            $shop->branches()->exists(),
            422,
            'এই ব্যবসার শাখা আছে — আগে শাখাগুলো মুছুন।'
        );

        $request->validate(['confirm_name' => ['required', 'string']]);

        if ($request->string('confirm_name')->trim()->value() !== $shop->name) {
            throw ValidationException::withMessages([
                'confirm_name' => 'দোকানের নাম মিলছে না — ঠিক নাম লিখুন।',
            ]);
        }

        $name = $shop->name;
        $logoPath = $shop->logo_path;
        $meta = ['shop_id' => $shop->id, 'phone' => $shop->phone];

        DB::transaction(function () use ($shop) {
            // notifications and personal_access_tokens are polymorphic (notifiable_type / tokenable_type) with no FK
            // to users, so the cascade on users.shop_id never touches them — without this they would be orphaned
            // rows pointing at a user id that no longer exists.
            $userIds = $shop->users()->pluck('id');
            if ($userIds->isNotEmpty()) {
                DB::table('notifications')->where('notifiable_type', \App\Models\User::class)->whereIn('notifiable_id', $userIds)->delete();
                DB::table('personal_access_tokens')->where('tokenable_type', \App\Models\User::class)->whereIn('tokenable_id', $userIds)->delete();
            }

            // Reference data the system created for this business when it was provisioned (purity list, chart of
            // accounts, default categories) is not a business record, so it goes with the never-used business. Their
            // foreign keys are RESTRICT on purpose: a purity or account that a rate, an invoice or a journal points at
            // can never disappear — and that case was refused above, because those rows are history.
            foreach ((array) config('zaylotix.reference_tables', []) as $table => $column) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->where($column, $shop->id)->delete();
                }
            }

            $shop->delete();
        });

        // only after the database change succeeded — a failed delete must not leave the business without its logo
        if ($logoPath) {
            Storage::disk('public')->delete($logoPath);
        }

        AdminActivity::log('shop.delete', "Permanently deleted never-used business '{$name}'.", null, $meta);

        return redirect()->route('admin.shops.index')->with('success', "ব্যবসা '{$name}' স্থায়ীভাবে মুছে ফেলা হয়েছে।");
    }
}
