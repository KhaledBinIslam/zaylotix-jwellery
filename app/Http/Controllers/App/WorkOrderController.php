<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\GoldIssue;
use App\Models\GoldReceipt;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\KarigarWageEntry;
use App\Models\Party;
use App\Models\Purity;
use App\Models\Shop;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\Inventory\WeightView;
use App\Support\Karigar\KarigarService;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Work orders: list, create, one order (gold still with the karigar, wastage against the limit, wages, actions), print.
 * Every number comes from KarigarService (rows + ledger); nothing is computed here or in the browser.
 * The owner reads every branch of the business; anyone else only the acting branch. Another business's order is a 404.
 */
class WorkOrderController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([WorkOrder::OPEN, WorkOrder::COMPLETED, WorkOrder::CANCELLED])],
            'q' => ['nullable', 'string', 'max:80'],
            'karigar' => ['nullable', 'integer'],
        ]);
        $query = $this->visible()->with(['party:id,name,phone', 'branch:id,name']);
        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }
        if (! empty($data['karigar'])) {
            $query->where('party_id', (int) $data['karigar']);
        }
        if ($q = trim((string) ($data['q'] ?? ''))) {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(fn (Builder $w) => $w->where('number', 'like', $like)->orWhere('description', 'like', $like)->orWhereIn('party_id', Party::search($q)->select('id')));
        }
        $list = $query->orderByDesc('id')->paginate(25)->withQueryString();
        $list->getCollection()->transform(function (WorkOrder $o) {
            $pos = KarigarService::position($o);

            return [
                'id' => $o->id, 'number' => $o->number, 'description' => $o->description, 'status' => $o->status,
                'order_date' => $o->order_date->format('Y-m-d'), 'expected_return_date' => $o->expected_return_date?->format('Y-m-d'),
                'party' => $o->party ? ['id' => $o->party->id, 'name' => $o->party->name, 'phone' => $o->party->phone] : null,
                'branch' => $o->branch?->name,
                'issued_fine' => WeightView::of($pos['issued_fine']), 'remaining_fine' => WeightView::of($pos['remaining_fine']),
                'wastage_percent' => $pos['wastage_percent'], 'allowed_percent' => $pos['allowed_percent'], 'over_limit' => $pos['over_limit'],
                'wage_due' => $pos['wage_due'],
            ];
        });

        return Inertia::render('App/WorkOrders/Index', [
            'orders' => $list,
            'filters' => ['status' => (string) ($data['status'] ?? ''), 'q' => (string) ($data['q'] ?? ''), 'karigar' => (string) ($data['karigar'] ?? '')],
            'can' => ['create' => $this->user()->hasPermission('karigar.manage')],
        ]);
    }

    public function create(Request $request)
    {
        $preset = (int) $request->query('karigar', 0);

        return Inertia::render('App/WorkOrders/Create', [
            'karigars' => Party::karigars()->where('is_active', true)->orderBy('name')->limit(500)->get(['id', 'name', 'phone'])
                ->map(fn (Party $p) => ['id' => $p->id, 'name' => $p->name, 'phone' => $p->phone])->values(),
            'preset' => $preset > 0 ? $preset : null,
            'defaultWastagePercent' => KarigarService::defaultWastagePercent(Tenancy::shop()),
            'today' => KarigarService::today(),
            'wageTypes' => WorkOrder::WAGE_TYPES,
        ]);
    }

    public function store(Request $request)
    {
        $request->validate(['client_uuid' => ['required', 'string', 'max:64'], 'party_id' => ['required', 'integer']]);
        $o = KarigarService::createOrder($request->only(['client_uuid', 'party_id', 'description', 'design', 'order_date', 'expected_return_date', 'wage_type', 'wage_value', 'allowed_wastage_percent', 'notes']), $this->user());

        return redirect()->route('app.workOrders.show', $o->id)->with('success', __('karigar.created'));
    }

    public function show(int $workOrder)
    {
        $o = $this->find($workOrder);
        $user = $this->user();
        $here = (int) $o->shop_id === (int) Tenancy::id();
        $open = $here && $o->isOpen();
        $hasAny = $o->receipts()->exists() || $o->wages()->exists();

        return Inertia::render('App/WorkOrders/Show', [
            'order' => $this->snapshot($o),
            'position' => $this->positionProps($o),
            'karigarGold' => array_map(fn ($g) => ['purity' => $g['purity'], 'weight' => WeightView::of($g['weight']), 'fine' => WeightView::of($g['fine'])], KarigarService::goldWithKarigar($o->party_id)),
            'today' => KarigarService::today(),
            'purities' => Purity::where('is_active', true)->whereNotNull('fineness')->orderBy('sort')->get()
                ->map(fn (Purity $p) => ['id' => $p->id, 'code' => $p->code, 'label_bn' => $p->label_bn, 'label_en' => $p->label_en])->values(),
            'categories' => ItemCategory::where('is_active', true)->orderBy('id')->get()
                ->map(fn (ItemCategory $c) => ['id' => $c->id, 'name_bn' => $c->name_bn ?? $c->code, 'name_en' => $c->name_en ?? $c->code])->values(),
            'methods' => array_keys(KarigarService::METHODS),
            'can' => [
                'gold' => $open && $user->hasPermission('karigar.gold'),
                'manage' => $open && $user->hasPermission('karigar.manage'),
                'pay' => $here && in_array($o->status, [WorkOrder::OPEN, WorkOrder::COMPLETED], true) && $user->hasPermission('karigar.manage'),
                'acceptOverLimit' => $user->hasPermission('karigar.gold'),
                'cancel' => $open && ! $hasAny && $user->hasPermission('karigar.manage'),
                'otherBranch' => ! $here,
            ],
        ]);
    }

    public function print(int $workOrder)
    {
        $o = $this->find($workOrder);
        $branch = Shop::withoutGlobalScopes()->find($o->shop_id);
        $root = $branch->parent_shop_id ? Shop::withoutGlobalScopes()->find($branch->parent_shop_id) : null;
        $field = fn (string $k) => ($branch->{$k} ?? '') !== '' && $branch->{$k} !== null ? $branch->{$k} : ($root?->{$k} ?: null);

        return Inertia::render('App/WorkOrders/Print', [
            'order' => $this->snapshot($o),
            'position' => $this->positionProps($o),
            'printLang' => $branch->lang === 'en' ? 'en' : 'bn',
            'shopInfo' => ['name' => $field('name'), 'name_en' => $field('name_en'), 'address' => $field('address'), 'phone' => $field('phone')],
        ]);
    }

    public function issue(Request $request, int $workOrder)
    {
        KarigarService::issueGold($this->find($workOrder), $request->only(['client_uuid', 'date', 'purity_id', 'weight', 'note']), $this->user());

        return $this->back($workOrder, 'karigar.issued');
    }

    public function receive(Request $request, int $workOrder)
    {
        $request->validate(['lines' => ['required', 'array', 'max:50']]);
        KarigarService::receive($this->find($workOrder), $request->only(['client_uuid', 'date', 'lines']), $this->user());

        return $this->back($workOrder, 'karigar.received');
    }

    public function pay(Request $request, int $workOrder)
    {
        KarigarService::payWage($this->find($workOrder), $request->only(['client_uuid', 'date', 'amount', 'method', 'reference']), $this->user());

        return $this->back($workOrder, 'karigar.paid');
    }

    public function complete(Request $request, int $workOrder)
    {
        KarigarService::complete($this->find($workOrder), $request->only(['date', 'accept_over_limit']), $this->user());

        return $this->back($workOrder, 'karigar.completed');
    }

    public function cancel(Request $request, int $workOrder)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        KarigarService::cancel($this->find($workOrder), $data['reason'], $this->user());

        return $this->back($workOrder, 'karigar.cancelled');
    }

    // ------------------------------------------------------------------ helpers

    private function back(int $id, string $msg)
    {
        return redirect()->route('app.workOrders.show', $id)->with('success', __($msg));
    }

    private function visible(): Builder
    {
        $q = WorkOrder::query();

        return $this->user()->isOwner() ? $q : $q->where('shop_id', Tenancy::id());
    }

    private function find(int $id): WorkOrder
    {
        return $this->visible()->with(['party', 'branch:id,name', 'creator:id,name', 'closer:id,name'])->findOrFail($id);
    }

    private function positionProps(WorkOrder $o): array
    {
        $p = KarigarService::position($o);
        $p['purities'] = array_map(fn (array $r) => [
            'purity' => $r['purity'],
            'issued' => WeightView::of($r['issued_weight']), 'issued_fine' => WeightView::of($r['issued_fine']),
            'received' => WeightView::of($r['received_weight']), 'received_fine' => WeightView::of($r['received_fine']),
            'remaining' => WeightView::of($r['remaining_weight']), 'remaining_fine' => WeightView::of($r['remaining_fine']),
        ], $p['purities']);
        foreach (['issued_fine', 'received_fine', 'remaining_fine', 'remaining_weight', 'finished_fine', 'finished_weight', 'wastage_fine'] as $k) {
            $p[$k] = WeightView::of($p[$k]);
        }

        return $p;
    }

    private function snapshot(WorkOrder $o): array
    {
        $journalNo = fn (?int $id) => $id ? DB::table('journals')->where('id', $id)->value('number') : null;
        $by = fn ($rows) => User::whereIn('id', collect($rows)->pluck('created_by')->unique())->pluck('name', 'id');
        $issues = GoldIssue::where('work_order_id', $o->id)->orderBy('id')->get();
        $receipts = GoldReceipt::where('work_order_id', $o->id)->orderBy('id')->get();
        $wages = KarigarWageEntry::where('work_order_id', $o->id)->orderBy('id')->get();
        $names = $by($issues->concat($receipts)->concat($wages));
        $tags = Item::withoutGlobalScopes()->whereIn('id', $receipts->pluck('item_id')->filter())->pluck('tag_no', 'id');

        return [
            'id' => $o->id, 'number' => $o->number, 'status' => $o->status, 'branch' => $o->branch?->name,
            'description' => $o->description, 'design' => $o->design, 'notes' => $o->notes,
            'order_date' => $o->order_date->format('Y-m-d'), 'expected_return_date' => $o->expected_return_date?->format('Y-m-d'),
            'wage_type' => $o->wage_type, 'wage_value' => $o->wage_value, 'allowed_wastage_percent' => $o->allowed_wastage_percent === null ? null : \App\Support\Math\Decimal::of((string) $o->allowed_wastage_percent)->toString(),
            'party' => $o->party ? ['id' => $o->party->id, 'name' => $o->party->name, 'phone' => $o->party->phone, 'address' => $o->party->address] : null,
            'created_by' => $o->creator?->name, 'created_at' => $o->created_at?->format('Y-m-d H:i'),
            'closed_on' => $o->closed_on?->format('Y-m-d'), 'closed_by' => $o->closer?->name, 'close_reason' => $o->close_reason,
            'wastage_over_limit' => $o->wastage_over_limit, 'close_journal_number' => $journalNo($o->close_journal_id),
            'issues' => $issues->map(fn (GoldIssue $i) => [
                'id' => $i->id, 'date' => $i->issued_on->format('Y-m-d'), 'purity' => $i->purity_code,
                'weight' => WeightView::of($i->weight), 'fine' => WeightView::of($i->fine), 'note' => $i->note,
                'by' => $names[$i->created_by] ?? null, 'journal_number' => $journalNo($i->journal_id),
            ])->values(),
            'receipts' => $receipts->map(fn (GoldReceipt $r) => [
                'id' => $r->id, 'date' => $r->received_on->format('Y-m-d'), 'kind' => $r->kind, 'description' => $r->description,
                'purity' => $r->purity_code, 'gross' => WeightView::of($r->gross_weight), 'stone' => WeightView::of($r->stone_weight),
                'weight' => WeightView::of($r->weight), 'fine' => WeightView::of($r->fine),
                // karat change: the issued purity it was made from and that purity's weight consumed (null = same purity)
                'source_purity' => $r->source_purity_code !== null && $r->source_purity_code !== $r->purity_code ? $r->source_purity_code : null,
                'source_weight' => $r->source_purity_code !== null && $r->source_purity_code !== $r->purity_code ? WeightView::of($r->source_weight) : null,
                'item_tag' => $r->item_id ? ($tags[$r->item_id] ?? null) : null,
                'by' => $names[$r->created_by] ?? null, 'journal_number' => $journalNo($r->journal_id),
            ])->values(),
            'wages' => $wages->map(fn (KarigarWageEntry $w) => [
                'id' => $w->id, 'date' => $w->entry_date->format('Y-m-d'), 'kind' => $w->kind, 'amount' => $w->amount,
                'basis' => $w->basis, 'method' => $w->method, 'reference' => $w->reference,
                'by' => $names[$w->created_by] ?? null, 'journal_number' => $journalNo($w->journal_id),
            ])->values(),
        ];
    }

    private function user(): User
    {
        return Auth::guard('web')->user();
    }
}
