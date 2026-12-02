<?php

namespace Tests\Feature\Karigar;

use App\Support\Tenancy;

/** Gap 3: karigar settings saved through the real Settings screen reach the work-order form and numbering. */
class KarigarSettingsTest extends KarigarTestCase
{
    private function save(array $data)
    {
        $this->flushSession();
        $r = $this->actingAs($this->owner, 'web')->from('/app/settings')->patch('/app/settings', $data);
        Tenancy::clear();
        Tenancy::forgetShopCache();

        return $r;
    }

    public function test_saved_default_wastage_prefills_the_create_form(): void
    {
        $this->save(['karigar' => ['default_wastage_percent' => '2.5']])->assertSessionHasNoErrors();
        $this->actingAs($this->owner, 'web')->get('/app/work-orders/create')->assertOk()
            ->assertInertia(fn ($p) => $p->where('defaultWastagePercent', '2.5'));
        // empty input on the order falls back to the saved default
        $this->assertSame('2.5000', $this->order(['allowed_wastage_percent' => ''])->fresh()->allowed_wastage_percent);
    }

    public function test_empty_default_means_no_prefill(): void
    {
        $this->save(['karigar' => ['default_wastage_percent' => '']])->assertSessionHasNoErrors();
        $this->actingAs($this->owner, 'web')->get('/app/work-orders/create')->assertOk()
            ->assertInertia(fn ($p) => $p->where('defaultWastagePercent', null));
    }

    public function test_number_prefix_is_saved_and_used(): void
    {
        $this->save(['karigar' => ['number_prefix' => 'KG']])->assertSessionHasNoErrors();
        $this->assertSame('KG', data_get($this->shop->fresh()->settings, 'karigar.number_prefix'));
        $this->actingAs($this->owner, 'web')->get('/app/settings')->assertOk()
            ->assertInertia(fn ($p) => $p->where('settings.karigar.number_prefix', 'KG'));
        $this->assertStringStartsWith('KG-', $this->order()->number);
    }

    public function test_number_prefix_is_validated(): void
    {
        $this->save(['karigar' => ['number_prefix' => 'kg-1']])->assertSessionHasErrors('karigar.number_prefix');
        $this->save(['karigar' => ['number_prefix' => '']])->assertSessionHasNoErrors();
        $this->assertStringStartsWith('WO-', $this->order()->number);
    }
}
