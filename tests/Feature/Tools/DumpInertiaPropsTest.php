<?php

namespace Tests\Feature\Tools;

use App\Support\Activity;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * DEVELOPER TOOL, skipped unless INERTIA_FIXTURES is set.
 *
 * Opens every shop-app page through the real controllers with realistic data and writes each Inertia page object
 * (component + props) as JSON into the folder named by INERTIA_FIXTURES. The front-end test
 * resources/js/__tests__/appPagesFromControllerProps.test.js then renders the real Vue pages with exactly those
 * props, and fails on a Vue warning or on "undefined"/"NaN"/"[object Object]" in the output. That catches the class of
 * bug neither the PHP tests nor `vite build` can: the server renamed or dropped a prop and the page now renders blank.
 *
 *   INERTIA_FIXTURES=<folder> php artisan test tests/Feature/Tools
 *   (PowerShell, from D:\jwellery)  $env:INERTIA_FIXTURES='<folder>'; npx vitest run appPagesFromControllerProps
 *
 * Add every new shop-app page to $pages below in the same change that creates it.
 */
class DumpInertiaPropsTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    public function test_dump_real_page_props(): void
    {
        $dir = getenv('INERTIA_FIXTURES');
        if (! $dir) {
            $this->markTestSkipped('Developer tool: set INERTIA_FIXTURES to a folder to dump page props.');
        }
        @mkdir($dir, 0777, true);

        [$shop, $owner] = $this->createShopWithOwner(['name' => 'রহমান জুয়েলার্স', 'name_en' => 'Rahman Jewellers']);
        $this->seedPurities($shop);
        $this->createBranch($shop, ['name' => 'রহমান – মিরপুর']);
        $this->createStaff($shop, ['rates.view', 'calculator.use'], ['name' => 'Karim']);

        $p22 = $this->purityId($shop, '22K');
        $p21 = $this->purityId($shop, '21K');
        $this->actingAs($owner, 'web')->post('/app/rates', ['rates' => [$p22 => '118000', $p21 => '112500'], 'source' => 'manual'])->assertSessionHasNoErrors();
        $this->actingAs($owner, 'web')->post('/app/rates', ['rates' => [$p22 => '118500'], 'source' => 'manual'])->assertSessionHasNoErrors();

        Tenancy::set($shop->id);
        Activity::log('rate.update', 'Updated 22K rate', null, ['from' => '118000.00', 'to' => '118500.00'], sensitive: true);
        Activity::log('staff.create', 'Added staff Karim');
        Tenancy::clear();

        // file name => [who, url]
        $pages = [
            'App_Auth_Login' => ['guest', '/login'],
            'App_Home' => ['owner', '/app/home'],
            'App_Rates_Index' => ['owner', '/app/rates'],
            'App_Calculator_Index' => ['owner', '/app/calculator'],
            'App_Converter_Index' => ['owner', '/app/converter'],
            'App_Staff_Index' => ['owner', '/app/staff'],
            'App_Settings_Index' => ['owner', '/app/settings'],
            'App_Activity_Index' => ['owner', '/app/activity'],
        ];

        foreach ($pages as $name => [$who, $url]) {
            $this->flushSession();
            $this->app['auth']->forgetGuards();
            $response = $who === 'guest' ? $this->get($url) : $this->actingAs($owner, 'web')->get($url);
            $response->assertOk();
            file_put_contents("{$dir}/{$name}.json", json_encode($response->viewData('page'), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }

        $this->assertCount(count($pages), glob("{$dir}/App_*.json"));
    }
}
