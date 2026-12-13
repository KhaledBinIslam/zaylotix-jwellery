<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\OrnamentProduct;
use App\Models\Scopes\TenantScope;
use App\Support\Activity;
use App\Support\Media\ProductPhoto;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/** Show, add, replace and remove the picture of a gold piece or an ornament. */
class ProductPhotoController extends Controller
{
    public function item(int $id)
    {
        return ProductPhoto::response($this->findItem($id)->photo_path);
    }

    public function storeItem(Request $request, int $id)
    {
        $item = $this->findItem($id);

        return $this->save($request, 'items', $item->id, $item->tag_no);
    }

    public function removeItem(int $id)
    {
        $item = $this->findItem($id);

        return $this->remove('items', $item->id, $item->tag_no);
    }

    public function ornament(int $id)
    {
        return ProductPhoto::response($this->findOrnament($id)->getAttribute('photo_path'));
    }

    public function storeOrnament(Request $request, int $id)
    {
        $p = $this->findOrnament($id);

        return $this->save($request, 'ornament_products', $p->id, $p->code);
    }

    public function removeOrnament(int $id)
    {
        $p = $this->findOrnament($id);

        return $this->remove('ornament_products', $p->id, $p->code);
    }

    private function save(Request $request, string $table, int $id, string $code)
    {
        $request->validate(['photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:8192', 'dimensions:max_width=6000,max_height=6000']]);
        $business = Tenancy::shop()->businessRootId();
        try {
            $path = ProductPhoto::store((string) $request->file('photo')->get(), $business);
        } catch (InvalidArgumentException) {
            return back()->withErrors(['photo' => __('validation.image', ['attribute' => 'photo'])]);
        }
        ProductPhoto::assign($table, $id, $business, $path);
        Activity::log('products.photo.saved', 'পণ্যের ছবি যোগ করা হয়েছে: '.$code, null, ['code' => $code]);

        return back();
    }

    private function remove(string $table, int $id, string $code)
    {
        ProductPhoto::assign($table, $id, Tenancy::shop()->businessRootId(), null);
        Activity::log('products.photo.removed', 'পণ্যের ছবি মুছে ফেলা হয়েছে: '.$code, null, ['code' => $code]);

        return back();
    }

    /** Same rule as the item page: the owner sees every branch of the business, staff only their own. */
    private function findItem(int $id): Item
    {
        $q = Item::withoutGlobalScope(TenantScope::class)->where('business_id', Tenancy::shop()->businessRootId());
        if (! Auth::guard('web')->user()->isOwner()) {
            $q->where('shop_id', Tenancy::id());
        }

        return $q->findOrFail($id);
    }

    private function findOrnament(int $id): OrnamentProduct
    {
        return OrnamentProduct::whereKey($id)->firstOrFail();   // business scope: another business's product is a 404
    }
}
