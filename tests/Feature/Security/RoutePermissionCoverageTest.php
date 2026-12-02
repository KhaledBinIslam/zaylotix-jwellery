<?php

namespace Tests\Feature\Security;

use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * A new module must not be able to ship an unprotected screen by forgetting a middleware.
 *
 * Every named shop-app route (`app.*`) has to be gated by a permission (`perm:<key>`), by owner-only access, or be
 * on the short list below of things any signed-in user legitimately does. And every permission key named by a route
 * gate has to exist in the catalogue, otherwise the gate would silently deny — or, worse, a typo'd key would be
 * "granted" to no one and nobody would notice until a customer complained.
 */
class RoutePermissionCoverageTest extends TestCase
{
    /** Routes open to ANY signed-in shop user (their own shell, session and notifications) — nothing that reads or writes business data. */
    private const OPEN_TO_ANY_SIGNED_IN_USER = [
        'app.home',
        'app.logout',
        'app.settings.lang',
        'app.notifications.read',
        'app.notifications.readAll',
        'app.branches.switch',
        'app.clientErrorLog.store',
        'app.csrfToken',
        'app.appVersion',
    ];

    /** @return list<LaravelRoute> */
    private function appRoutes(): array
    {
        return array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn (LaravelRoute $r) => is_string($r->getName()) && str_starts_with($r->getName(), 'app.'),
        ));
    }

    public function test_the_scan_actually_sees_the_app_routes(): void
    {
        $names = array_map(fn (LaravelRoute $r) => $r->getName(), $this->appRoutes());

        $this->assertGreaterThan(15, count($names), 'the scan found almost nothing — the test itself is broken');
        $this->assertContains('app.rates.index', $names);
        $this->assertContains('app.staff.index', $names);
    }

    public function test_every_app_route_is_permission_gated_owner_only_or_explicitly_open(): void
    {
        $ungated = [];

        foreach ($this->appRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            $gated = collect($middleware)->contains(fn ($m) => is_string($m) && (str_starts_with($m, 'perm:') || $m === 'owner'));

            if (! $gated && ! in_array($route->getName(), self::OPEN_TO_ANY_SIGNED_IN_USER, true)) {
                $ungated[] = $route->getName().'  ['.implode(', ', array_filter($middleware, 'is_string')).']';
            }
        }

        $this->assertSame([], $ungated, "These routes are reachable by any signed-in user. Add a `perm:` gate (or `owner`), or — only if they touch no business data — list them in OPEN_TO_ANY_SIGNED_IN_USER.");
    }

    public function test_every_shop_app_route_requires_a_signed_in_shop_user_with_an_active_subscription(): void
    {
        $open = [];

        foreach ($this->appRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            if (! in_array('shop', $middleware, true) || ! in_array('subscription', $middleware, true)) {
                $open[] = $route->getName();
            }
        }

        $this->assertSame([], $open);
    }

    public function test_every_permission_named_by_a_route_gate_exists_in_the_catalogue(): void
    {
        $catalogue = array_keys((array) config('staff_permissions'));
        $unknown = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $m) {
                if (is_string($m) && str_starts_with($m, 'perm:')) {
                    foreach (explode(',', substr($m, 5)) as $key) {
                        if (! in_array($key, $catalogue, true)) {
                            $unknown[] = ($route->getName() ?? $route->uri())." uses unknown permission '{$key}'";
                        }
                    }
                }
            }
        }

        $this->assertSame([], $unknown);
    }

    public function test_state_changing_app_routes_are_never_plain_gets(): void
    {
        // a GET must not change state (a link or prefetch would trigger it): only these verbs may carry the writes
        $suspicious = [];

        foreach ($this->appRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }
            if (preg_match('/\.(store|update|destroy|delete|approve|reject|toggle|switch|markRead|markAllRead|post|submit|cancel|accept|void|reverse)$/i', $route->getName())) {
                $suspicious[] = $route->getName();
            }
        }

        $this->assertSame([], $suspicious);
    }
}
