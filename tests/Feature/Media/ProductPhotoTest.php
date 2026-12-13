<?php

namespace Tests\Feature\Media;

use App\Models\Shop;
use App\Support\Media\DemoPhotos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/** Product pictures: stored privately, re-encoded, only shown to the business that owns them. */
class ProductPhotoTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    private function demo(): Shop
    {
        Artisan::call('zaylotix:demo:create', ['--force' => true, '--scale' => 1]);

        return Shop::withoutGlobalScopes()->whereNull('parent_shop_id')->where('account_type', 'demo')->firstOrFail();
    }

    private function owner(Shop $shop): \App\Models\User
    {
        return \App\Models\User::withoutGlobalScopes()->where('shop_id', $shop->id)->where('role', 'owner')->firstOrFail();
    }

    public function test_a_new_demo_has_a_picture_on_every_product_and_they_can_be_changed_and_removed(): void
    {
        Storage::fake('local');
        $shop = $this->demo();
        $owner = $this->owner($shop);
        $this->assertSame(0, DB::table('items')->where('business_id', $shop->id)->whereNull('photo_path')->count());
        $this->assertSame(0, DB::table('ornament_products')->where('business_id', $shop->id)->whereNull('photo_path')->count());

        $product = (int) DB::table('ornament_products')->where('business_id', $shop->id)->value('id');
        $shared = DB::table('ornament_products')->where('id', $product)->value('photo_path');
        // a second product shows the same picture (at this small scale the sample may not have shared it already)
        DB::table('ornament_products')->where('business_id', $shop->id)->where('id', '!=', $product)->limit(1)->update(['photo_path' => $shared]);
        $this->actingAs($owner, 'web')->get("/app/ornaments/{$product}/photo")->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        // a large upload is stored small, as a JPEG, in the business's own folder
        $this->actingAs($owner, 'web')->post("/app/ornaments/{$product}/photo", ['photo' => UploadedFile::fake()->image('big.png', 2400, 1200)])
            ->assertRedirect()->assertSessionHasNoErrors();
        $path = DB::table('ornament_products')->where('id', $product)->value('photo_path');
        $this->assertStringStartsWith("products/{$shop->id}/", $path);
        $this->assertStringEndsWith('.jpg', $path);
        [$w, $h] = getimagesizefromstring(Storage::disk('local')->get($path));
        $this->assertSame([900, 450], [$w, $h]);
        $this->assertTrue(Storage::disk('local')->exists($shared), 'a picture other products still use is kept');

        $this->actingAs($owner, 'web')->delete("/app/ornaments/{$product}/photo")->assertRedirect();
        $this->assertNull(DB::table('ornament_products')->where('id', $product)->value('photo_path'));
        $this->assertFalse(Storage::disk('local')->exists($path), 'an unused picture is removed');
        $this->actingAs($owner, 'web')->get("/app/ornaments/{$product}/photo")->assertNotFound();

        $item = (int) DB::table('items')->where('business_id', $shop->id)->value('id');
        $this->actingAs($owner, 'web')->post("/app/items/{$item}/photo", ['photo' => UploadedFile::fake()->image('a.jpg', 300, 300)])->assertSessionHasNoErrors();
        $this->actingAs($owner, 'web')->get("/app/items/{$item}/photo")->assertOk();
    }

    public function test_another_business_can_neither_see_nor_change_a_picture_and_only_images_are_accepted(): void
    {
        Storage::fake('local');
        $shop = $this->demo();
        $item = (int) DB::table('items')->where('business_id', $shop->id)->value('id');
        $product = (int) DB::table('ornament_products')->where('business_id', $shop->id)->value('id');
        $before = DB::table('items')->where('id', $item)->value('photo_path');

        [, $stranger] = $this->createShopWithOwner();
        $this->actingAs($stranger, 'web')->get("/app/items/{$item}/photo")->assertNotFound();
        $this->actingAs($stranger, 'web')->post("/app/items/{$item}/photo", ['photo' => UploadedFile::fake()->image('a.jpg')])->assertNotFound();
        $this->actingAs($stranger, 'web')->delete("/app/items/{$item}/photo")->assertNotFound();
        $this->assertNotSame(200, $this->actingAs($stranger, 'web')->get("/app/ornaments/{$product}/photo")->status());
        $this->assertSame($before, DB::table('items')->where('id', $item)->value('photo_path'));

        $this->actingAs($this->owner($shop), 'web')->post("/app/items/{$item}/photo", ['photo' => UploadedFile::fake()->create('evil.php', 10, 'text/x-php')])
            ->assertSessionHasErrors('photo');
        $this->assertSame($before, DB::table('items')->where('id', $item)->value('photo_path'));

        [$real] = $this->createShopWithOwner();
        $this->expectException(\LogicException::class);
        DemoPhotos::fill($real);
    }
}
