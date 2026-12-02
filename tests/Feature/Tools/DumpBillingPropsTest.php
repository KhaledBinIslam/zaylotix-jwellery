<?php

namespace Tests\Feature\Tools;

use App\Models\GatewayPayment;
use App\Models\PlatformGatewayCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * DEVELOPER TOOL, skipped unless INERTIA_FIXTURES is set. Opens the subscription renewal page through the real
 * controller (enabled + disabled platform gateways, renewal payments, a return from the gateway) and writes the
 * Inertia page objects as JSON for resources/js/__tests__/appBillingFromControllerProps.test.js.
 *
 *   (PowerShell, D:\jwellery)  $env:INERTIA_FIXTURES='<folder>'; npx vitest run appBillingFromControllerProps
 */
class DumpBillingPropsTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    public function test_dump_billing_page_props(): void
    {
        $dir = getenv('INERTIA_FIXTURES');
        if (! $dir) {
            $this->markTestSkipped('Developer tool: set INERTIA_FIXTURES to a folder to dump page props.');
        }
        @mkdir($dir, 0777, true);

        [$shop, $owner] = $this->createShopWithOwner(['monthly_fee' => 1500, 'plan' => 'standard', 'subscription_expiry' => now('Asia/Dhaka')->addDays(5)->toDateString()]);
        PlatformGatewayCredential::create(['provider' => 'bkash', 'credentials' => ['app_key' => 'DUMP-SECRET-KEY'], 'is_active' => true]);
        PlatformGatewayCredential::create(['provider' => 'sslcommerz', 'credentials' => ['store_passwd' => 'DUMP-SECRET-PW'], 'is_active' => true]);
        PlatformGatewayCredential::create(['provider' => 'nagad', 'credentials' => ['key' => 'DUMP-SECRET-N'], 'is_active' => false]);
        foreach ([['ZLXSUB-20261101-AAAA', 'completed'], ['ZLXSUB-20261201-BBBB', 'failed'], ['ZLXSUB-20261202-CCCC', 'pending']] as [$ref, $status]) {
            GatewayPayment::create(['shop_id' => $shop->id, 'provider' => 'bkash', 'reference' => $ref, 'amount' => 1500, 'status' => $status, 'checkout_payload' => ['purpose' => 'subscription_renewal', 'months' => 1]]);
        }

        $pages = [
            'App_Settings_SubscriptionRenewal' => '/app/subscription-renewal',
            'App_Settings_SubscriptionRenewal_Returned' => '/app/subscription-renewal?gateway_reference=ZLXSUB-20261202-CCCC&gateway_status=success',
        ];
        foreach ($pages as $name => $url) {
            $response = $this->actingAs($owner, 'web')->get($url);
            $response->assertOk();
            file_put_contents("{$dir}/{$name}.json", json_encode($response->viewData('page'), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $this->assertFileExists("{$dir}/{$name}.json");
        }
    }
}