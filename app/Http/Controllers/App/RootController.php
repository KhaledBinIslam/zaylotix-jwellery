<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * "/": a signed-in shop user goes to their home, a signed-in platform admin to the admin dashboard, anyone else
 * sees the public home page (App/Landing) with a sign-in card that posts to the same throttled login.store route
 * as /login. Only the subscription-expired flash flag is passed - no counts, no business data.
 * (A controller action rather than a closure so `route:cache` can cache the whole route file.)
 */
class RootController extends Controller
{
    public function __invoke(Request $request)
    {
        if (Auth::guard('web')->check()) {
            return redirect()->route('app.home');
        }

        if (Auth::guard('admin')->check()) {
            return redirect()->route('admin.dashboard');
        }

        return Inertia::render('App/Landing', [
            'subscriptionExpired' => (bool) $request->session()->get('subscription_expired', false),
            // Optional photo slot: rendered only once someone places public/images/landing/hero.jpg.
            'heroImage' => is_file(public_path('images/landing/hero.jpg')) ? '/images/landing/hero.jpg' : null,
        ]);
    }
}
