<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\GoldRate;
use App\Models\Purity as PurityModel;
use App\Models\Shop;
use App\Support\Activity;
use App\Support\Gold\Purity as PurityValue;
use App\Support\Gold\RateBook;
use App\Support\Math\Decimal;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Daily gold & silver rates (Module 2). See App\Support\Gold\RateBook for the rules (append-only rate book,
 * forward-only effective times, maker–checker approval, branch overrides, change alerts).
 *
 * Permissions: rates.view (read) · rates.update (enter rates, manage purities) · rates.approve (decide pending
 * rates) · rates.override_branch (enter a branch-specific rate). Automatic rate fetching is NOT enabled: no
 * authorised source is configured, so the page says so and shows when the book was last updated.
 */
class RateController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::guard('web')->user();
        $shop = Tenancy::shop();

        // a branch sees business-wide rates plus its own overrides; the owner may inspect another branch
        $branchId = $request->integer('branch') ?: ($shop->isBranch() ? $shop->id : null);
        if ($branchId && ! in_array($branchId, Tenancy::businessShopIds(), true)) {
            abort(404);
        }

        $purities = PurityModel::orderBy('sort')->orderBy('id')->get()->map(function (PurityModel $p) use ($branchId) {
            $current = $p->is_active ? RateBook::current($p, $branchId) : null;
            $pending = GoldRate::with('creator:id,name')->where('purity_id', $p->id)->where('status', 'pending')->latest('id')->first();

            return [
                'id' => $p->id,
                'code' => $p->code,
                'label_bn' => $p->label_bn,
                'label_en' => $p->label_en,
                'metal' => $p->metal,
                'karat' => $p->karat,
                'fineness' => $p->fineness,
                'configured' => $p->isConfigured(),
                'is_active' => $p->is_active,
                'is_system' => $p->is_system,
                'current' => $current ? $this->present($current) : null,
                'pending' => $pending ? $this->present($pending) : null,
            ];
        });

        $history = GoldRate::with(['purity:id,code,label_bn,label_en', 'creator:id,name', 'decider:id,name', 'branch:id,name'])
            ->when($request->integer('purity'), fn ($q, $id) => $q->where('purity_id', $id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->latest('effective_at')->latest('id')
            ->paginate(20, ['*'], 'page')->withQueryString();
        $history->getCollection()->transform(fn (GoldRate $r) => $this->present($r) + [
            'purity' => ['code' => $r->purity->code, 'label_bn' => $r->purity->label_bn, 'label_en' => $r->purity->label_en],
            'branch' => $r->branch?->name,
            'decided_by' => $r->decider?->name,
            'reject_reason' => $r->reject_reason,
        ]);

        $latest = GoldRate::where('status', 'approved')->max('effective_at');

        return Inertia::render('App/Rates/Index', [
            'purities' => $purities,
            'history' => $history,
            'filters' => $request->only(['purity', 'status', 'branch']),
            'branches' => Shop::withoutGlobalScopes()->whereIn('id', Tenancy::businessShopIds())->orderBy('id')->get(['id', 'name', 'parent_shop_id']),
            'branchId' => $branchId,
            'can' => [
                'update' => $user->hasPermission('rates.update'),
                'approve' => $user->hasPermission('rates.approve'),
                'override' => $user->hasPermission('rates.override_branch'),
            ],
            'userId' => $user->id,
            'policy' => [
                'require_approval' => (bool) $shop->setting('rates.require_approval', true),
                'alert_percent' => $shop->setting('rates.alert_change_percent'),
            ],
            'lastUpdated' => $latest ? Carbon::parse($latest)->format('d M Y, h:i A') : null,
            // honest: no authorised automatic source is configured, so rates are entered by hand
            'autoFetch' => ['enabled' => false],
        ]);
    }

    public function store(Request $request)
    {
        $user = Auth::guard('web')->user();

        $data = $request->validate([
            'rates' => ['required', 'array', 'min:1'],
            'rates.*' => ['nullable', 'string', 'max:20'],
            'effective_at' => ['nullable', 'date', 'before_or_equal:'.now()->addDays(7)->toDateTimeString()],
            'source' => ['required', Rule::in(['manual', 'bajus'])],
            'source_url' => ['nullable', 'url', 'max:500'],
            'note' => ['nullable', 'string', 'max:255'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $entries = array_filter($data['rates'], fn ($v) => $v !== null && trim($v) !== '');
        if ($entries === []) {
            throw ValidationException::withMessages(['rates' => 'অন্তত একটি রেট লিখুন।']);
        }

        $branchId = $data['branch_id'] ?? null;
        abort_if($branchId && ! $user->hasPermission('rates.override_branch'), 403, 'শাখার আলাদা রেট দেওয়ার অনুমতি নেই।');

        $rows = RateBook::submit(
            $user,
            $entries,
            isset($data['effective_at']) ? Carbon::parse($data['effective_at']) : now(),
            $data['source'],
            $data['source_url'] ?? null,
            $data['note'] ?? null,
            $branchId,
        );

        $pending = $rows->where('status', 'pending')->count();
        $alerts = $rows->where('alert', true)->count();

        return back()->with('success', $pending
            ? "{$rows->count()}টি রেট জমা হয়েছে — {$pending}টি অনুমোদনের অপেক্ষায়।"
            : "{$rows->count()}টি রেট চালু হয়েছে।".($alerts ? " ⚠ {$alerts}টিতে রেট অস্বাভাবিক বদলেছে — আবার দেখে নিন।" : ''));
    }

    public function approve(GoldRate $rate)
    {
        RateBook::approve($rate, Auth::guard('web')->user());

        return back()->with('success', 'রেট অনুমোদিত হয়েছে — এখন থেকে এই রেট চালু।');
    }

    public function reject(Request $request, GoldRate $rate)
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        RateBook::reject($rate, Auth::guard('web')->user(), $data['reason'] ?? null);

        return back()->with('success', 'রেট বাতিল করা হয়েছে।');
    }

    /** Add a custom purity (e.g. a hallmark 22K = 0.916, or a shop-specific traditional grade). */
    public function storePurity(Request $request)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9\-_.]+$/', Rule::unique('purities', 'code')->where('shop_id', Tenancy::shop()->businessRootId())],
            'label_bn' => ['required', 'string', 'max:100'],
            'label_en' => ['required', 'string', 'max:100'],
            'metal' => ['required', Rule::in(['gold', 'silver'])],
            'fineness' => ['required', 'string'],
        ]);

        $this->assertFineness($data['fineness']);

        $purity = PurityModel::create([...$data, 'code' => strtoupper($data['code']), 'is_system' => false, 'is_active' => true, 'sort' => 100]);
        Activity::log('purity.create', "নতুন পিউরিটি: {$purity->code}", $purity, ['fineness' => $purity->fineness], sensitive: true);

        return back()->with('success', 'পিউরিটি যোগ হয়েছে।');
    }

    /** Changing a fineness changes how fine-gold weight (and gold ledgers) are valued — sensitive and audited. */
    public function updatePurity(Request $request, PurityModel $purity)
    {
        $data = $request->validate([
            'label_bn' => ['sometimes', 'required', 'string', 'max:100'],
            'label_en' => ['sometimes', 'required', 'string', 'max:100'],
            'fineness' => ['sometimes', 'nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('fineness', $data) && $data['fineness'] !== null && $data['fineness'] !== '') {
            $this->assertFineness($data['fineness']);
        } else {
            unset($data['fineness']);
        }

        $activating = ($data['is_active'] ?? $purity->is_active) === true;
        $fineness = $data['fineness'] ?? $purity->fineness;
        if ($activating && $fineness === null) {
            throw ValidationException::withMessages(['fineness' => 'চালু করার আগে এই পিউরিটির বিশুদ্ধতার অনুপাত (fineness) নির্ধারণ করুন।']);
        }

        $before = $purity->only(['label_bn', 'label_en', 'fineness', 'is_active']);
        $purity->update($data);
        Activity::log('purity.update', "পিউরিটি পরিবর্তন: {$purity->code}", $purity, ['before' => $before, 'after' => $purity->only(['label_bn', 'label_en', 'fineness', 'is_active'])], sensitive: true);

        return back()->with('success', 'পিউরিটি সংরক্ষিত হয়েছে।');
    }

    // ------------------------------------------------------------------ helpers

    /** @return array<string,mixed> */
    private function present(GoldRate $r): array
    {
        $change = RateBook::wouldChange($r);
        $alertAt = Tenancy::shop()->setting('rates.alert_change_percent');

        return [
            'id' => $r->id,
            'rate_per_bhori' => $r->rate_per_bhori,
            'per_gram' => RateBook::perGram($r->rate_per_bhori),
            'effective_at' => $r->effective_at->format('d M Y, h:i A'),
            'effective_iso' => $r->effective_at->toIso8601String(),
            'source' => $r->source,
            'source_url' => $r->source_url,
            'note' => $r->note,
            'status' => $r->status,
            'branch_id' => $r->branch_id,
            'created_by' => $r->creator?->name,
            'created_by_id' => $r->created_by,
            'change' => $change,
            'alert' => $change && $alertAt !== null && $alertAt !== '' && Decimal::of($change['percent'])->abs()->gt((string) $alertAt),
        ];
    }

    private function assertFineness(string $value): void
    {
        try {
            PurityValue::custom('X', $value);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['fineness' => 'বিশুদ্ধতার অনুপাত ০-এর বেশি এবং ১-এর মধ্যে হতে হবে (যেমন ২২ ক্যারেট = ০.৯১৬৬৬৬৬৬৬৭)।']);
        }
    }
}
