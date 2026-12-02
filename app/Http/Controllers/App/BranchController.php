<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Lets an owner operate as a different branch of their own business without a
 * fresh login — same idea as Admin\ImpersonationController's session override,
 * one level lighter (no guard/login change; the owner stays logged in as
 * themselves, only Tenancy::id()'s resolution changes for the rest of this
 * session). Staff never see this: they are fixed to the single branch their
 * account was created under.
 *
 * Isolation: the target must share the owner's business root, otherwise 403 —
 * an owner can never switch into another business's shop.
 */
class BranchController extends Controller
{
    public function switch(Request $request, Shop $branch)
    {
        $user = Auth::guard('web')->user();
        abort_unless($user?->role === 'owner', 403);

        $ownShop = Shop::withoutGlobalScopes()->find($user->shop_id);
        abort_unless($ownShop, 403);
        abort_unless($ownShop->businessRootId() === $branch->businessRootId(), 403);

        $request->session()->put('active_branch_id', $branch->id);

        return redirect()->route('app.home');
    }
}
