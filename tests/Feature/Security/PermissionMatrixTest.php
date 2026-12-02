<?php

namespace Tests\Feature\Security;

use App\Models\Feature;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\BuildsInventory;
use Tests\TestCase;

/**
 * Phase 12 authorization audit: the route gates are proven by REQUEST, not just by reading middleware lists.
 *
 * Routes are enumerated from the router at run time (no hard-coded list), so a route added by any module is covered
 * automatically. Route-model ids are filled with a non-existent id: a user lacking the key must get 403 — never 404 —
 * which proves the permission gate runs BEFORE the model lookup (no existence oracle for ids of records the user may
 * not see). A user holding the key must not get 403 (404/422/302/200 are all fine — they mean the gate let them in).
 */
class PermissionMatrixTest extends TestCase
{
    use RefreshDatabase, BuildsInventory;

    private const MISSING_ID = '987654';

    /** @return list<LaravelRoute> */
    private function appRoutes(): array
    {
        return array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn (LaravelRoute $r) => is_string($r->getName()) && str_starts_with($r->getName(), 'app.'),
        ));
    }

    /** @return list<string> */
    private function permKeys(LaravelRoute $r): array
    {
        $keys = [];
        foreach ($r->gatherMiddleware() as $m) {
            if (is_string($m) && str_starts_with($m, 'perm:')) {
                $keys[] = substr($m, 5);
            }
        }

        return $keys;
    }

    /** @return list<string> */
    private function featureKeys(LaravelRoute $r): array
    {
        $keys = [];
        foreach ($r->gatherMiddleware() as $m) {
            if (is_string($m) && str_starts_with($m, 'feature:')) {
                $keys[] = substr($m, 8);
            }
        }

        return $keys;
    }

    private function url(LaravelRoute $r): string
    {
        return '/'.ltrim(preg_replace('/\{[^}]+\}/', self::MISSING_ID, $r->uri()), '/');
    }

    private function hit(User $user, LaravelRoute $r): int
    {
        $method = collect($r->methods())->reject(fn ($m) => $m === 'HEAD')->first();
        $this->app['auth']->forgetGuards();
        \App\Support\Tenancy::clear();
        \App\Support\Tenancy::forgetShopCache();

        return $this->actingAs($user, 'web')
            ->withHeaders(['Accept' => 'text/html'])
            ->call($method, $this->url($r), [])
            ->getStatusCode();
    }

    private function shopWithAllFeatures(): array
    {
        [$shop, $owner] = $this->inventoryBusiness();
        $keys = collect($this->appRoutes())->flatMap(fn ($r) => $this->featureKeys($r))->unique();
        foreach ($keys as $k) {
            $this->grantFeature($shop, $k);
        }

        return [$shop->fresh(), $owner];
    }

    public function test_every_perm_gated_route_denies_a_user_lacking_exactly_that_key_and_admits_a_holder(): void
    {
        [$shop] = $this->shopWithAllFeatures();
        $catalogue = array_keys((array) config('staff_permissions'));

        $failures = [];
        $checked = 0;
        foreach ($this->appRoutes() as $route) {
            $keys = $this->permKeys($route);
            if ($keys === []) {
                continue;
            }
            foreach ($keys as $key) {
                $lacking = $this->createStaff($shop, array_values(array_diff($catalogue, [$key])));
                $status = $this->hit($lacking, $route);
                if ($status !== 403) {
                    $failures[] = "{$route->getName()} lacking '{$key}' got {$status} (expected 403".($status === 404 ? ' — model lookup runs before the gate' : '').')';
                }
            }
            $holder = $this->createStaff($shop, $keys);
            $status = $this->hit($holder, $route);
            if ($status === 403) {
                $failures[] = "{$route->getName()} holder of [".implode(',', $keys)."] got 403";
            }
            $checked++;
        }

        $this->assertGreaterThan(80, $checked, 'enumeration found too few perm-gated routes');
        $this->assertSame([], $failures, implode("\n", $failures));
    }

    public function test_owner_only_routes_deny_a_staff_member_holding_every_permission(): void
    {
        [$shop, $owner] = $this->shopWithAllFeatures();
        $all = $this->createStaff($shop, array_keys((array) config('staff_permissions')));

        $failures = [];
        $checked = 0;
        foreach ($this->appRoutes() as $route) {
            if (! in_array('owner', $route->gatherMiddleware(), true)) {
                continue;
            }
            $checked++;
            if (($s = $this->hit($all, $route)) !== 403) {
                $failures[] = "{$route->getName()} staff got {$s}";
            }
            if (($s = $this->hit($owner, $route)) === 403) {
                $failures[] = "{$route->getName()} owner got 403";
            }
        }

        $this->assertGreaterThan(3, $checked);
        $this->assertSame([], $failures, implode("\n", $failures));
    }

    public function test_feature_gated_routes_are_refused_without_the_feature_even_for_the_owner(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();   // no features granted

        $failures = [];
        $checked = 0;
        foreach ($this->appRoutes() as $route) {
            if ($this->featureKeys($route) === []) {
                continue;
            }
            $checked++;
            $s = $this->hit($owner, $route);
            if (! in_array($s, [403, 404], true)) {
                $failures[] = "{$route->getName()} without feature got {$s}";
            }
        }

        $this->assertGreaterThan(10, $checked);
        $this->assertSame([], $failures, implode("\n", $failures));
    }

    public function test_an_inactive_staff_member_holding_every_key_is_refused_everywhere_gated(): void
    {
        [$shop] = $this->shopWithAllFeatures();
        $inactive = $this->createStaff($shop, array_keys((array) config('staff_permissions')), ['is_active' => false]);

        $leaks = [];
        foreach ($this->appRoutes() as $route) {
            if ($this->permKeys($route) === [] || ! in_array('GET', $route->methods(), true)) {
                continue;
            }
            $s = $this->hit($inactive, $route);
            if ($s === 200) {
                $leaks[] = "{$route->getName()} {$s}";
            }
        }

        $this->assertSame([], $leaks);
    }
}
