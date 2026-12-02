<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\StockTransfer;
use App\Support\Inventory\StockService;
use App\Support\Inventory\WeightView;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * Branch-to-branch transfers. The page is relative to the ACTING branch (an owner switches branch to act for another):
 * incoming = waiting for this branch to accept, outgoing = sent from this branch. A transfer this branch is not part of is a 404.
 */
class TransferController extends Controller
{
    public function index()
    {
        $me = Tenancy::id();
        $q = fn () => StockTransfer::with(['item.category:id,name_bn,name_en', 'item.purity:id,code', 'fromShop:id,name', 'toShop:id,name', 'requester:id,name', 'decider:id,name']);

        return Inertia::render('App/Transfers/Index', [
            'incoming' => $q()->where('to_shop_id', $me)->where('status', 'pending')->orderByDesc('id')->get()->map(fn ($t) => $this->row($t)),
            'outgoing' => $q()->where('from_shop_id', $me)->where('status', 'pending')->orderByDesc('id')->get()->map(fn ($t) => $this->row($t)),
            'recent' => $q()->where(fn ($w) => $w->where('to_shop_id', $me)->orWhere('from_shop_id', $me))->where('status', '!=', 'pending')
                ->orderByDesc('id')->limit(20)->get()->map(fn ($t) => $this->row($t)),
            'branch' => ['id' => $me, 'name' => Tenancy::shop()->name],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['item_id' => ['required', 'integer'], 'to_shop_id' => ['required', 'integer'], 'note' => ['nullable', 'string', 'max:500']]);
        $item = Item::findOrFail($data['item_id']);   // the acting branch's own piece
        StockService::requestTransfer($item, (int) $data['to_shop_id'], $data['note'] ?? null, Auth::guard('web')->id());

        return back()->with('success', __('inventory.flash.transfer_requested'));
    }

    public function accept(StockTransfer $transfer)
    {
        StockService::acceptTransfer($this->mine($transfer), Auth::guard('web')->id());

        return back()->with('success', __('inventory.flash.transfer_accepted'));
    }

    public function reject(Request $request, StockTransfer $transfer)
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        StockService::rejectTransfer($this->mine($transfer), $data['note'] ?? null, Auth::guard('web')->id());

        return back()->with('success', __('inventory.flash.transfer_rejected'));
    }

    public function cancel(Request $request, StockTransfer $transfer)
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        StockService::cancelTransfer($this->mine($transfer), $data['note'] ?? null, Auth::guard('web')->id());

        return back()->with('success', __('inventory.flash.transfer_cancelled'));
    }

    /** a transfer the acting branch is not a party to does not exist for it */
    private function mine(StockTransfer $t): StockTransfer
    {
        abort_unless(in_array(Tenancy::id(), [(int) $t->from_shop_id, (int) $t->to_shop_id], true), 404);

        return $t;
    }

    /** @return array<string,mixed> */
    private function row(StockTransfer $t): array
    {
        $i = $t->item;

        return [
            'id' => $t->id, 'status' => $t->status, 'note' => $t->note, 'decision_note' => $t->decision_note,
            'from' => $t->fromShop?->name, 'to' => $t->toShop?->name, 'requested_by' => $t->requester?->name, 'decided_by' => $t->decider?->name,
            'created_at' => $t->created_at->format('d M Y, h:i A'), 'decided_at' => $t->decided_at?->format('d M Y, h:i A'),
            'item' => $i ? [
                'id' => $i->id, 'tag_no' => $i->tag_no, 'category' => $i->category ? ['name_bn' => $i->category->name_bn, 'name_en' => $i->category->name_en] : null,
                'purity' => $i->purity?->code, 'net' => WeightView::of($i->net_weight), 'fine' => WeightView::of($i->fine_weight),
            ] : null,
        ];
    }
}
