<?php

namespace Tests\Feature\Tools;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * DEVELOPER TOOL, skipped unless INERTIA_FIXTURES is set. Opens the public home page "/" as a guest through the real
 * controller and writes the Inertia page object as JSON for resources/js/__tests__/appLandingFromControllerProps.test.js.
 *
 *   (PowerShell, D:\jwellery)  $env:INERTIA_FIXTURES='<folder>'; npx vitest run appLandingFromControllerProps
 */
class DumpLandingPropsTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    public function test_dump_landing_page_props(): void
    {
        $dir = getenv('INERTIA_FIXTURES');
        if (! $dir) {
            $this->markTestSkipped('Developer tool: set INERTIA_FIXTURES to a folder to dump page props.');
        }
        @mkdir($dir, 0777, true);

        $this->createShopWithOwner(['name' => 'DUMP-PRIVATE-SHOP']);

        $response = $this->get('/');
        $response->assertOk();
        file_put_contents("{$dir}/App_Landing.json", json_encode($response->viewData('page'), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $this->assertFileExists("{$dir}/App_Landing.json");
    }
}
