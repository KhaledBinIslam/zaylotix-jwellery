<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Support\Dashboard\DashboardWidgets;
use App\Support\Tenancy;
use Inertia\Inertia;

/**
 * The owner's landing page. It shows ONLY figures that come from real records. Each module contributes its own
 * widgets (see App\Support\Dashboard\DashboardWidgets) once it exists; a module that has not been built has no
 * tile, and no number on this page is ever static or invented.
 */
class HomeController extends Controller
{
    public function index()
    {
        $shop = Tenancy::shop();

        return Inertia::render('App/Home', [
            'subscription' => [
                'days_left' => $shop->daysLeft(),
                'expiry' => $shop->subscriptionShop()->subscription_expiry?->toDateString(),
            ],
            'widgets' => DashboardWidgets::forCurrentUser(),
        ]);
    }
}
