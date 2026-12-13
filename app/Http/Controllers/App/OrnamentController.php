<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\OrnamentMovement;
use App\Models\OrnamentProduct;
use App\Models\Party;
use App\Models\Shop;
use App\Models\User;
use App\Support\Activity;
use App\Support\Ornaments\OrnamentService;
use App\Support\Reports\Exact;
use App\Support\Tenancy;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Ornament stock screens (feature `ornaments`): the catalogue with this branch's quantities, one product with its movement
 * history, labels (browser print), and the POS lookup. Every write goes through OrnamentService, which checks the
 * permission and the feature again. Quantities shown are the ACTING branch's (switch branch to see another one).
 * Cost figures are shown only to users who may manage stock (inventory.manage).
 */
class OrnamentController extends Controller
{
    private const PER_PAGE = 30;

    public function index(Request $request)
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:80'], 'category' => ['nullable', 'string', 'max:60'], 'low' => ['nullable', 'in:1'],
            'inactive' => ['nullable', 'in:1'],
        ]);
        $user = $this->user();
        $seeCost = $user->hasPermission('inventory.manage');

        $base = $this->catalogue($f);
        $sum = (clone $base)->selectRaw('COUNT(*) as n')->selectRaw('COALESCE(SUM(COALESCE(s.quantity, 0)), 0) as pieces')
            ->selectRaw(Exact::sum('COALESCE(s.value, 0)', Exact::M, 'cost'))
            ->selectRaw(Exact::sum('COALESCE(s.quantity, 0) * p.sale_price', Exact::M, 'sale'))
            ->selectRaw('COALESCE(SUM(CASE WHEN p.low_stock_level > 0 AND COALESCE(s.quantity, 0) <= p.low_stock_level THEN 1 ELSE 0 END), 0) as low')
            ->first();

        $page = (clone $base)->select('p.id', 'p.code', 'p.barcode', 'p.name_bn', 'p.name_en', 'p.category', 'p.low_stock_level', 'p.is_active', 'p.photo_path')
            ->selectRaw('COALESCE(s.quantity, 0) as quantity')
            ->selectRaw(Exact::val('p.sale_price', Exact::M, 'sale_price'))->selectRaw(Exact::val('p.cost_price', Exact::M, 'cost_price'))
            ->orderBy('p.name_bn')->orderBy('p.id')->paginate(self::PER_PAGE)->withQueryString();
        $page->getCollection()->transform(fn ($r) => [
            'id' => (int) $r->id, 'code' => $r->code, 'barcode' => $r->barcode,
            'photo' => \App\Support\Media\ProductPhoto::url('app.ornaments.photo', (int) $r->id, $r->photo_path), 'name_bn' => $r->name_bn, 'name_en' => $r->name_en,
            'category' => $r->category, 'sale_price' => Exact::str($r->sale_price, Exact::M),
            'cost_price' => $seeCost ? Exact::str($r->cost_price, Exact::M) : null,
            'low_stock_level' => (int) $r->low_stock_level, 'is_active' => (bool) $r->is_active, 'quantity' => (int) $r->quantity,
            'low' => (int) $r->low_stock_level > 0 && (int) $r->quantity <= (int) $r->low_stock_level,
        ]);

        return Inertia::render('App/Ornaments/Index', [
            'products' => $page,
            'filters' => ['q' => $f['q'] ?? '', 'category' => $f['category'] ?? '', 'low' => ($f['low'] ?? '') === '1', 'inactive' => ($f['inactive'] ?? '') === '1'],
            'categories' => $this->categories(),
            'totals' => [
                'products' => (int) $sum->n, 'pieces' => (string) (int) $sum->pieces, 'low' => (int) $sum->low,
                'value_cost' => $seeCost ? Exact::str($sum->cost, Exact::M) : null, 'value_sale' => Exact::str($sum->sale, Exact::M),
            ],
            'branch' => Tenancy::shop()->name,
            'branches' => $this->otherBranches(),
            'suppliers' => $user->hasPermission('inventory.manage') ? $this->suppliers() : [],
            'can' => $this->can($user),
        ]);
    }

    public function show(int $product)
    {
        $p = $this->find($product);
        $user = $this->user();
        $seeCost = $user->hasPermission('inventory.manage');
        $names = Shop::withoutGlobalScopes()->whereIn('id', Tenancy::businessShopIds())->pluck('name', 'id');
        $stocks = DB::table('ornament_stocks')->where('product_id', $p->id)->whereIn('shop_id', Tenancy::businessShopIds())
            ->select('shop_id', 'quantity')->selectRaw(Exact::val('value', Exact::M, 'v'))->orderBy('shop_id')->get()
            ->map(fn ($r) => ['branch_id' => (int) $r->shop_id, 'branch' => $names[(int) $r->shop_id] ?? '#'.$r->shop_id, 'quantity' => (int) $r->quantity,
                'value' => $seeCost ? Exact::str($r->v, Exact::M) : null])->values();

        $moves = OrnamentMovement::where('product_id', $p->id)->whereIn('shop_id', $user->isOwner() ? Tenancy::businessShopIds() : [Tenancy::id()])
            ->with('creator:id,name')->orderByDesc('id')->paginate(25)->withQueryString();
        $moves->getCollection()->transform(fn (OrnamentMovement $m) => [
            'id' => $m->id, 'type' => $m->type, 'qty_delta' => $m->qty_delta, 'qty_after' => $m->qty_after,
            'value_delta' => $seeCost ? $m->value_delta : null, 'unit_cost' => $seeCost ? $m->unit_cost : null,
            'source' => $m->source, 'paid_with' => $m->paid_with, 'reason' => $m->reason, 'branch' => $names[$m->shop_id] ?? '#'.$m->shop_id,
            'counterpart' => $m->counterpart_shop_id ? ($names[$m->counterpart_shop_id] ?? '#'.$m->counterpart_shop_id) : null,
            'invoice_id' => $m->reference_type === 'invoice' ? (int) explode(':', (string) $m->reference_id)[0] : null,
            'by' => $m->creator?->name, 'at' => $m->created_at?->format('Y-m-d H:i'),
        ]);

        return Inertia::render('App/Ornaments/Show', [
            'product' => $this->productProps($p, $seeCost) + ['quantity' => OrnamentService::quantityAt($p->id, Tenancy::id())],
            'stocks' => $stocks,
            'movements' => $moves,
            'branches' => $this->otherBranches(),
            'suppliers' => $user->hasPermission('inventory.manage') ? $this->suppliers() : [],
            'categories' => $this->categories(),
            'can' => $this->can($user),
        ]);
    }

    public function store(Request $request)
    {
        $p = OrnamentService::createProduct($request->only(['code', 'barcode', 'name_bn', 'name_en', 'category', 'cost_price', 'sale_price', 'low_stock_level']), $this->user());

        return redirect()->route('app.ornaments.show', $p->id)->with('success', __('ornaments.saved'));
    }

    public function update(Request $request, int $product)
    {
        OrnamentService::updateProduct($this->find($product), $request->only(['barcode', 'name_bn', 'name_en', 'category', 'cost_price', 'sale_price', 'low_stock_level', 'is_active']), $this->user());

        return back()->with('success', __('ornaments.saved'));
    }

    public function receive(Request $request, int $product)
    {
        OrnamentService::receive($this->find($product), $request->only(['client_uuid', 'quantity', 'unit_cost', 'source', 'paid_with', 'supplier_party_id', 'note']), $this->user());

        return back()->with('success', __('ornaments.received'));
    }

    public function adjust(Request $request, int $product)
    {
        OrnamentService::adjust($this->find($product), $request->only(['client_uuid', 'quantity_delta', 'reason']), $this->user());

        return back()->with('success', __('ornaments.adjusted'));
    }

    public function transfer(Request $request, int $product)
    {
        $data = $request->validate(['to_shop_id' => ['required', 'integer'], 'quantity' => ['required'], 'client_uuid' => ['required', 'string', 'max:64'], 'note' => ['nullable', 'string', 'max:500']]);
        OrnamentService::transfer($this->find($product), (int) $data['to_shop_id'], $data['quantity'], $data['client_uuid'], $this->user(), $data['note'] ?? null);

        return back()->with('success', __('ornaments.transferred'));
    }

    /** Browser-print labels for the chosen products (`ids[]`), `copies` each (1–50). No printer is driven or claimed. */
    public function labels(Request $request)
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:100'], 'ids.*' => ['integer'], 'copies' => ['nullable', 'integer', 'min:1', 'max:50']]);
        $products = OrnamentProduct::whereIn('id', $data['ids'])->orderBy('name_bn')->get();
        Activity::log('ornaments.labels.print', 'অর্নামেন্ট লেবেল প্রিন্ট: '.$products->count(), null, ['count' => $products->count(), 'codes' => $products->take(50)->pluck('code')->all()]);

        return Inertia::render('App/Ornaments/Labels', [
            'labels' => $products->map(fn (OrnamentProduct $p) => ['id' => $p->id, 'code' => $p->code, 'barcode' => $p->barcode ?: $p->code, 'name' => $p->name_bn, 'sale_price' => $p->sale_price])->values(),
            'copies' => (int) ($data['copies'] ?? 1),
            'shopName' => Tenancy::shop()->name,
        ]);
    }

    /** POS: active products by exact code/barcode or name, with this branch's quantity. */
    public function lookup(Request $request): JsonResponse
    {
        $request->validate(['q' => ['nullable', 'string', 'max:64']]);
        $q = trim((string) $request->query('q', ''));
        if ($q === '') {
            return response()->json(['products' => []]);
        }
        $rows = fn (Builder $b) => $b->select('p.id', 'p.code', 'p.name_bn', 'p.category', 'p.photo_path')->selectRaw('COALESCE(s.quantity, 0) as quantity')
            ->selectRaw(Exact::val('p.sale_price', Exact::M, 'sale_price'))->limit(10)->get();
        $exact = $rows($this->catalogue([])->where(fn ($w) => $w->where('p.code', $q)->orWhere('p.barcode', $q)));
        $like = '%'.addcslashes($q, '%_\\').'%';
        $found = $exact->isNotEmpty() ? $exact : $rows($this->catalogue([])->where(fn ($w) => $w->where('p.name_bn', 'like', $like)->orWhere('p.name_en', 'like', $like)
            ->orWhere('p.code', 'like', $like))->orderBy('p.name_bn'));

        return response()->json([
            'exact' => $exact->count() === 1,
            'products' => $found->map(fn ($r) => ['id' => (int) $r->id, 'code' => $r->code, 'photo' => \App\Support\Media\ProductPhoto::url('app.ornaments.photo', (int) $r->id, $r->photo_path), 'name' => $r->name_bn, 'category' => $r->category,
                'quantity' => (int) $r->quantity, 'sale_price' => Exact::str($r->sale_price, Exact::M)])->values(),
        ]);
    }

    // ------------------------------------------------------------------ helpers

    /** Products of this business, left-joined to the ACTING branch's stock, with the list filters applied. */
    private function catalogue(array $f): Builder
    {
        $shop = Tenancy::shop();
        $q = DB::table('ornament_products as p')->where('p.business_id', $shop->businessRootId())
            ->leftJoin('ornament_stocks as s', fn ($j) => $j->on('s.product_id', '=', 'p.id')->where('s.shop_id', '=', $shop->id));
        if (($f['inactive'] ?? '') !== '1') {
            $q->where('p.is_active', true);
        }
        if ($term = trim((string) ($f['q'] ?? ''))) {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $q->where(fn ($w) => $w->where('p.code', $term)->orWhere('p.barcode', $term)->orWhere('p.name_bn', 'like', $like)
                ->orWhere('p.name_en', 'like', $like)->orWhere('p.code', 'like', $like));
        }
        if (($c = trim((string) ($f['category'] ?? ''))) !== '') {
            $q->where('p.category', $c);
        }
        if (($f['low'] ?? '') === '1') {
            $q->where('p.low_stock_level', '>', 0)->whereRaw('COALESCE(s.quantity, 0) <= p.low_stock_level');
        }

        return $q;
    }

    private function find(int $id): OrnamentProduct
    {
        return OrnamentProduct::whereKey($id)->firstOrFail();   // BusinessIdScope: another business's product is a 404
    }

    private function productProps(OrnamentProduct $p, bool $seeCost): array
    {
        return [
            'id' => $p->id, 'code' => $p->code, 'barcode' => $p->barcode, 'name_bn' => $p->name_bn,
            'photo' => \App\Support\Media\ProductPhoto::url('app.ornaments.photo', $p->id, $p->getAttribute('photo_path')), 'name_en' => $p->name_en, 'category' => $p->category,
            'sale_price' => $p->sale_price, 'cost_price' => $seeCost ? $p->getAttribute('cost_price') : null,
            'low_stock_level' => $p->low_stock_level, 'is_active' => $p->is_active,
        ];
    }

    /** @return list<string> */
    private function categories(): array
    {
        return DB::table('ornament_products')->where('business_id', Tenancy::shop()->businessRootId())->whereNotNull('category')
            ->distinct()->orderBy('category')->limit(200)->pluck('category')->all();
    }

    /** @return list<array{id:int,name:string}> */
    private function otherBranches(): array
    {
        return Shop::withoutGlobalScopes()->whereIn('id', Tenancy::businessShopIds())->where('id', '!=', Tenancy::id())->orderBy('id')
            ->get(['id', 'name'])->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->all();
    }

    /** @return list<array{id:int,name:string}> */
    private function suppliers(): array
    {
        return Party::suppliers()->active()->orderBy('name')->limit(200)->get(['id', 'name'])->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->all();
    }

    private function can(User $user): array
    {
        return [
            'manage' => $user->hasPermission('inventory.manage'), 'adjust' => $user->hasPermission('inventory.adjust'),
            'transfer' => $user->hasPermission('inventory.transfer') && count(Tenancy::businessShopIds()) > 1,
            'labels' => $user->hasPermission('barcode.print'), 'seeCost' => $user->hasPermission('inventory.manage'),
        ];
    }

    private function user(): User
    {
        return Auth::guard('web')->user();
    }
}
