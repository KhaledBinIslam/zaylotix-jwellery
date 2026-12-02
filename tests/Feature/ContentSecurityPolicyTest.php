<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/** Content-Security-Policy (nonce-based) and HSTS - see SecurityHeaders and 13_PRODUCTION_CHECKLIST.md section 6. */
class ContentSecurityPolicyTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    private function nonceFrom(string $csp): string
    {
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-([A-Za-z0-9_-]{22,})'/", $csp);
        preg_match("/'nonce-([A-Za-z0-9_-]+)'/", $csp, $m);

        return $m[1];
    }

    public function test_full_policy_is_sent_enforcing_by_default(): void
    {
        $response = $this->get('/login');
        $csp = $response->headers->get('Content-Security-Policy');

        $this->assertNotNull($csp);
        $this->assertNull($response->headers->get('Content-Security-Policy-Report-Only'));
        foreach (["default-src 'self'", "img-src 'self' data: blob:", "connect-src 'self'", "frame-ancestors 'none'",
            "base-uri 'self'", "form-action 'self'", "object-src 'none'"] as $directive) {
            $this->assertStringContainsString($directive, $csp);
        }
        $this->assertStringNotContainsString('unsafe-eval', $csp);
        $this->assertDoesNotMatchRegularExpression("/script-src[^;]*unsafe-inline/", $csp);
        // nonce is >= 128 bits: 16 random bytes => 22 base64url chars
        $this->assertGreaterThanOrEqual(22, strlen($this->nonceFrom($csp)));
    }

    public function test_nonce_is_unique_per_request(): void
    {
        $nonces = [];
        for ($i = 0; $i < 5; $i++) {
            $nonces[] = $this->nonceFrom($this->get('/login')->headers->get('Content-Security-Policy'));
        }
        $this->assertCount(5, array_unique($nonces));
    }

    public function test_every_inline_script_in_the_rendered_html_carries_the_header_nonce(): void
    {
        $response = $this->get('/login');
        $nonce = $this->nonceFrom($response->headers->get('Content-Security-Policy'));
        $html = $response->getContent();

        preg_match_all('/<script\b[^>]*>/i', $html, $tags);
        $this->assertGreaterThanOrEqual(2, count($tags[0]), 'theme bootstrap + Ziggy @routes expected');
        foreach ($tags[0] as $tag) {
            $this->assertStringContainsString('nonce="'.$nonce.'"', $tag, "script tag without the request nonce: {$tag}");
        }
        $this->assertStringNotContainsString('onclick=', $html);
    }

    public function test_admin_and_shop_app_responses_both_carry_the_policy(): void
    {
        [, $owner] = $this->createShopWithOwner();
        $app = $this->actingAs($owner, 'web')->get('/app/home');
        $this->assertStringContainsString("object-src 'none'", (string) $app->headers->get('Content-Security-Policy'));

        $admin = \App\Models\Admin::create(['name' => 'Admin', 'email' => 'csp-'.uniqid().'@test.com', 'password' => 'password']);
        $res = $this->actingAs($admin, 'admin')->get('/admin/dashboard');
        $this->assertStringContainsString("object-src 'none'", (string) $res->headers->get('Content-Security-Policy'));
    }

    public function test_report_only_mode_is_an_env_toggle(): void
    {
        config(['app.csp_report_only' => true]);
        $response = $this->get('/login');

        $this->assertNull($response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("default-src 'self'", (string) $response->headers->get('Content-Security-Policy-Report-Only'));
    }

    public function test_vite_dev_origin_is_never_allowed_outside_local(): void
    {
        $hot = public_path('hot');
        $existed = is_file($hot);
        if (! $existed) {
            file_put_contents($hot, 'http://127.0.0.1:5173');
        }
        try {
            $csp = $this->get('/login')->headers->get('Content-Security-Policy');
            $this->assertStringNotContainsString(':5173', $csp); // APP_ENV=testing is not local
        } finally {
            if (! $existed) {
                @unlink($hot);
            }
        }
    }

    public function test_hsts_only_on_secure_production_requests(): void
    {
        $this->assertNull($this->get('https://localhost/login')->headers->get('Strict-Transport-Security'), 'not production');

        $this->app['env'] = 'production';
        $this->assertNull($this->get('http://localhost/login')->headers->get('Strict-Transport-Security'), 'plain http');
        $this->assertStringContainsString('max-age=31536000', (string) $this->get('https://localhost/login')->headers->get('Strict-Transport-Security'));
    }
}