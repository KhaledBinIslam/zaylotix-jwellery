<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\Party;
use App\Models\Purity as PurityModel;
use App\Models\User;
use App\Support\Gold\RateBook;
use App\Support\Inventory\WeightView;
use App\Support\Sales\InvoiceService;
use App\Support\Sales\StaleQuoteException;
use App\Support\Tenancy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * The sell screen (Module 4). The browser never prices anything: every cart change asks quote() (debounced), and issue()
 * re-prices on the server and refuses a stale total with HTTP 409 and the fresh quote. A keyboard-wedge barcode scanner
 * simply types the tag/barcode into the search box; no scanner or printer is driven or claimed to work.
 */
class PosController extends Controller
{
    public function index()
    {
        $user = $this->user();
        $shop = Tenancy::shop();
        $branchId = $shop->isBranch() ? $shop->id : null;
        $rates = [];
        foreach (PurityModel::where('is_active', true)->orderBy('sort')->orderBy('id')->get() as $p) {
            $rate = $p->isConfigured() ? RateBook::current($p, $branchId) : null;
            $rates[] = ['code' => $p->code, 'label_bn' => $p->label_bn, 'label_en' => $p->label_en, 'per_bhori' => $rate?->rate_per_bhori];
        }

        return Inertia::render('App/Pos/Index', [
            'methods' => \App\Models\InvoicePayment::METHODS,
            'rates' => $rates,
            // Module 5: the old-gold exchange section (purities with today's rate, the shop's deduction %)
            'oldGold' => $user->hasPermission('oldgold.manage') ? OldGoldController::formProps() : null,
            // ornaments sold by the piece: the section appears only when the shop has the feature
            'ornaments' => \App\Support\Ornaments\OrnamentService::enabled($shop),
            'can' => [
                'discount' => $user->hasPermission('sales.discount'),
                'credit' => $user->hasPermission('sales.credit'),
                'viewInvoices' => $user->hasPermission('sales.view'),
            ],
        ]);
    }

    /** Search the acting branch's IN-STOCK pieces by tag/barcode/name (`q`), or active customers (`customer`). */
    public function lookup(Request $request): JsonResponse
    {
        $request->validate(['q' => ['nullable', 'string', 'max:64'], 'customer' => ['nullable', 'string', 'max:64']]);

        if ($term = trim((string) $request->query('customer', ''))) {
            $parties = Party::customers()->active()->search($term)->orderBy('name')->limit(10)->get(['id', 'name', 'name_en', 'phone', 'area']);

            return response()->json(['customers' => $parties->map(fn (Party $p) => $p->only(['id', 'name', 'name_en', 'phone', 'area']))->values()]);
        }

        $q = trim((string) $request->query('q', ''));
        if ($q === '') {
            return response()->json(['items' => []]);
        }
        $exact = Item::where('status', Item::IN_STOCK)->where(fn ($w) => $w->where('tag_no', $q)->orWhere('barcode', $q))->with('purity:id,code')->limit(1)->get();
        $items = $exact->isNotEmpty() ? $exact : Item::where('status', Item::IN_STOCK)
            ->where(fn ($w) => $w->where('tag_no', 'like', '%'.addcslashes($q, '%_\\').'%')->orWhere('name_bn', 'like', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('name_en', 'like', '%'.addcslashes($q, '%_\\').'%')->orWhere('design_no', $q))
            ->with('purity:id,code')->orderByDesc('id')->limit(10)->get();

        return response()->json([
            'exact' => $exact->isNotEmpty(),
            'items' => $items->map(fn (Item $i) => [
                'id' => $i->id, 'tag_no' => $i->tag_no, 'name' => $i->name_bn ?: $i->name_en,
                'photo' => \App\Support\Media\ProductPhoto::url('app.items.photo', $i->id, $i->photo_path), 'purity' => $i->purity?->code,
                'net_weight' => WeightView::of($i->net_weight),
            ])->values(),
        ]);
    }

    public function quote(Request $request): JsonResponse
    {
        return response()->json(InvoiceService::quoteWithPayments($request->only(['items', 'ornaments', 'payments', 'old_gold'])));
    }

    public function issue(Request $request): JsonResponse
    {
        try {
            $invoice = InvoiceService::issue($request->only(['client_uuid', 'items', 'ornaments', 'payments', 'party_id', 'expected_total', 'old_gold']), $this->user());
        } catch (StaleQuoteException $e) {
            return response()->json(['message' => $e->getMessage(), 'stale' => true, 'quote' => $e->quote], 409);
        }

        return response()->json(['id' => $invoice->id, 'number' => $invoice->number, 'url' => route('app.invoices.show', $invoice->id)]);
    }

    private function user(): User
    {
        return Auth::guard('web')->user();
    }
}
