<?php

namespace Tests\Feature;

use App\Models\GatewayPayment;
use App\Models\PlatformGatewayCredential;
use App\Support\Gateways\BkashDriver;
use App\Support\Gateways\GatewayDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/** The owner-only subscription renewal page (SubscriptionRenewalController) â€” props, permissions, isolation, secrets. */
class SubscriptionRenewalPageTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    private const SECRET = 'PLATFORM-SECRET-app-key-9f3c';

    private function credential(string $provider, bool $active = true): void
    {
        PlatformGatewayCredential::create([
            'provider' => $provider,
            'credentials' => ['app_key' => self::SECRET, 'app_secret' => self::SECRET.'-2', 'username' => 'zlx', 'password' => self::SECRET.'-pw'],
            'is_active' => $active,
        ]);
    }

    private function payment(int $shopId, string $ref, string $status = 'pending', string $purpose = 'subscription_renewal'): GatewayPayment
    {
        return GatewayPayment::create(['shop_id' => $shopId, 'provider' => 'bkash', 'reference' => $ref, 'amount' => 1500,
            'status' => $status, 'checkout_payload' => ['purpose' => $purpose, 'months' => 1]]);
    }

    public function test_owner_gets_the_inertia_page_with_only_enabled_providers_and_no_secrets(): void
    {
        [$shop, $owner] = $this->createShopWithOwner(['monthly_fee' => 1500, 'plan' => 'standard', 'subscription_expiry' => now('Asia/Dhaka')->addDays(10)->toDateString()]);
        $this->credential('bkash');
        $this->credential('nagad', false);
        $this->payment($shop->id, 'ZLXSUB-A', 'completed');

        $response = $this->actingAs($owner, 'web')->get('/app/subscription-renewal');

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('App/Settings/SubscriptionRenewal')
            ->where('subscription.plan', 'standard')
            ->where('subscription.monthly_fee', 1500)
            ->where('subscription.days_left', 10)
            ->where('providers', ['bkash'])
            ->where('payments.0.reference', 'ZLXSUB-A')
            ->where('payments.0.status', 'completed')
            ->where('returned', null));
        $this->assertStringNotContainsString(self::SECRET, json_encode($response->viewData('page')));
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
    }

    public function test_a_json_request_still_gets_the_original_json_shape(): void
    {
        [, $owner] = $this->createShopWithOwner(['monthly_fee' => 900, 'plan' => 'basic']);
        $this->credential('sslcommerz');

        $res = $this->actingAs($owner, 'web')->getJson('/app/subscription-renewal')->assertOk();
        $res->assertJson(['plan' => 'basic', 'monthly_fee' => 900, 'providers' => ['sslcommerz']]);
        $this->assertStringNotContainsString(self::SECRET, $res->getContent());
    }

    public function test_staff_cannot_open_or_initiate_even_with_every_permission(): void
    {
        [$shop] = $this->createShopWithOwner(['monthly_fee' => 900]);
        $this->credential('bkash');
        $staff = $this->createStaff($shop, array_keys(config('staff_permissions')));

        $this->actingAs($staff, 'web')->get('/app/subscription-renewal')->assertForbidden();
        $this->actingAs($staff, 'web')->postJson('/app/subscription-renewal/bkash/initiate')->assertForbidden();
        $this->assertSame(0, GatewayPayment::count());
    }

    public function test_history_and_return_reference_are_isolated_per_shop(): void
    {
        [$shopA, $ownerA] = $this->createShopWithOwner(['monthly_fee' => 900]);
        [$shopB] = $this->createShopWithOwner(['monthly_fee' => 900]);
        $this->payment($shopA->id, 'ZLXSUB-MINE');
        $this->payment($shopB->id, 'ZLXSUB-OTHER');
        $this->payment($shopA->id, 'POS-SALE-1', 'completed', 'customer_checkout');

        $this->actingAs($ownerA, 'web')->get('/app/subscription-renewal?gateway_reference=ZLXSUB-OTHER')
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments', 1)
                ->where('payments.0.reference', 'ZLXSUB-MINE')
                ->where('returned', null));

        $this->actingAs($ownerA, 'web')->get('/app/subscription-renewal?gateway_reference=ZLXSUB-MINE')
            ->assertInertia(fn (Assert $page) => $page->where('returned.reference', 'ZLXSUB-MINE')->where('returned.status', 'pending'));

        $this->actingAs($ownerA, 'web')->getJson('/app/subscription-renewal/status/ZLXSUB-OTHER')->assertNotFound();
        $this->actingAs($ownerA, 'web')->getJson('/app/subscription-renewal/status/ZLXSUB-MINE')->assertOk()->assertJson(['status' => 'pending']);
    }

    public function test_initiate_returns_the_gateway_url_and_refuses_a_disabled_provider(): void
    {
        [$shop, $owner] = $this->createShopWithOwner(['monthly_fee' => 1200]);
        $this->credential('bkash');
        $this->credential('nagad', false);
        $this->app->bind(BkashDriver::class, fn () => new class implements GatewayDriver {
            public function requiredCredentialFields(): array { return []; }
            public function initiate(\App\Models\GatewayPayment $payment, array $credentials): string { return 'https://sandbox.example/pay/'.$payment->reference; }
            public function verifyWebhook(Request $request, array $credentials): ?array { return null; }
        });

        $res = $this->actingAs($owner, 'web')->postJson('/app/subscription-renewal/bkash/initiate')->assertOk();
        $this->assertStringStartsWith('https://sandbox.example/pay/ZLXSUB-', $res->json('redirect_url'));
        $this->assertStringNotContainsString(self::SECRET, $res->getContent());
        $this->assertSame(1200.0, (float) GatewayPayment::where('shop_id', $shop->id)->value('amount'));

        $this->actingAs($owner, 'web')->postJson('/app/subscription-renewal/nagad/initiate')->assertStatus(422);
        $this->actingAs($owner, 'web')->postJson('/app/subscription-renewal/paypal/initiate')->assertNotFound();
    }
}
