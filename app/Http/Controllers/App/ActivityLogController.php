<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Shop;
use App\Models\User;
use App\Support\AuditChain;
use App\Support\Tenancy;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * The owner's audit trail: every sensitive action (rate changes, stock/weight adjustments, discounts,
 * cancellations, mortgage edits, ledger corrections, staff changes …) with who, when, from where, and what
 * changed. Owner-only (route group). The log is append-only and hash-chained; `verify` re-checks the chain.
 *
 * Visibility is business-wide: the owner sees every branch, and can filter to one.
 */
class ActivityLogController extends Controller
{
    public function index(Request $request)
    {
        $f = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:100'],
            'action' => ['nullable', 'string', 'max:80'],
            'user_id' => ['nullable', 'integer'],
            'shop_id' => ['nullable', 'integer'],
            'sensitive' => ['nullable', 'boolean'],
        ]);

        $logs = ActivityLog::with(['user:id,name', 'shop:id,name'])
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', Carbon::parse($d)->startOfDay()->format('Y-m-d H:i:s.u')))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', Carbon::parse($d)->endOfDay()->format('Y-m-d H:i:s.u')))
            ->when($f['q'] ?? null, fn ($q, $s) => $q->where('description', 'like', '%'.addcslashes($s, '%_\\').'%'))
            ->when($f['action'] ?? null, fn ($q, $a) => $q->where('action', 'like', addcslashes($a, '%_\\').'%'))
            ->when($f['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->when($f['shop_id'] ?? null, fn ($q, $id) => $q->where('shop_id', $id))
            ->when($request->boolean('sensitive'), fn ($q) => $q->where('sensitive', true))
            ->latest('id')
            ->paginate(50)
            ->withQueryString();

        $logs->getCollection()->transform(fn (ActivityLog $log) => [
            'id' => $log->id,
            'action' => $log->action,
            'description' => $log->description,
            'sensitive' => $log->sensitive,
            'user' => $log->user?->name,
            'branch' => $log->shop?->name,
            'meta' => $log->meta,
            'impersonated' => $log->impersonator_admin_id !== null,
            'ip' => $log->ip_address,
            'at' => Carbon::parse($log->created_at)->format('d M Y, h:i A'),
        ]);

        $businessId = Tenancy::shop()->businessRootId();

        return Inertia::render('App/Activity/Index', [
            'logs' => $logs,
            'filters' => $request->only(['from', 'to', 'q', 'action', 'user_id', 'shop_id', 'sensitive']),
            'users' => User::whereIn('shop_id', Tenancy::businessShopIds())->orderBy('name')->get(['id', 'name']),
            'branches' => Shop::withoutGlobalScopes()->whereIn('id', Tenancy::businessShopIds())->orderBy('id')->get(['id', 'name']),
            'businessId' => $businessId,
        ]);
    }

    /** Re-computes THIS business's hash chain and reports whether it is intact. */
    public function verify()
    {
        $result = AuditChain::verifyBusiness(Tenancy::shop()->businessRootId());

        return back()->with($result['ok'] ? 'success' : 'error', $result['ok']
            ? "অডিট লগ অক্ষত আছে — {$result['checked']}টি এন্ট্রি যাচাই হয়েছে।"
            : "⚠ অডিট লগে গরমিল পাওয়া গেছে (এন্ট্রি #{$result['broken_id']}) — অবিলম্বে অ্যাডমিনের সাথে যোগাযোগ করুন।");
    }
}
