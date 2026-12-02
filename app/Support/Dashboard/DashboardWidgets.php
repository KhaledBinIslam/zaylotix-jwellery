<?php

namespace App\Support\Dashboard;

use Illuminate\Support\Facades\Auth;

/**
 * Collects the owner-dashboard tiles each module contributes.
 *
 * A module registers a provider class in config('zaylotix.dashboard_providers'). A provider is any class with
 * `permission(): ?string` (the permission needed to see its tiles) and `widgets(): array` returning a list of
 * ['key','label','value','sub'?,'tone'?]. Providers read REAL records only; they must return [] when there is
 * nothing to show rather than a zero placeholder.
 *
 * A failing provider never takes the whole page down: it is skipped and logged, because the owner must still be
 * able to reach every other module from Home.
 */
class DashboardWidgets
{
    /** @return list<array<string,mixed>> */
    public static function forCurrentUser(): array
    {
        $user = Auth::guard('web')->user();
        $out = [];

        foreach ((array) config('zaylotix.dashboard_providers', []) as $class) {
            try {
                $provider = app($class);
                $permission = $provider->permission();
                if ($permission && ! $user?->hasPermission($permission)) {
                    continue;
                }
                foreach ($provider->widgets() as $widget) {
                    $out[] = $widget;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $out;
    }
}
