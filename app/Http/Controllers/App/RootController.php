<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;

/**
 * "/" has no public landing page: a signed-in shop user goes to their home, a signed-in platform
 * admin to the admin dashboard, anyone else to the login form. (A controller action rather than a
 * closure so `route:cache` can cache the whole route file.)
 */
class RootController extends Controller
{
    public function __invoke()
    {
        if (Auth::guard('web')->check()) {
            return redirect()->route('app.home');
        }

        if (Auth::guard('admin')->check()) {
            return redirect()->route('admin.dashboard');
        }

        return redirect()->route('login');
    }
}
