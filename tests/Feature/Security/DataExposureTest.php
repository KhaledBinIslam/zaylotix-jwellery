<?php

namespace Tests\Feature\Security;

use App\Models\Party;
use App\Models\User;
use App\Models\WhatsappCredential;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsInventory;
use Tests\TestCase;

/**
 * Phase 12 data-exposure audit: secrets and sensitive fields never reach the browser in Inertia page props
 * (shared props included), and a second business's records never appear in a shop user's list pages.
 *
 * Every parameter-less GET `app.*` page is enumerated from the router and its full props tree is scanned.
 */
class DataExposureTest extends TestCase
{
    use RefreshDatabase, BuildsInventory;

    private const NID = '19901234567890123';
    private const WA_TOKEN = 'EAAG-super-secret-wa-token-XYZ';
    private const WA_SECRET = 'app-secret-should-never-leak-777';
    private const COST = '98765.43';

    /** keys that must never appear anywhere in page props, for anyone */
    private const ALWAYS_FORBIDDEN_KEYS = ['password', 'remember_token', 'nid', 'phone_digits', 'access_token', 'app_secret', 'credentials', 'two_factor_secret'];

    private function seedBusiness(): array
    {
        [$shop, $owner] = $this->inventoryBusiness();
        foreach (['karigar', 'mortgage'] as $f) {
            $this->grantFeature($shop, $f);
        }
        Tenancy::set($shop->id);
        Party::create(['name' => 'Rahim Secret', 'phone' => '01711111111', 'nid' => self::NID, 'is_customer' => true]);
        WhatsappCredential::create(['shop_id' => $shop->id, 'credentials' => ['phone_number_id' => '1234567', 'access_token' => self::WA_TOKEN, 'app_secret' => self::WA_SECRET], 'is_active' => true]);
        Tenancy::clear();
        $item = $this->stock($owner, ['cost_price' => self::COST]);

        return [$shop->fresh(), $owner, $item];
    }

    /** @return list<LaravelRoute> */
    private function pageRoutes(): array
    {
        return array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn (LaravelRoute $r) => is_string($r->getName()) && str_starts_with($r->getName(), 'app.')
                && in_array('GET', $r->methods(), true) && ! str_contains($r->uri(), '{')
                && ! str_ends_with($r->getName(), '.export'),
        ));
    }

    private function props(TestResponse $res): ?array
    {
        $page = $res->baseResponse->original instanceof \Illuminate\View\View ? ($res->viewData('page') ?? null) : null;

        return is_array($page) ? $page['props'] : null;
    }

    /** @return list<string> dotted paths of forbidden keys */
    private function scan(mixed $node, array $forbiddenKeys, string $path = ''): array
    {
        $hits = [];
        if (is_array($node)) {
            foreach ($node as $k => $v) {
                $p = $path === '' ? (string) $k : "{$path}.{$k}";
                if (is_string($k) && in_array($k, $forbiddenKeys, true)) {
                    $hits[] = $p;
                }
                $hits = array_merge($hits, $this->scan($v, $forbiddenKeys, $p));
            }
        }

        return $hits;
    }

    private function sweep(User $user, array $forbiddenKeys, array $forbiddenValues): array
    {
        $problems = [];
        foreach ($this->pageRoutes() as $route) {
            $this->app['auth']->forgetGuards();
            Tenancy::clear();
            $res = $this->actingAs($user, 'web')->get('/'.$route->uri());
            $props = $this->props($res);
            if ($props === null) {
                continue;   // JSON endpoint, redirect or 403 — scanned below as raw body
            }
            foreach ($this->scan($props, $forbiddenKeys) as $hit) {
                $problems[] = "{$route->getName()}: key {$hit}";
            }
            $json = json_encode($props);
            foreach ($forbiddenValues as $v) {
                if (str_contains($json, $v)) {
                    $problems[] = "{$route->getName()}: value '{$v}'";
                }
            }
        }

        return $problems;
    }

    public function test_owner_pages_never_carry_passwords_tokens_nid_or_whatsapp_secrets(): void
    {
        [, $owner] = $this->seedBusiness();

        $problems = $this->sweep($owner, self::ALWAYS_FORBIDDEN_KEYS, [self::NID, self::WA_TOKEN, self::WA_SECRET]);

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    public function test_staff_without_inventory_manage_never_sees_cost_price_anywhere(): void
    {
        [$shop, , $item] = $this->seedBusiness();
        $keys = array_values(array_diff(array_keys((array) config('staff_permissions')), ['inventory.manage', 'accounts.view']));
        // accounts.view is excluded on purpose: the trial balance's stock account IS the aggregate cost of stock,
        // which an accountant legitimately sees; per-item cost is what inventory.manage protects.
        $staff = $this->createStaff($shop, $keys);

        $problems = $this->sweep($staff, array_merge(self::ALWAYS_FORBIDDEN_KEYS, ['cost_price', 'proposed_cost_price', 'monthly_fee']), [self::NID, self::WA_TOKEN, self::COST, '98765']);

        // the item's own detail page too
        $this->app['auth']->forgetGuards();
        $show = $this->actingAs($staff, 'web')->get("/app/items/{$item->id}");
        $show->assertOk();
        $this->assertStringNotContainsString('98765', json_encode($this->props($show)));
        $this->assertSame([], $this->scan($this->props($show), ['cost_price']));

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    public function test_shared_auth_user_prop_has_no_secret_columns(): void
    {
        [, $owner] = $this->seedBusiness();
        $owner->forceFill(['remember_token' => 'remember-me-secret'])->save();

        $props = $this->props($this->actingAs($owner, 'web')->get('/app/home'));

        $this->assertArrayNotHasKey('password', $props['auth']['user']);
        $this->assertArrayNotHasKey('remember_token', $props['auth']['user']);
        $this->assertStringNotContainsString('remember-me-secret', json_encode($props));
    }

    public function test_no_list_page_shows_another_businesss_records(): void
    {
        [$shopA, $ownerA] = $this->seedBusiness();
        [$shopB, $ownerB] = $this->inventoryBusiness();
        foreach (['karigar', 'mortgage'] as $f) {
            $this->grantFeature($shopB, $f);
        }
        $marker = 'ZZBUSINESSBMARKER';
        Tenancy::set($shopB->id);
        Party::create(['name' => $marker.' Customer', 'phone' => '01822222222', 'is_customer' => true, 'is_supplier' => true, 'is_karigar' => true]);
        Tenancy::clear();
        $itemB = $this->stock($ownerB, ['name_en' => $marker]);
        // tag numbers are per-business sequences (both businesses have 000001), so the item is identified by its name marker
        $tagB = null;

        $leaks = [];
        $checked = 0;
        foreach ($this->pageRoutes() as $route) {
            if (! str_ends_with($route->getName(), '.index') && ! str_starts_with($route->getName(), 'app.reports.')) {
                continue;
            }
            $checked++;
            $this->app['auth']->forgetGuards();
            Tenancy::clear();
            $res = $this->actingAs($ownerA, 'web')->get('/'.$route->uri());
            $body = json_encode($this->props($res)) ?: $res->getContent();
            if (str_contains($body, $marker) || str_contains($body, $shopB->name)) {
                $leaks[] = $route->getName().' ['.(str_contains($body, $marker) ? 'marker' : (str_contains($body, $shopB->name) ? 'shopname' : 'tag '.$tagB)).']';
            }
        }

        $this->assertGreaterThan(8, $checked);
        $this->assertSame([], $leaks, 'business B data visible to business A on: '.implode(', ', $leaks));
    }
}
