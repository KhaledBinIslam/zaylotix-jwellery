<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Party;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\Activity;
use App\Support\Inventory\WeightView;
use App\Support\Karigar\KarigarService;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Karigars = parties with the `is_karigar` role (shared by every branch of the business). This controller only manages
 * that role's basic fields; the full party editor stays in PartyController. Gold still with a karigar and wages owed
 * come from the LEDGER (KarigarService), never from a stored balance.
 */
class KarigarController extends Controller
{
    private const FIELDS = ['name', 'name_en', 'phone', 'address', 'area', 'notes'];

    public function index(Request $request)
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:80'], 'inactive' => ['nullable', 'boolean']]);
        $query = Party::karigars()->orderBy('name');
        if (! ($data['inactive'] ?? false)) {
            $query->where('is_active', true);
        }
        if ($q = trim((string) ($data['q'] ?? ''))) {
            $query->search($q);
        }
        $list = $query->paginate(25)->withQueryString();
        $openCounts = WorkOrder::where('status', WorkOrder::OPEN)->whereIn('party_id', $list->getCollection()->pluck('id'))
            ->groupBy('party_id')->select('party_id', DB::raw('COUNT(*) as n'))->pluck('n', 'party_id');
        $list->getCollection()->transform(fn (Party $p) => $this->row($p) + [
            'open_orders' => (int) ($openCounts[$p->id] ?? 0),
            'gold' => array_map(fn ($g) => ['purity' => $g['purity'], 'weight' => WeightView::of($g['weight']), 'fine' => WeightView::of($g['fine'])], KarigarService::goldWithKarigar($p->id)),
            'wage_owed' => KarigarService::wageOwed($p->id),
        ]);

        return Inertia::render('App/Karigars/Index', [
            'karigars' => $list,
            'filters' => ['q' => (string) ($data['q'] ?? ''), 'inactive' => (bool) ($data['inactive'] ?? false)],
            'can' => ['manage' => $this->user()->hasPermission('karigar.manage'), 'createOrder' => $this->user()->hasPermission('karigar.manage')],
        ]);
    }

    public function show(int $karigar)
    {
        $p = Party::karigars()->findOrFail($karigar);
        $orders = WorkOrder::where('party_id', $p->id)->when(! $this->user()->isOwner(), fn ($q) => $q->where('shop_id', Tenancy::id()))
            ->orderByDesc('id')->limit(100)->get();

        return Inertia::render('App/Karigars/Show', [
            'karigar' => $this->row($p),
            'gold' => array_map(fn ($g) => ['purity' => $g['purity'], 'weight' => WeightView::of($g['weight']), 'fine' => WeightView::of($g['fine'])], KarigarService::goldWithKarigar($p->id)),
            'wageOwed' => KarigarService::wageOwed($p->id),
            'orders' => $orders->map(function (WorkOrder $o) {
                $pos = KarigarService::position($o);

                return [
                    'id' => $o->id, 'number' => $o->number, 'description' => $o->description, 'status' => $o->status,
                    'order_date' => $o->order_date->format('Y-m-d'), 'expected_return_date' => $o->expected_return_date?->format('Y-m-d'),
                    'issued_fine' => WeightView::of($pos['issued_fine']), 'remaining_fine' => WeightView::of($pos['remaining_fine']),
                    'wastage_percent' => $pos['wastage_percent'], 'over_limit' => $pos['over_limit'], 'wage_due' => $pos['wage_due'],
                ];
            })->values(),
            'can' => ['manage' => $this->user()->hasPermission('karigar.manage')],
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $user = $this->user();
        DB::transaction(function () use ($data, $user) {
            $p = new Party($data + ['is_karigar' => true, 'is_active' => true]);
            $p->created_by = $user->id;
            $p->save();
            Activity::log('party.create', "Created karigar: {$p->name}", $p, ['party_id' => $p->id, 'fields' => array_keys(array_filter($data, fn ($v) => $v !== null && $v !== ''))]);
        });

        return back()->with('success', __('karigar.karigar_saved'));
    }

    public function update(Request $request, int $karigar)
    {
        $p = Party::karigars()->findOrFail($karigar);
        $data = $this->validated($request) + $request->validate(['is_active' => ['sometimes', 'boolean']]);
        DB::transaction(function () use ($p, $data) {
            $p->fill($data)->save();
            Activity::log('party.update', "Updated karigar: {$p->name}", $p, ['party_id' => $p->id, 'fields' => array_keys($p->getChanges())]);
        });

        return back()->with('success', __('karigar.karigar_saved'));
    }

    // ------------------------------------------------------------------ helpers

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'name_en' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^[0-9+\-\s]{6,20}$/'], 'address' => ['nullable', 'string', 'max:500'],
            'area' => ['nullable', 'string', 'max:120'], 'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        return array_intersect_key($data, array_flip(self::FIELDS));
    }

    private function row(Party $p): array
    {
        return [
            'id' => $p->id, 'name' => $p->name, 'name_en' => $p->name_en, 'phone' => $p->phone, 'address' => $p->address,
            'area' => $p->area, 'notes' => $p->notes, 'is_active' => (bool) $p->is_active,
        ];
    }

    private function user(): User
    {
        return Auth::guard('web')->user();
    }
}
