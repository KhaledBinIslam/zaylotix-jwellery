<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\Purity as PurityModel;
use App\Models\Scopes\TenantScope;
use App\Models\Shop;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use App\Support\Activity;
use App\Support\Gold\ShopPricing;
use App\Support\Inventory\InventorySettings;
use App\Support\Inventory\ItemInput;
use App\Support\Inventory\ItemPricing;
use App\Support\Inventory\StockService;
use App\Support\Inventory\StockTotals;
use App\Support\Inventory\TagNumbers;
use App\Support\Inventory\WeightView;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Jewellery stock (Module 5). Stock is held per BRANCH: a branch user sees and changes only their own branch's items; the
 * owner may READ every branch of the business (branch filter, item page) but changes stock only as the branch that holds it
 * (switch branch first). Another business's item is a 404. All weights are exact decimal strings; all changes go through
 * App\Support\Inventory\StockService. The cost price is shown only to users who may add items (inventory.manage).
 */
class ItemController extends Controller
{
    // ------------------------------------------------------------------ list

    public function index(Request $request)
    {
        return $this->indexPage($request, receive: false);
    }

    /** Deep link that opens the list with the "receive item" sheet already open. */
    public function create(Request $request)
    {
        return $this->indexPage($request, receive: true);
    }

    private function indexPage(Request $request, bool $receive)
    {
        $user = $this->user();
        $shop = Tenancy::shop();
        $filters = $request->only(['status', 'category', 'purity', 'branch', 'q']);

        $query = $this->listQuery($request, $user)
            ->with(['category:id,code,name_bn,name_en,metal', 'purity:id,code,label_bn,label_en,metal', 'holder:id,name']);
        $this->applyFilters($query, $request);

        $totals = StockTotals::of(clone $query);
        $items = $query->orderByDesc('id')->paginate(25)->withQueryString();
        $items->getCollection()->transform(fn (Item $i) => $this->row($i));

        return Inertia::render('App/Items/Index', [
            'items' => $items,
            'filters' => $filters,
            'totals' => ['count' => $totals['count'], 'net_weight' => WeightView::of($totals['net_weight']), 'fine_weight' => WeightView::of($totals['fine_weight'])],
            'categories' => $this->categories(),
            'purities' => $this->purities(),
            'branches' => $user->isOwner() ? $this->branches() : [],
            'actingShopId' => $shop->id,
            'can' => $this->can($user),
            'nextTag' => TagNumbers::preview($shop->businessRootId(), InventorySettings::tagPrefix($shop)),
            'receive' => $receive,
            'suppliers' => $user->hasPermission('inventory.manage')
                ? \App\Models\Party::suppliers()->active()->orderBy('name')->limit(500)->get(['id', 'name'])->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->all() : [],
        ]);
    }

    // ------------------------------------------------------------------ receive / edit

    public function store(Request $request)
    {
        $this->validateForm($request);
        $item = StockService::receive(ItemInput::receive($request), $this->user()->id);

        return redirect()->route('app.items.show', $item->id)->with('success', __('inventory.flash.received', ['tag' => $item->tag_no]));
    }

    public function update(Request $request, int $item)
    {
        $locked = Item::findOrFail($item);   // acting branch only
        $request->validate([
            'name_bn' => ['nullable', 'string', 'max:255'], 'name_en' => ['nullable', 'string', 'max:255'],
            'design_no' => ['nullable', 'string', 'max:60'], 'barcode' => ['nullable', 'string', 'max:64'],
            'category_id' => ['nullable', 'integer'], 'stone_charge' => ['nullable', 'max:20'], 'notes' => ['nullable', 'string', 'max:2000'],
            'making' => ['nullable', 'array'], 'making.type' => ['nullable', 'string'], 'making.value' => ['nullable', 'max:20'],
            'wastage' => ['nullable', 'array'], 'wastage.type' => ['nullable', 'string'], 'wastage.value' => ['nullable', 'max:20'],
        ]);
        $attrs = ItemInput::descriptive($request);
        foreach (['category_id', 'stone_charge'] as $k) {
            if ($request->filled($k)) {
                $attrs[$k] = $request->input($k);
            }
        }
        if (array_key_exists('barcode', $attrs) && trim((string) $attrs['barcode']) === '') {
            $attrs['barcode'] = $locked->tag_no;   // a blank barcode means "the tag number"
        }
        StockService::update($locked, $attrs);

        return back()->with('success', __('inventory.flash.updated'));
    }

    public function writeoff(Request $request, int $item)
    {
        $locked = Item::findOrFail($item);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        StockService::writeOff($locked, $data['reason'], $this->user()->id);

        return back()->with('success', __('inventory.flash.written_off'));
    }

    // ------------------------------------------------------------------ one item

    public function show(int $item)
    {
        $user = $this->user();
        $model = $this->visibleItem($item, $user)->load(['category', 'purity', 'holder:id,name', 'creator:id,name']);
        $shop = Tenancy::shop();
        $here = $model->shop_id === $shop->id;

        $adjustment = StockAdjustment::with(['requester:id,name', 'proposedPurity'])->where('item_id', $model->id)->where('status', 'pending')->first();
        $transfer = StockTransfer::with(['fromShop:id,name', 'toShop:id,name', 'requester:id,name'])->where('item_id', $model->id)->where('status', 'pending')->first();

        return Inertia::render('App/Items/Show', [
            'item' => $this->detail($model, $user),
            'movements' => StockMovement::with(['creator:id,name', 'approver:id,name', 'branch:id,name', 'counterpart:id,name'])
                ->where('item_id', $model->id)->orderByDesc('id')->get()->map(fn (StockMovement $m) => $this->movement($m)),
            'adjustment' => $adjustment ? $this->adjustmentRow($adjustment, $model, $user) : null,
            'transfer' => $transfer ? [
                'id' => $transfer->id, 'from' => $transfer->fromShop?->name, 'to' => $transfer->toShop?->name,
                'requested_by' => $transfer->requester?->name, 'note' => $transfer->note, 'created_at' => $transfer->created_at->format('d M Y, h:i A'),
            ] : null,
            'estimate' => ItemPricing::estimate($model),
            'categories' => $this->categories(),
            'purities' => $this->purities(),
            'targets' => Shop::withoutGlobalScopes()->whereIn('id', Tenancy::businessShopIds())->where('status', 'active')->where('id', '!=', $model->shop_id)->orderBy('id')->get(['id', 'name']),
            'here' => $here,
            'actingShopId' => $shop->id,
            'userId' => $user->id,
            'can' => $this->can($user),
        ]);
    }

    /** POST — a live ESTIMATE for a stored piece (item_id) or for a form that has not been saved yet. Never saves anything. */
    public function estimate(Request $request)
    {
        $user = $this->user();
        if ($request->filled('item_id')) {
            $item = $this->visibleItem((int) $request->input('item_id'), $user);
        } else {
            $item = $this->previewItem($request, $estimateError);
            if ($estimateError) {
                return response()->json(['estimate' => ['breakdown' => null, 'reason' => 'invalid', 'rate' => null, 'weights' => null, 'message' => $estimateError]]);
            }
        }

        return response()->json(['estimate' => ItemPricing::estimate($item)]);
    }

    // ------------------------------------------------------------------ labels

    public function labels(Request $request)
    {
        $query = Item::with(['category:id,code,name_bn,name_en', 'purity:id,code,label_bn,label_en'])->where('status', Item::IN_STOCK);
        $this->applyFilters($query, $request);
        $items = $query->orderByDesc('id')->paginate(40)->withQueryString();
        $items->getCollection()->transform(fn (Item $i) => $this->row($i));

        return Inertia::render('App/Items/Labels', [
            'items' => $items,
            'filters' => $request->only(['category', 'purity', 'q']),
            'categories' => $this->categories(),
            'purities' => $this->purities(),
            'preselected' => array_values(array_filter(array_map('intval', (array) $request->input('ids', [])))),
            'shopName' => Tenancy::shop()->name,
        ]);
    }

    /** POST — validates the chosen items (this branch's, on the shelf), audits the print, and returns exactly what to print. */
    public function labelsPrint(Request $request)
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer']]);
        $items = Item::with(['category:id,name_bn,name_en', 'purity:id,code'])->whereIn('id', $data['ids'])
            ->whereIn('status', [Item::IN_STOCK, Item::RESERVED])->orderBy('id')->get();
        if ($items->count() !== count(array_unique($data['ids']))) {
            throw ValidationException::withMessages(['ids' => __('inventory.err.not_here')]);
        }

        Activity::log('inventory.labels.print', __('inventory.flash.labels_printed', ['n' => $items->count()]), null, [
            'count' => $items->count(), 'tags' => $items->take(50)->pluck('tag_no')->all(),
        ]);

        return response()->json(['labels' => $items->map(fn (Item $i) => [
            'id' => $i->id, 'tag_no' => $i->tag_no, 'barcode' => $i->barcode, 'design_no' => $i->design_no,
            'category_bn' => $i->category?->name_bn, 'category_en' => $i->category?->name_en, 'purity' => $i->purity?->code,
            'gross' => WeightView::of($i->gross_weight)['grams'], 'net' => WeightView::of($i->net_weight)['grams'],
        ])->values()]);
    }

    // ------------------------------------------------------------------ helpers

    private function user(): User
    {
        return Auth::guard('web')->user();
    }

    /** @return array<string,bool> */
    private function can(User $user): array
    {
        return [
            'manage' => $user->hasPermission('inventory.manage'),
            'adjust' => $user->hasPermission('inventory.adjust'),
            'approve' => $user->hasPermission('inventory.approve_adjust'),
            'transfer' => $user->hasPermission('inventory.transfer'),
            'print' => $user->hasPermission('barcode.print'),
            'seeCost' => $user->hasPermission('inventory.manage'),
        ];
    }

    /** Owner: any branch of the business (404 for another business). Everyone else: their own branch only. */
    private function visibleItem(int $id, User $user): Item
    {
        $q = Item::withoutGlobalScope(TenantScope::class)->where('business_id', Tenancy::shop()->businessRootId());
        if (! $user->isOwner()) {
            $q->where('shop_id', Tenancy::id());
        }

        return $q->findOrFail($id);
    }

    private function listQuery(Request $request, User $user): Builder
    {
        $branch = $request->input('branch');
        if ($user->isOwner() && $branch === 'all') {
            return Item::withoutGlobalScope(TenantScope::class)->where('business_id', Tenancy::shop()->businessRootId());
        }
        if ($user->isOwner() && is_string($branch) && ctype_digit($branch) && in_array((int) $branch, Tenancy::businessShopIds(), true)) {
            return Item::withoutGlobalScope(TenantScope::class)->where('shop_id', (int) $branch);
        }

        return Item::query();
    }

    private function applyFilters(Builder $q, Request $r): void
    {
        $status = $r->input('status', '');
        if ($status === 'all') {
            // every status
        } elseif (in_array($status, Item::STATUSES, true)) {
            $q->where('status', $status);
        } elseif ($r->routeIs('app.items.index', 'app.items.create')) {
            $q->whereIn('status', Item::ON_HAND);   // default: stock the business still holds
        }
        if ($r->filled('category')) {
            $q->where('category_id', (int) $r->input('category'));
        }
        if ($r->filled('purity')) {
            $q->where('purity_id', (int) $r->input('purity'));
        }
        if ($r->filled('q')) {
            $term = '%'.addcslashes(trim((string) $r->input('q')), '%_\\').'%';
            $q->where(fn ($w) => $w->where('tag_no', 'like', $term)->orWhere('barcode', 'like', $term)->orWhere('design_no', 'like', $term)
                ->orWhere('name_bn', 'like', $term)->orWhere('name_en', 'like', $term));
        }
    }

    private function validateForm(Request $request): void
    {
        $request->validate([
            'category_id' => ['required', 'integer'], 'purity_id' => ['required', 'integer'],
            'gross' => ['required', 'array'], 'gross.mode' => ['nullable', Rule::in(['gram', 'traditional'])], 'gross.*' => ['nullable', 'max:20'],
            'stone' => ['nullable', 'array'], 'stone.mode' => ['nullable', Rule::in(['gram', 'traditional'])], 'stone.*' => ['nullable', 'max:20'],
            'name_bn' => ['nullable', 'string', 'max:255'], 'name_en' => ['nullable', 'string', 'max:255'],
            'design_no' => ['nullable', 'string', 'max:60'], 'barcode' => ['nullable', 'string', 'max:64'],
            'making' => ['nullable', 'array'], 'making.type' => ['nullable', 'string', 'max:20'], 'making.value' => ['nullable', 'max:20'],
            'wastage' => ['nullable', 'array'], 'wastage.type' => ['nullable', 'string', 'max:20'], 'wastage.value' => ['nullable', 'max:20'],
            'stone_charge' => ['nullable', 'max:20'], 'cost_price' => ['nullable', 'max:20'], 'notes' => ['nullable', 'string', 'max:2000'],
            'source' => ['required', Rule::in(StockService::SOURCES)],
            'paid_with' => ['nullable', Rule::in(array_keys(StockService::PAID_WITH))], 'supplier_party_id' => ['nullable', 'integer'],
        ]);
        if (! $this->user()->hasPermission('inventory.manage')) {
            abort(403);
        }
    }

    /** An unsaved Item built from the form, for the estimate panel. */
    private function previewItem(Request $request, ?string &$error): Item
    {
        $error = null;
        $item = new Item;
        try {
            $item->forceFill([
                'purity_id' => (int) $request->input('purity_id'),
                'gross_weight' => ItemInput::grams($request->input('gross', []), 'gross_weight'),
                'stone_weight' => ItemInput::grams($request->input('stone', []), 'stone_weight'),
                'stone_charge' => ShopPricing::clean($request->input('stone_charge')),
                'making_type' => $request->input('making.type', 'none'), 'making_value' => ShopPricing::clean($request->input('making.value')),
                'wastage_type' => $request->input('wastage.type', 'none'), 'wastage_value' => ShopPricing::clean($request->input('wastage.value')),
            ]);
        } catch (ValidationException $e) {
            $error = collect($e->errors())->flatten()->first();
        } catch (\Throwable) {
            $error = __('inventory.err.number_invalid');
        }

        return $item;
    }

    /** @return array<string,mixed> */
    private function row(Item $i): array
    {
        return [
            'id' => $i->id, 'tag_no' => $i->tag_no, 'barcode' => $i->barcode, 'design_no' => $i->design_no,
            'photo' => \App\Support\Media\ProductPhoto::url('app.items.photo', $i->id, $i->photo_path),
            'name_bn' => $i->name_bn, 'name_en' => $i->name_en, 'status' => $i->status,
            'category' => $i->category ? ['id' => $i->category->id, 'name_bn' => $i->category->name_bn, 'name_en' => $i->category->name_en] : null,
            'purity' => $i->purity ? ['id' => $i->purity->id, 'code' => $i->purity->code, 'label_bn' => $i->purity->label_bn, 'label_en' => $i->purity->label_en] : null,
            'branch' => $i->relationLoaded('holder') && $i->holder ? ['id' => $i->holder->id, 'name' => $i->holder->name] : null,
            'gross' => WeightView::of($i->gross_weight), 'net' => WeightView::of($i->net_weight), 'fine' => WeightView::of($i->fine_weight),
        ];
    }

    /** @return array<string,mixed> */
    private function detail(Item $i, User $user): array
    {
        $d = $this->row($i) + [
            'stone' => WeightView::of($i->stone_weight),
            'making' => ['type' => $i->making_type, 'value' => \App\Support\Math\Decimal::of($i->making_value)->toString()],
            'wastage' => ['type' => $i->wastage_type, 'value' => \App\Support\Math\Decimal::of($i->wastage_value)->toString()],
            'stone_charge' => $i->stone_charge, 'notes' => $i->notes, 'created_by' => $i->creator?->name,
            'created_at' => $i->created_at->format('d M Y, h:i A'), 'shop_id' => $i->shop_id,
            'fineness' => $i->purity?->fineness,
        ];
        if ($this->can($user)['seeCost']) {
            $d['cost_price'] = $i->cost_price;
        }

        return $d;
    }

    /** @return array<string,mixed> */
    private function movement(StockMovement $m): array
    {
        return [
            'id' => $m->id, 'type' => $m->type, 'at' => $m->created_at->format('d M Y, h:i A'),
            'by' => $m->creator?->name, 'approved_by' => $m->approver?->name, 'reason' => $m->reason,
            'branch' => $m->branch?->name, 'counterpart' => $m->counterpart?->name,
            'reference' => $m->reference_type ? $m->reference_type.' #'.$m->reference_id : null,
            'gross' => ['before' => $m->gross_before === null ? null : WeightView::of($m->gross_before)['grams'], 'after' => WeightView::of($m->gross_after)['grams']],
            'net' => ['before' => $m->net_before === null ? null : WeightView::of($m->net_before)['grams'], 'after' => WeightView::of($m->net_after)['grams']],
            'fine' => ['before' => $m->fine_before === null ? null : WeightView::of($m->fine_before)['grams'], 'after' => WeightView::of($m->fine_after)['grams']],
            'status' => ['before' => $m->status_before, 'after' => $m->status_after],
        ];
    }

    /** @return array<string,mixed> */
    private function adjustmentRow(StockAdjustment $a, Item $item, User $user): array
    {
        $self = $a->requested_by === $user->id;
        $ownerOverride = $user->isOwner() && ! InventorySettings::requireAdjustApproval();

        return [
            'id' => $a->id, 'reason' => $a->reason, 'requested_by' => $a->requester?->name, 'requested_by_id' => $a->requested_by,
            'at' => $a->created_at->format('d M Y, h:i A'),
            'proposed' => [
                'gross' => WeightView::of($a->proposed_gross_weight), 'stone' => WeightView::of($a->proposed_stone_weight),
                'purity' => $a->proposedPurity ? ['code' => $a->proposedPurity->code, 'label_bn' => $a->proposedPurity->label_bn, 'label_en' => $a->proposedPurity->label_en] : null,
                'cost_changes' => $a->proposed_cost_price !== null,
                'cost_price' => $this->can($user)['seeCost'] ? $a->proposed_cost_price : null,
            ],
            'can_decide' => $user->hasPermission('inventory.approve_adjust') && $item->shop_id === Tenancy::id() && (! $self || $ownerOverride),
            'can_reject' => $user->hasPermission('inventory.approve_adjust') && $item->shop_id === Tenancy::id(),
            'self' => $self,
        ];
    }

    /** @return list<array<string,mixed>> */
    private function categories(): array
    {
        return ItemCategory::orderBy('sort')->orderBy('id')->get()->map(fn ($c) => [
            'id' => $c->id, 'code' => $c->code, 'name_bn' => $c->name_bn, 'name_en' => $c->name_en, 'metal' => $c->metal,
            'is_active' => $c->is_active, 'is_system' => $c->is_system, 'sort' => $c->sort,
        ])->all();
    }

    /** @return list<array<string,mixed>> */
    private function purities(): array
    {
        return PurityModel::orderBy('sort')->orderBy('id')->get()->map(fn ($p) => [
            'id' => $p->id, 'code' => $p->code, 'label_bn' => $p->label_bn, 'label_en' => $p->label_en, 'metal' => $p->metal,
            'configured' => $p->isConfigured(), 'is_active' => $p->is_active,
        ])->all();
    }

    /** @return list<array<string,mixed>> */
    private function branches(): array
    {
        return Shop::withoutGlobalScopes()->whereIn('id', Tenancy::businessShopIds())->orderBy('id')->get(['id', 'name', 'parent_shop_id'])->all();
    }
}
