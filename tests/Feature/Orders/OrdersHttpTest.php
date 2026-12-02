<?php

namespace Tests\Feature\Orders;

use App\Models\CustomOrder;
use App\Models\Invoice;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class OrdersHttpTest extends OrdersTestCase
{
    public function test_owner_runs_a_whole_order_through_http(): void
    {
        Storage::fake('local');
        $this->web($this->owner)->get('/app/orders/create')->assertOk()->assertInertia(fn ($p) => $p->component('App/Orders/Create')->where('maxPhotos', 5));
        $this->web($this->owner)->getJson('/app/orders/lookup?customer=Rahima')->assertOk()->assertJsonPath('customers.0.id', $this->customer->id);

        $this->web($this->owner)->post('/app/orders', [
            'client_uuid' => (string) Str::uuid(), 'party_id' => $this->customer->id, 'description' => 'Bala', 'order_date' => '2026-05-30',
            'purity_id' => $this->purityId($this->shop, '22K'), 'weight_min' => ['mode' => 'gram', 'gram' => '10'], 'weight_max' => ['mode' => 'gram', 'gram' => '12'],
            'photos' => [UploadedFile::fake()->image('design.jpg', 200, 200)],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $o = CustomOrder::withoutGlobalScopes()->firstOrFail();
        $this->assertCount(1, $o->photos);
        Storage::disk('local')->assertExists($o->photos[0]);
        $this->web($this->owner)->get("/app/orders/{$o->id}/photos/0")->assertOk();
        $this->web($this->owner)->get("/app/orders/{$o->id}/photos/1")->assertNotFound();

        $this->web($this->owner)->post("/app/orders/{$o->id}/advance", ['client_uuid' => 'a1', 'date' => '2026-05-31', 'amount' => '70000', 'method' => 'cash'])->assertSessionHasNoErrors();
        $this->web($this->owner)->get("/app/orders/{$o->id}")->assertOk()->assertInertia(fn ($p) => $p->component('App/Orders/Show')
            ->where('order.estimate_min', '101165.98')->where('order.estimate_max', '121399.18')
            ->where('advance.outstanding', '70000.00')->where('customerAdvance', '70000.00')
            ->where('can.ready', true)->where('can.deliver', false)->where('can.cancel', true));
        $this->web($this->owner)->post("/app/orders/{$o->id}/ready", ['date' => '2026-06-01'])->assertSessionHasNoErrors();
        $piece = $this->piece22();
        $this->web($this->owner)->post("/app/orders/{$o->id}/deliver", ['client_uuid' => 'd1', 'items' => [['item_id' => $piece->id]], 'payments' => [['method' => 'cash', 'amount' => '49500']]])
            ->assertSessionHasNoErrors();
        $o->refresh();
        $this->assertSame(CustomOrder::DELIVERED, $o->status);
        $this->assertSame('0.00', (string) Invoice::withoutGlobalScopes()->find($o->invoice_id)->due_total);

        $this->web($this->owner)->get('/app/orders')->assertOk()->assertInertia(fn ($p) => $p->component('App/Orders/Index')->where('orders.data.0.advance_received', '70000.00')->where('orders.data.0.status', 'delivered'));
        $this->web($this->owner)->get("/app/orders/{$o->id}/print")->assertOk()->assertInertia(fn ($p) => $p->component('App/Orders/Print')->where('advance.applied', '70000.00'));
    }

    public function test_feature_is_required(): void
    {
        [$shop, $owner] = $this->salesBusiness();
        $this->web($owner)->get('/app/orders')->assertForbidden();
        $this->web($owner)->post('/app/orders', [])->assertForbidden();
        $this->grantFeature($shop, 'custom_orders');
        $this->web($owner)->get('/app/orders')->assertOk();
    }

    public function test_permissions_are_enforced_per_route(): void
    {
        $o = $this->order();
        $viewer = $this->createStaff($this->shop, ['orders.view']);
        $this->web($viewer)->get('/app/orders')->assertOk();
        $this->web($viewer)->get("/app/orders/{$o->id}")->assertOk()->assertInertia(fn ($p) => $p->where('can.advance', false)->where('can.cancel', false));
        $this->web($viewer)->get('/app/orders/create')->assertForbidden();
        $this->web($viewer)->post('/app/orders', [])->assertForbidden();
        foreach (['advance', 'ready', 'deliver', 'cancel'] as $a) {
            $this->web($viewer)->post("/app/orders/{$o->id}/{$a}", [])->assertForbidden();
        }
        $nobody = $this->createStaff($this->shop, []);
        $this->web($nobody)->get('/app/orders')->assertForbidden();
        $this->web($nobody)->get('/app/orders/lookup?customer=R')->assertForbidden();
        $this->web($nobody)->get("/app/orders/{$o->id}/print")->assertForbidden();
    }

    public function test_another_business_gets_404_and_staff_see_only_their_branch(): void
    {
        $o = $this->order();
        [$other, $otherOwner] = $this->salesBusiness();
        $this->grantFeature($other, 'custom_orders');
        $this->web($otherOwner)->get("/app/orders/{$o->id}")->assertNotFound();
        $this->web($otherOwner)->post("/app/orders/{$o->id}/advance", ['client_uuid' => 'x', 'date' => '2026-06-01', 'amount' => '1', 'method' => 'cash'])->assertNotFound();
        $this->web($otherOwner)->getJson('/app/orders/lookup?customer=Rahima')->assertOk()->assertJsonPath('customers', []);

        $branch = $this->createBranch($this->shop);
        $this->grantFeature($branch, 'custom_orders');
        $staff = $this->createStaff($branch, ['orders.view', 'orders.manage']);
        $this->web($staff)->get("/app/orders/{$o->id}")->assertNotFound();
    }

    public function test_photos_must_be_images_and_at_most_five(): void
    {
        Storage::fake('local');
        $base = ['client_uuid' => (string) Str::uuid(), 'party_id' => $this->customer->id, 'description' => 'Ring', 'order_date' => '2026-05-30'];
        $this->web($this->owner)->post('/app/orders', $base + ['photos' => [UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')]])->assertSessionHasErrors('photos.0');
        $six = array_map(fn ($i) => UploadedFile::fake()->image("p{$i}.jpg"), range(1, 6));
        $this->web($this->owner)->post('/app/orders', $base + ['photos' => $six])->assertSessionHasErrors('photos');
        $this->assertSame(0, CustomOrder::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_validation_messages_are_bangla(): void
    {
        $o = $this->order();
        $this->web($this->owner)->post("/app/orders/{$o->id}/advance", ['client_uuid' => 'a1', 'date' => '2026-05-31', 'amount' => 'abc', 'method' => 'cash'])
            ->assertSessionHasErrors(['amount' => __('orders.err.money_invalid')]);
        $this->assertStringContainsString('টাকা', __('orders.err.money_invalid'));
    }
}
