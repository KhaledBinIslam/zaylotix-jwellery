<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * "/" is the public home page for signed-out visitors; signed-in users are still sent to their dashboards.
 * The sign-in card on it uses the real, throttled login.store route.
 */
class LandingPageTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    public function test_a_guest_sees_the_landing_page_with_only_safe_props(): void
    {
        $this->createShopWithOwner(['name' => 'Secret Jewellers']);

        $response = $this->get('/')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('App/Landing')->where('subscriptionExpired', false)
                ->where('heroImage', is_file(public_path('images/landing/hero.jpg')) ? '/images/landing/hero.jpg' : null));

        $props = $response->viewData('page')['props'];
        $this->assertArrayNotHasKey('shops', $props);
        $this->assertNull($props['auth']['user'] ?? null);
        $json = json_encode($props);
        $this->assertStringNotContainsString('Secret Jewellers', $json);
        $this->assertStringNotContainsString('password', strtolower($json));
        $this->assertFalse($response->headers->has('X-Robots-Tag'));
    }

    public function test_signed_in_shop_user_and_admin_are_redirected_as_before(): void
    {
        [, $owner] = $this->createShopWithOwner();
        $this->actingAs($owner, 'web')->get('/')->assertRedirect(route('app.home'));
        auth('web')->logout();

        $admin = Admin::create(['name' => 'Admin', 'email' => 'landing-admin@test.com', 'password' => 'password']);
        $this->actingAs($admin, 'admin')->get('/')->assertRedirect(route('admin.dashboard'));
    }

    public function test_login_from_the_landing_card_works_end_to_end(): void
    {
        [, $owner] = $this->createShopWithOwner([], ['password' => 'Tr1ckyGold#Pass']);

        $this->from('/')->post(route('login.store'), ['login' => $owner->phone, 'password' => 'wrong-password'])
            ->assertRedirect('/')
            ->assertSessionHasErrors('login');
        $this->assertGuest('web');

        $this->from('/')->post(route('login.store'), ['login' => $owner->phone, 'password' => 'Tr1ckyGold#Pass', 'remember' => true])
            ->assertRedirect(route('app.home'));
        $this->assertAuthenticatedAs($owner, 'web');
    }

    public function test_the_landing_card_is_throttled_like_the_login_page(): void
    {
        [, $owner] = $this->createShopWithOwner([], ['password' => 'Tr1ckyGold#Pass']);

        for ($i = 0; $i < 5; $i++) {
            $this->from('/')->post(route('login.store'), ['login' => $owner->phone, 'password' => 'wrong']);
        }
        // even the right password is refused while locked out
        $this->from('/')->post(route('login.store'), ['login' => $owner->phone, 'password' => 'Tr1ckyGold#Pass'])
            ->assertRedirect('/')
            ->assertSessionHasErrors('login');
        $this->assertGuest('web');
    }

    public function test_robots_landing_indexable_login_admin_and_app_are_not(): void
    {
        $this->assertFalse($this->get('/')->headers->has('X-Robots-Tag'));
        $this->get('/login')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/admin/login')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/app/home')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_the_dedicated_login_page_still_works(): void
    {
        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page->component('App/Auth/Login'));
    }

    public function test_the_landing_html_carries_a_server_side_title_and_description(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<title inertia>Zaylotix Jewellery ERP[^<]+<\/title>/u', $html);
        $this->assertMatchesRegularExpression('/<meta name="description" content="Zaylotix Jewellery ERP[^"]+">/u', $html);
        $this->assertStringContainsString('color-scheme: light', $html);
        $this->assertStringNotContainsString('noindex', $html);

        // the description belongs to the landing page only
        $login = $this->get('/login')->getContent();
        $this->assertStringNotContainsString('<meta name="description"', $login);
    }

    public function test_the_subscription_expired_flag_reaches_the_landing_card(): void
    {
        $this->withSession(['subscription_expired' => true])->get('/')
            ->assertInertia(fn (Assert $page) => $page->component('App/Landing')->where('subscriptionExpired', true));
    }
}