<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\StockAdjustment;
use App\Support\Inventory\ItemInput;
use App\Support\Inventory\StockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Weight / purity / cost corrections (maker–checker). The rules live in StockService. */
class ItemAdjustmentController extends Controller
{
    public function store(Request $request, int $item)
    {
        $locked = Item::findOrFail($item);   // the acting branch's own item
        $data = $request->validate([
            'gross' => ['required', 'array'], 'gross.mode' => ['nullable', Rule::in(['gram', 'traditional'])], 'gross.*' => ['nullable', 'max:20'],
            'stone' => ['nullable', 'array'], 'stone.mode' => ['nullable', Rule::in(['gram', 'traditional'])], 'stone.*' => ['nullable', 'max:20'],
            'purity_id' => ['nullable', 'integer'], 'cost_price' => ['nullable', 'max:20'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $proposal = [
            'gross_weight' => ItemInput::grams($request->input('gross', []), 'gross_weight'),
            'stone_weight' => ItemInput::grams($request->input('stone', []), 'stone_weight'),
        ];
        if ($request->filled('purity_id')) {
            $proposal['purity_id'] = $request->input('purity_id');
        }
        if ($request->filled('cost_price') && Auth::guard('web')->user()->hasPermission('inventory.manage')) {
            $proposal['cost_price'] = $request->input('cost_price');   // only someone who may see/enter cost can propose one
        }
        StockService::requestAdjustment($locked, $proposal, $data['reason'], Auth::guard('web')->id());

        return back()->with('success', __('inventory.flash.adjustment_requested'));
    }

    public function approve(Request $request, int $item, StockAdjustment $adjustment)
    {
        abort_unless((int) $adjustment->item_id === $item, 404);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        StockService::approveAdjustment($adjustment, Auth::guard('web')->user(), $data['note'] ?? null);

        return back()->with('success', __('inventory.flash.adjustment_approved'));
    }

    public function reject(Request $request, int $item, StockAdjustment $adjustment)
    {
        abort_unless((int) $adjustment->item_id === $item, 404);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        StockService::rejectAdjustment($adjustment, Auth::guard('web')->user(), $data['note'] ?? null);

        return back()->with('success', __('inventory.flash.adjustment_rejected'));
    }
}
