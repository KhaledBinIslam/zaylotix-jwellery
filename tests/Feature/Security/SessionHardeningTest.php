<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * Phase 12: login throttling, session fixation, cookie flags and baseline security headers.
 */
class SessionHardeningTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    public function test_login_is_throttled_after_repeated_failures(): void
    {
        [, $owner] = $this->createShopWithOwner();
        RateLimiter::clear('');

        $statuses = [];
        for ($i = 0; $i < 25; $i++) {
            $statuses[] = $this->post('/login', ['login' => $owner->phone, 'password' => 'wrong-'.$i])->getStatusCode();
        }

        $this->assertContains(429, $statuses, 'login must be rate limited');
        $this->assertNotContains(429, array_slice($statuses, 0, 5), 'a few honest mistakes must not lock the user out');
        $this->assertGuest('web');

        // while locked (per-account LoginRequest limiter after 5 tries, route throttle:20,1 after 20), even the CORRECT password is refused
        $this->app['auth']->forgetGuards();
        $this->post('/login', ['login' => $owner->phone, 'password' => 'password']);
        $this->assertGuest('web');
    }

    public function test_the_session_id_is_regenerated_at_login_no_fixation(): void
    {
        [, $owner] = $this->createShopWithOwner();

        $this->get('/login');
        $before = session()->getId();
        $this->post('/login', ['login' => $owner->phone, 'password' => 'password'])->assertRedirect();

        $this->assertAuthenticatedAs($owner, 'web');
        $this->assertNotSame($before, session()->getId());
    }

    public function test_session_cookie_flags(): void
    {
        $this->assertTrue(config('session.http_only'));
        $this->assertSame('lax', config('session.same_site'));

        $prod = file_get_contents(base_path('.env.production.example'));
        $this->assertMatchesRegularExpression('/^SESSION_SECURE_COOKIE=true$/m', $prod);
        $this->assertMatchesRegularExpression('/^APP_DEBUG=false$/m', $prod);
        $this->assertMatchesRegularExpression('/^APP_ENV=production$/m', $prod);
    }

    public function test_security_headers_on_public_and_app_pages(): void
    {
        [, $owner] = $this->createShopWithOwner();

        foreach (['/login' => null, '/app/home' => $owner] as $url => $user) {
            $res = $user ? $this->actingAs($user, 'web')->get($url) : $this->get($url);
            $res->assertHeader('X-Frame-Options', 'SAMEORIGIN')
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
            $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        }
    }
}
