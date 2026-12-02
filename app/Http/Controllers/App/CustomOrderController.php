<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\CustomOrder;
use App\Models\CustomOrderPayment;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\Purity;
use App\Models\Shop;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\Inventory\WeightView;
use App\Support\Orders\OrderService;
use App\Support\Sales\InvoiceService;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Custom orders: list, take an order, one order (advances, status, actions), print, photos. Every amount comes from
 * OrderService (rows + ledger); nothing is computed here or in the browser.
 * The owner reads every branch of the business; anyone else only the acting branch. Another business's order is a 404.
 */
class CustomOrderController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(CustomOrder::STATUSES)],
            'q' => ['nullable', 'string', 'max:80'],
        ]);
        $query = $this->visible()->with(['party:id,name,phone', 'branch:id,name']);
        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }
        if ($q = trim((string) ($data['q'] ?? ''))) {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(fn (Builder $w) => $w->where('number', 'like', $like)->orWhere('description', 'like', $like)->orWhereIn('party_id', Party::search($q)->select('id')));
        }
        $list = $query->orderByDesc('id')->paginate(25)->withQueryString();
        $list->getCollection()->transform(function (CustomOrder $o) {
            $adv = OrderService::advancePosition($o);

            return [
                'id' => $o->id, 'number' => $o->number, 'description' => $o->description, 'status' => $o->status,
                'order_date' => $o->order_date->format('Y-m-d'), 'promised_date' => $o->promised_date?->format('Y-m-d'),
                'party' => $o->party ? ['id' => $o->party->id, 'name' => $o->party->name, 'phone' => $o->party->phone] : null,
                'branch' => $o->branch?->name, 'advance_received' => $adv['received'], 'advance_outstanding' => $adv['outstanding'],
                'overdue' => in_array($o->status, [CustomOrder::OPEN, CustomOrder::READY], true) && $o->promised_date && $o->promised_date->format('Y-m-d') < OrderService::today(),
            ];
        });

        return Inertia::render('App/Orders/Index', [
            'orders' => $list,
            'filters' => ['status' => (string) ($data['status'] ?? ''), 'q' => (string) ($data['q'] ?? '')],
            'can' => ['create' => $this->user()->hasPermission('orders.manage')],
        ]);
    }

    /** Customer search for the order form (orders.view; active customers of this business only). */
    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate(['customer' => ['required', 'string', 'max:64']]);
        $parties = Party::customers()->active()->search(trim($data['customer']))->orderBy('name')->limit(10)->get(['id', 'name', 'name_en', 'phone', 'area']);

        return response()->json(['customers' => $parties->map(fn (Party $p) => $p->only(['id', 'name', 'name_en', 'phone', 'area']))->values()]);
    }

    public function create(Request $request)
    {
        $preset = (int) $request->query('customer', 0);
        $p = $preset > 0 ? Party::customers()->active()->find($preset) : null;

        return Inertia::render('App/Orders/Create', [
            'today' => OrderService::today(),
            'preset' => $p ? ['id' => $p->id, 'name' => $p->name, 'phone' => $p->phone] : null,
            'purities' => Purity::where('is_active', true)->whereNotNull('fineness')->orderBy('sort')->get()
                ->map(fn (Purity $x) => ['id' => $x->id, 'code' => $x->code, 'label_bn' => $x->label_bn, 'label_en' => $x->label_en])->values(),
            'workOrders' => WorkOrder::where('business_id', Tenancy::shop()->businessRootId())->where('status', '<>', WorkOrder::CANCELLED)
                ->orderByDesc('id')->limit(200)->get(['id', 'number', 'description'])
                ->map(fn (WorkOrder $w) => ['id' => $w->id, 'number' => $w->number, 'description' => $w->description])->values(),
            'maxPhotos' => OrderService::MAX_PHOTOS,
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'client_uuid' => ['required', 'string', 'max:64'], 'party_id' => ['required', 'integer'],
            'description' => ['required', 'string', 'max:500'], 'design_notes' => ['nullable', 'string', 'max:1000'],
            'photos' => ['nullable', 'array', 'max:'.OrderService::MAX_PHOTOS], 'photos.*' => ['image', 'max:4096'],
        ]);
        $input = $request->only(['client_uuid', 'party_id', 'description', 'design_notes', 'order_date', 'promised_date', 'purity_id', 'weight_min', 'weight_max', 'work_order_id']);
        $input['photos'] = (array) $request->file('photos', []);
        $o = OrderService::create($input, $this->user());

        return redirect()->route('app.orders.show', $o->id)->with('success', __('orders.created'));
    }

    public function show(int $order)
    {
        $o = $this->find($order);
        $user = $this->user();
        $here = (int) $o->shop_id === (int) Tenancy::id();
        $manage = $user->hasPermission('orders.manage');

        return Inertia::render('App/Orders/Show', [
            'order' => $this->snapshot($o),
            'advance' => OrderService::advancePosition($o),
            'customerAdvance' => OrderService::customerAdvanceBalance((int) $o->party_id),
            'today' => OrderService::today(),
            'methods' => array_keys(OrderService::METHODS),
            'saleMethods' => array_keys(InvoiceService::METHOD_ACCOUNTS),
            'can' => [
                'advance' => $manage && in_array($o->status, [CustomOrder::OPEN, CustomOrder::READY], true),
                'ready' => $manage && $here && $o->status === CustomOrder::OPEN,
                'deliver' => $manage && $here && $o->status === CustomOrder::READY && $user->hasPermission('pos.sell'),
                'cancel' => $manage && $here && $o->status === CustomOrder::OPEN,
                'otherBranch' => ! $here,
            ],
        ]);
    }

    public function print(int $order)
    {
        $o = $this->find($order);
        $branch = Shop::withoutGlobalScopes()->find($o->shop_id);
        $root = $branch->parent_shop_id ? Shop::withoutGlobalScopes()->find($branch->parent_shop_id) : null;
        $field = fn (string $k) => ($branch->{$k} ?? '') !== '' && $branch->{$k} !== null ? $branch->{$k} : ($root?->{$k} ?: null);

        return Inertia::render('App/Orders/Print', [
            'order' => $this->snapshot($o),
            'advance' => OrderService::advancePosition($o),
            'printLang' => $branch->lang === 'en' ? 'en' : 'bn',
            'shopInfo' => ['name' => $field('name'), 'name_en' => $field('name_en'), 'address' => $field('address'), 'phone' => $field('phone')],
        ]);
    }

    public function photo(int $order, int $n)
    {
        $o = $this->find($order);
        $path = ($o->photos ?? [])[$n] ?? null;
        abort_unless(is_string($path) && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, max-age=3600']);
    }

    public function advance(Request $request, int $order)
    {
        OrderService::receiveAdvance($this->find($order), $request->only(['client_uuid', 'date', 'amount', 'method', 'reference']), $this->user());

        return $this->back($order, 'orders.advanced');
    }

    public function ready(Request $request, int $order)
    {
        OrderService::markReady($this->find($order), $request->only(['date']), $this->user());

        return $this->back($order, 'orders.readied');
    }

    public function deliver(Request $request, int $order)
    {
        $request->validate(['items' => ['required', 'array', 'max:100'], 'payments' => ['nullable', 'array', 'max:10']]);
        OrderService::deliver($this->find($order), $request->only(['client_uuid', 'items', 'payments', 'expected_total']), $this->user());

        return $this->back($order, 'orders.delivered');
    }

    public function cancel(Request $request, int $order)
    {
        $request->validate(['reason' => ['required', 'string', 'max:500']]);
        OrderService::cancel($this->find($order), $request->only(['reason', 'refund_method', 'reference']), $this->user());

        return $this->back($order, 'orders.cancelled');
    }

    // ------------------------------------------------------------------ helpers

    private function back(int $id, string $msg)
    {
        return redirect()->route('app.orders.show', $id)->with('success', __($msg));
    }

    private function visible(): Builder
    {
        $q = CustomOrder::query();

        return $this->user()->isOwner() ? $q : $q->where('shop_id', Tenancy::id());
    }

    private function find(int $id): CustomOrder
    {
        return $this->visible()->with(['party', 'branch:id,name', 'creator:id,name'])->findOrFail($id);
    }

    private function snapshot(CustomOrder $o): array
    {
        $journalNo = fn (?int $id) => $id ? DB::table('journals')->where('id', $id)->value('number') : null;
        $payments = CustomOrderPayment::where('custom_order_id', $o->id)->orderBy('id')->get();
        $names = User::whereIn('id', $payments->pluck('created_by')->merge([$o->ready_by, $o->delivered_by, $o->closed_by])->filter()->unique())->pluck('name', 'id');
        $invoice = $o->invoice_id ? Invoice::withoutGlobalScopes()->find($o->invoice_id) : null;
        $wo = $o->work_order_id ? WorkOrder::withoutGlobalScopes()->find($o->work_order_id) : null;
        $weight = fn ($v) => $v === null ? null : WeightView::of((string) $v);

        return [
            'id' => $o->id, 'number' => $o->number, 'status' => $o->status, 'branch' => $o->branch?->name,
            'description' => $o->description, 'design_notes' => $o->design_notes,
            'order_date' => $o->order_date->format('Y-m-d'), 'promised_date' => $o->promised_date?->format('Y-m-d'),
            'purity' => $o->purity_code, 'weight_min' => $weight($o->weight_min), 'weight_max' => $weight($o->weight_max),
            'rate_per_bhori' => $o->rate_per_bhori, 'estimate_min' => $o->estimate_min, 'estimate_max' => $o->estimate_max,
            'photos' => array_keys($o->photos ?? []),
            'party' => $o->party ? ['id' => $o->party->id, 'name' => $o->party->name, 'phone' => $o->party->phone, 'address' => $o->party->address] : null,
            'work_order' => $wo ? ['id' => $wo->id, 'number' => $wo->number] : null,
            'invoice' => $invoice ? ['id' => $invoice->id, 'number' => $invoice->number, 'grand_total' => $invoice->grand_total, 'due_total' => $invoice->due_total] : null,
            'created_by' => $o->creator?->name, 'created_at' => $o->created_at?->format('Y-m-d H:i'),
            'ready_on' => $o->ready_on?->format('Y-m-d'), 'ready_by' => $names[$o->ready_by] ?? null,
            'delivered_on' => $o->delivered_on?->format('Y-m-d'), 'delivered_by' => $names[$o->delivered_by] ?? null,
            'closed_on' => $o->closed_on?->format('Y-m-d'), 'closed_by' => $names[$o->closed_by] ?? null, 'close_reason' => $o->close_reason,
            'payments' => $payments->map(fn (CustomOrderPayment $p) => [
                'id' => $p->id, 'date' => $p->paid_on->format('Y-m-d'), 'kind' => $p->kind, 'method' => $p->method, 'amount' => $p->amount,
                'reference' => $p->reference, 'by' => $names[$p->created_by] ?? null, 'journal_number' => $journalNo($p->journal_id),
            ])->values(),
        ];
    }

    private function user(): User
    {
        return Auth::guard('web')->user();
    }
}
