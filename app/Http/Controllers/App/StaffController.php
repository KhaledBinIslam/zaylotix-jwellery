<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Models\User;
use App\Support\Activity;
use App\Support\Security\PasswordPolicy;
use App\Support\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Owner-managed staff accounts (owner-only route group — never delegable).
 *
 * `shops.staff_limit` caps how many staff accounts a shop may hold. It is a plain nullable
 * integer, not a tier flag, so the platform admin can raise or lower it per shop regardless of
 * package; null falls back to DEFAULT_STAFF_CAP. The cap only blocks CREATING a new account past
 * the limit — it never touches accounts a shop already has.
 *
 * What a staff member may do is a set of keys from config/staff_permissions.php, enforced
 * server-side by the `perm:<key>` middleware on each route (hiding a menu entry is only
 * cosmetic). config/staff_roles.php provides named starting presets (Manager, Accountant,
 * Salesperson, Cashier, Karigar); editing the ticked boxes afterwards makes a custom role.
 *
 * Staff are never hard-deleted: audit-log rows and financial records reference them. "Remove"
 * deactivates the account (it can no longer sign in) and keeps the history intact.
 */
class StaffController extends Controller
{
    /** Fallback cap when a shop's `staff_limit` is null. */
    public const DEFAULT_STAFF_CAP = 2;

    /**
     * `User` uses StampsTenantOnCreate (not tenant scoping — login must find a user by phone before a
     * tenant is known), so route-model-binding here does NOT auto-scope. Every method must verify
     * shop ownership explicitly — this is that check.
     */
    private function assertOwnedByCurrentShop(User $staff): void
    {
        abort_unless($staff->shop_id === Tenancy::id(), 404);
    }

    public function index()
    {
        $shop = Shop::whereKey(Tenancy::id())->first();
        $staff = User::where('shop_id', Tenancy::id())->where('role', 'staff')->orderByDesc('is_active')->orderBy('name')->get();

        return Inertia::render('App/Staff/Index', [
            'staff' => $staff,
            'permissionCatalog' => config('staff_permissions'),
            'rolePresets' => config('staff_roles'),
            'staffCount' => $staff->where('is_active', true)->count(),
            'staffLimit' => $shop->staff_limit ?? self::DEFAULT_STAFF_CAP,
        ]);
    }

    public function store(Request $request)
    {
        $shopId = Tenancy::id();
        $shop = Shop::whereKey($shopId)->first();
        $limit = $shop->staff_limit ?? self::DEFAULT_STAFF_CAP;
        $current = User::where('shop_id', $shopId)->where('role', 'staff')->where('is_active', true)->count();

        if ($current >= $limit) {
            throw ValidationException::withMessages([
                'name' => "আপনার প্যাকেজে সর্বোচ্চ {$limit} জন স্টাফ যোগ করা যাবে। বেশি দরকার হলে অ্যাডমিনের সাথে যোগাযোগ করুন।",
            ]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20', Rule::unique('users', 'phone')],
            'password' => ['required', 'string', $this->passwordRule($request)],
            'position' => ['nullable', 'string', Rule::in([...array_keys(config('staff_roles')), 'custom'])],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in(array_keys(config('staff_permissions')))],
        ]);

        // a preset fills the permission set when none were ticked explicitly
        $permissions = $data['permissions'] ?? null;
        if ($permissions === null && ! empty($data['position']) && isset(config('staff_roles')[$data['position']])) {
            $permissions = config('staff_roles')[$data['position']]['permissions'];
        }

        $created = User::create([
            'shop_id' => $shopId,
            'name' => $data['name'],
            'phone' => $data['phone'],
            'password' => $data['password'],
            'role' => 'staff',
            'position' => $data['position'] ?? 'custom',
            'permissions' => array_values(array_unique($permissions ?? [])),
            'lang' => $shop->lang,
            'is_active' => true,
        ]);
        Activity::log('staff.create', "স্টাফ যোগ: {$created->name}", $created, ['position' => $created->position, 'permissions' => $created->permissions]);

        return back()->with('success', 'স্টাফ যোগ হয়েছে।');
    }

    public function update(Request $request, User $staff)
    {
        $this->assertOwnedByCurrentShop($staff);
        abort_if($staff->role !== 'staff', 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20', Rule::unique('users', 'phone')->ignore($staff->id)],
            'password' => ['nullable', 'string', $this->passwordRule($request)],
            'position' => ['nullable', 'string', Rule::in([...array_keys(config('staff_roles')), 'custom'])],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', Rule::in(array_keys(config('staff_permissions')))],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $before = $staff->permissions ?? [];

        $staff->update([
            'name' => $data['name'],
            'phone' => $data['phone'],
            // 'sometimes' means an edit that doesn't send permissions[] at all (e.g. a name/phone-only
            // save) leaves the stored permissions untouched.
            ...(array_key_exists('permissions', $data) ? ['permissions' => array_values(array_unique($data['permissions']))] : []),
            ...(array_key_exists('position', $data) && $data['position'] ? ['position' => $data['position']] : []),
            ...(array_key_exists('is_active', $data) ? ['is_active' => $data['is_active']] : []),
            ...(! empty($data['password']) ? ['password' => $data['password']] : []),
        ]);

        Activity::log('staff.update', "স্টাফ আপডেট: {$staff->name}", $staff, [
            'permissions_added' => array_values(array_diff($staff->permissions ?? [], $before)),
            'permissions_removed' => array_values(array_diff($before, $staff->permissions ?? [])),
            'password_changed' => ! empty($data['password']),
            'is_active' => $staff->is_active,
        ]);

        return back()->with('success', 'স্টাফের তথ্য আপডেট হয়েছে।');
    }

    /** Deactivates — never deletes: audit rows and financial records reference this user. */
    public function destroy(User $staff)
    {
        $this->assertOwnedByCurrentShop($staff);
        abort_if($staff->role !== 'staff', 404);

        $staff->update(['is_active' => false]);
        // end any live sessions / API tokens immediately
        $staff->tokens()->delete();
        \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $staff->id)->delete();

        Activity::log('staff.deactivate', "স্টাফ নিষ্ক্রিয়: {$staff->name}", $staff);

        return back()->with('success', 'স্টাফ নিষ্ক্রিয় করা হয়েছে — তার সব লেনদেনের ইতিহাস অক্ষত আছে।');
    }

    private function passwordRule(Request $request): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($request) {
            if ($value === null || $value === '') {
                return;
            }
            $personal = array_filter([(string) $request->input('name'), (string) $request->input('phone')]);
            foreach (PasswordPolicy::violations((string) $value, $personal) as $violation) {
                $fail("The password {$violation}.");
            }
        };
    }
}
