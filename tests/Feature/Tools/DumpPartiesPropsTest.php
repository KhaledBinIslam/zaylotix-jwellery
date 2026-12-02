<?php

namespace Tests\Feature\Tools;

use App\Models\Party;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * DEVELOPER TOOL, skipped unless INERTIA_FIXTURES is set. Same idea as DumpInertiaPropsTest: writes the real Inertia
 * page objects of the customer / supplier screens so resources/js/__tests__/appPartiesFromControllerProps.test.js can
 * render the real Vue pages with them. Includes Bangla names, a supplier-only record and a duplicate-phone warning.
 */
class DumpPartiesPropsTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    public function test_dump_party_page_props(): void
    {
        $dir = getenv('INERTIA_FIXTURES');
        if (! $dir) {
            $this->markTestSkipped('Developer tool: set INERTIA_FIXTURES to a folder to dump page props.');
        }
        @mkdir($dir, 0777, true);

        [$shop, $owner] = $this->createShopWithOwner(['name' => 'রহমান জুয়েলার্স']);
        Tenancy::set($shop->id);
        $rahim = Party::create(['name' => 'আব্দুর রহিম', 'name_en' => 'Abdur Rahim', 'phone' => '01712345678', 'area' => 'আন্দরকিল্লা', 'address' => 'চট্টগ্রাম', 'email' => 'rahim@example.test',
            'birthday' => '1985-04-14', 'anniversary' => '2010-12-05', 'notes' => 'বিশেষ ক্রেতা', 'nid' => '1990123456789', 'credit_limit' => '150000', 'is_customer' => true, 'is_supplier' => true, 'created_by' => $owner->id]);
        Party::create(['name' => 'ফাতেমা বেগম', 'phone' => '+8801812345678', 'is_customer' => true]);
        Party::create(['name' => 'স্বর্ণ মহাজন', 'name_en' => 'Gold Mahajan', 'phone' => '01912345678', 'is_supplier' => true]);
        Party::create(['name' => 'পুরনো গ্রাহক', 'is_customer' => true, 'is_active' => false]);
        Tenancy::clear();

        $get = function (string $url) use ($owner) {
            $this->flushSession();
            $this->app['auth']->forgetGuards();

            return $this->actingAs($owner, 'web')->get($url);
        };
        $write = fn (string $name, $response) => file_put_contents("{$dir}/{$name}.json", json_encode($response->assertOk()->viewData('page'), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        $write('App_Customers_Index', $get('/app/customers?status=all'));
        $write('App_Customers_Show', $get("/app/customers/{$rahim->id}"));
        $write('App_Suppliers_Index', $get('/app/suppliers'));

        // a duplicate-phone warning, exactly as the page receives it after a refused save
        $this->actingAs($owner, 'web')->post('/app/customers', ['name' => 'অন্য কেউ', 'phone' => '+880 1712-345678'])->assertSessionHasErrors('phone');
        $write('App_Customers_Index_Duplicate', $this->actingAs($owner, 'web')->get('/app/customers'));

        $this->assertCount(4, array_merge(glob("{$dir}/App_Customers_*.json"), glob("{$dir}/App_Suppliers_*.json")));
    }
}
