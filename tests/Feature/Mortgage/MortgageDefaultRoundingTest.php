<?php

namespace Tests\Feature\Mortgage;

use App\Support\Mortgage\MortgageService;

/** Gap 2: the saved default policy's rounding scale/mode reach the create form and the opened loan. */
class MortgageDefaultRoundingTest extends MortgageTestCase
{
    private function saveDefault(array $policy): void
    {
        $this->actingAs($this->owner, 'web')->from('/app/settings')->patch('/app/settings', ['mortgage' => ['default_policy' => $policy]])->assertSessionHasNoErrors();
        $this->flushSession();
        \App\Support\Tenancy::clear();
        $this->shop->refresh();
    }

    public function test_defaults_carry_saved_rounding(): void
    {
        $this->saveDefault(['method' => 'simple_on_outstanding', 'monthly_rate_percent' => '2', 'day_count' => 'thirty_day_month',
            'allocation' => 'interest_first', 'rounding_scale' => '0', 'rounding_mode' => 'down']);
        $d = MortgageService::defaults($this->shop);
        $this->assertSame('0', $d['rounding_scale']);
        $this->assertSame('down', $d['rounding_mode']);

        $this->actingAs($this->owner, 'web')->get('/app/mortgages/create')->assertOk()
            ->assertInertia(fn ($p) => $p->where('defaults.rounding_scale', '0')->where('defaults.rounding_mode', 'down'));
    }

    public function test_no_saved_policy_gives_engine_defaults(): void
    {
        $d = MortgageService::defaults($this->shop);
        $this->assertSame('2', $d['rounding_scale']);
        $this->assertSame('half_up', $d['rounding_mode']);
    }

    public function test_open_stores_submitted_rounding(): void
    {
        $m = $this->open(['rounding_scale' => '0', 'rounding_mode' => 'down']);
        $this->assertSame(0, (int) $m->rounding_scale);
        $this->assertSame('down', $m->rounding_mode);
        $plain = $this->open();
        $this->assertSame(2, (int) $plain->rounding_scale);
        $this->assertSame('half_up', $plain->rounding_mode);
    }

    public function test_open_refuses_bad_rounding(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->open(['rounding_scale' => '9']);
    }
}
