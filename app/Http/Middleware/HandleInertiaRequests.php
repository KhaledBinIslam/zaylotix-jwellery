<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use App\Models\Shop;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\Gold\RateSummary;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        $shopUser = Auth::guard('web')->user();
        $admin = Auth::guard('admin')->user();

        return [
            ...parent::share($request),
            // The CSRF token CHANGES at login (session()->regenerate() issues a new one) but the open page's
            // <meta csrf-token> keeps the pre-login value, so the first raw fetch() after logging in got a 419
            // and the POS reloaded itself with the cart sheet popped open. The client copies this into the
            // meta tag on every navigation (app.js), so it is always the session's current token.
            'csrf_token' => fn () => csrf_token(),
            'auth' => [
                'user' => $shopUser,
                'admin' => $admin,
            ],
            'shop' => fn () => $shopUser ? Tenancy::shop()?->toArrayForUser($shopUser) : null,
            // Phase 40 (docs/CUSTOMIZATION_AUDIT.md কারণ ৩) — the deployed
            // frontend build's version (Inertia's own manifest hash). The
            // client captures it at load, re-checks it when the app comes
            // back to the foreground (VersionCheckController), and shows a
            // "নতুন সংস্করণ এসেছে" banner on mismatch — never a forced
            // reload (sw.js v4 incident). Also shown at the bottom of the
            // More page so a phone's running version can be read off-screen.
            'assetVersion' => $this->version($request),
            // owner-only -- the branch switcher in AppLayout's header. Null
            // for a shop with no branches (every shop today, unchanged) or
            // for a staff account (always fixed to one branch, never sees
            // this at all). See BranchController + Tenancy::id().
            'branches' => fn () => $this->branchList($shopUser),
            // when an admin is impersonating this shop's owner, every
            // page carries this so AppLayout can show a persistent
            // "you're viewing as X — exit" banner that's never mistakable
            // for the owner's own normal session
            'impersonating' => fn () => $request->session()->has('impersonating_admin_id')
                ? ['adminName' => Admin::find($request->session()->get('impersonating_admin_id'))?->name]
                : null,
            'features' => fn () => $shopUser ? Tenancy::shop()?->featureKeys()->values() : [],
            // the permission keys the signed-in shop user holds — drives which menu entries render
            'permissions' => fn () => $shopUser ? $shopUser->permissionKeys() : [],
            // the platform logo an administrator uploaded (shown in the admin console); null until one is set
            'platformLogoUrl' => fn () => SiteSetting::current()->logo_url,
            // today's headline gold rate for the top bar — only for a user who may see rates, and only a real,
            // approved rate (null otherwise). Exact decimal string; the browser formats it.
            'rateChip' => fn () => $shopUser && $shopUser->hasPermission('rates.view') ? RateSummary::chip() : null,
            'notifications' => fn () => $shopUser ? [
                'unread_count' => $shopUser->unreadNotifications()->count(),
                'items' => $shopUser->notifications()->latest()->limit(15)->get()->map(fn ($n) => [
                    'id' => $n->id,
                    'title' => $n->data['title'] ?? '',
                    'message' => $n->data['message'] ?? '',
                    'whatsapp_url' => $n->data['whatsapp_url'] ?? null,
                    'read' => $n->read_at !== null,
                    'created_at' => $n->created_at->diffForHumans(),
                ])->values(),
            ] : null,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }

    /** Every branch in the same business as $shopUser's own (home) shop, including the main shop itself — null if there's only one (nothing to switch between) or the user isn't an owner. */
    private function branchList(?User $shopUser): ?array
    {
        if (! $shopUser || $shopUser->role !== 'owner') {
            return null;
        }

        $homeShop = Shop::withoutGlobalScopes()->find($shopUser->shop_id);
        if (! $homeShop) {
            return null;
        }

        $rootId = $homeShop->parent_shop_id ?? $homeShop->id;
        $siblings = Shop::withoutGlobalScopes()
            ->where(fn ($q) => $q->where('id', $rootId)->orWhere('parent_shop_id', $rootId))
            ->orderBy('id')
            ->get(['id', 'name', 'area', 'parent_shop_id']);

        if ($siblings->count() < 2) {
            return null;
        }

        $activeId = Tenancy::id();

        return $siblings->map(fn (Shop $s) => [
            'id' => $s->id,
            'name' => $s->name,
            'area' => $s->area,
            'active' => $s->id === $activeId,
        ])->values()->all();
    }
}
