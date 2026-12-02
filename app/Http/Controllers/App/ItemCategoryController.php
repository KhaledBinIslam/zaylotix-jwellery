<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\ItemCategory;
use App\Support\Activity;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The business's jewellery categories. The code is permanent; names, metal, order and the active flag may change. */
class ItemCategoryController extends Controller
{
    public function store(Request $request)
    {
        $root = Tenancy::shop()->businessRootId();
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32', 'regex:/^[a-z0-9-]+$/', Rule::unique('item_categories', 'code')->where('shop_id', $root)],
            'name_bn' => ['required', 'string', 'max:255'], 'name_en' => ['required', 'string', 'max:255'],
            'metal' => ['required', Rule::in(ItemCategory::METALS)],
        ]);
        $category = ItemCategory::create($data + ['is_system' => false, 'is_active' => true, 'sort' => 200]);
        Activity::log('inventory.category.create', "ক্যাটাগরি যোগ: {$category->code}", $category, ['code' => $category->code]);

        return back()->with('success', __('inventory.flash.category_saved'));
    }

    public function update(Request $request, ItemCategory $category)
    {
        $data = $request->validate([
            'name_bn' => ['sometimes', 'required', 'string', 'max:255'], 'name_en' => ['sometimes', 'required', 'string', 'max:255'],
            'metal' => ['sometimes', Rule::in(ItemCategory::METALS)], 'is_active' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:65000'],
        ]);
        $before = $category->only(array_keys($data));
        $category->update($data);
        Activity::log('inventory.category.update', "ক্যাটাগরি পরিবর্তন: {$category->code}", $category, ['before' => $before, 'after' => $category->only(array_keys($data))]);

        return back()->with('success', __('inventory.flash.category_saved'));
    }
}
