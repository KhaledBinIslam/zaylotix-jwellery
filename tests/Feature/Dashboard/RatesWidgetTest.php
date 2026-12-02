<?php

namespace Tests\Feature\Dashboard;

use App\Support\Gold\RateBook;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * The owner's home page and the top-bar chip show today's gold rate — only REAL, APPROVED rates, as exact strings,
 * scoped to the viewer's business (and branch override), and only to someone who may see rates.
 */
class RatesWidgetTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    /** @return array{0: \App\Models\Shop, 1: \App\Models\User} */
    private function business(): array
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->seedPurities($shop);

        return [$shop, $owner];
    }

    /** Enter rates as $by (owner entries are auto-approved) at a moment in the past so they are already in force. */
    private function enter(object $shop, object $by, array $ratesByCode, string $minutesAgo = '10', ?int $branchId = null): void
    {
        Tenancy::set($shop->id);
        $byPurity = [];
        foreach ($ratesByCode as $code => $rate) {
            $byPurity[$this->purityId($shop, $code)] = $rate;
        }
        RateBook::submit($by, $byPurity, now()->subMinutes((int) $minutesAgo), 'manual', null, null, $branchId);
        Tenancy::clear();
    }

    private function home(object $as)
    {
        return $this->actingAs($as, 'web')->get('/app/home');
    }

    public function test_home_shows_one_tile_per_purity_that_has_an_approved_rate_with_exact_values(): void
    {
        [$shop, $owner] = $this->business();
        $this->enter($shop, $owner, ['22K' => '118000', '21K' => '112500'], '20');
        $this->enter($shop, $owner, ['22K' => '118500'], '5'); // up by 500 on 118000 = 0.42 %

        $this->home($owner)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('App/Home')
            ->has('widgets', 2)
            ->where('widgets.0.key', 'rate.22K')
            ->where('widgets.0.value', '118500.00')
            ->where('widgets.0.format', 'money')
            ->where('widgets.0.trend', ['direction' => 'up', 'percent' => '0.42'])
            ->where('widgets.0.sub.key', 'home.rate.sub')
            ->where('widgets.1.key', 'rate.21K')
            ->where('widgets.1.value', '112500.00')
            ->where('widgets.1.trend', null) // a first rate has nothing to compare with
        );
    }

    public function test_no_rate_means_no_tile_and_no_chip_never_a_zero(): void
    {
        [, $owner] = $this->business();

        $this->home($owner)->assertOk()->assertInertia(fn (Assert $p) => $p->has('widgets', 0)->where('rateChip', null));
    }

    public function test_the_chip_carries_the_first_purity_with_a_rate_as_exact_strings(): void
    {
        [$shop, $owner] = $this->business();
        $this->enter($shop, $owner, ['21K' => '112500.50', '18K' => '96000']);

        $this->home($owner)->assertInertia(fn (Assert $p) => $p
            ->where('rateChip.label_en', '21 Karat') // 24K and 22K have no rate; 21K is the first with one
            ->where('rateChip.rate', '112500.50')
            ->has('rateChip.label_bn')
            ->has('rateChip.updated'));
    }

    public function test_a_pending_rate_is_never_shown(): void
    {
        [$shop, $owner] = $this->business();
        $this->enter($shop, $owner, ['22K' => '118000'], '30');

        // a staff member without approval rights enters a new rate: it waits for someone else to approve it
        $staff = $this->createStaff($shop, ['rates.view', 'rates.update']);
        $this->enter($shop, $staff, ['22K' => '125000'], '5');

        $this->home($owner)->assertInertia(fn (Assert $p) => $p
            ->where('widgets.0.value', '118000.00')
            ->where('rateChip.rate', '118000.00'));
    }

    public function test_a_user_without_rates_view_sees_no_tiles_and_no_chip(): void
    {
        [$shop, $owner] = $this->business();
        $this->enter($shop, $owner, ['22K' => '118000']);

        $viewer = $this->createStaff($shop, ['rates.view']);
        $blind = $this->createStaff($shop, ['calculator.use']);

        $this->home($viewer)->assertInertia(fn (Assert $p) => $p->has('widgets', 1)->where('rateChip.rate', '118000.00'));
        $this->home($blind)->assertInertia(fn (Assert $p) => $p->has('widgets', 0)->where('rateChip', null));
    }

    public function test_a_branch_sees_its_own_override_and_the_main_shop_does_not(): void
    {
        [$main, $owner] = $this->business();
        $branch = $this->createBranch($main);
        $this->enter($main, $owner, ['22K' => '118000'], '30');
        $this->enter($main, $owner, ['22K' => '119500'], '10', $branch->id); // override for this branch only

        $branchStaff = $this->createStaff($branch, ['rates.view']);

        $this->home($branchStaff)->assertInertia(fn (Assert $p) => $p->where('widgets.0.value', '119500.00')->where('rateChip.rate', '119500.00'));
        $this->home($owner)->assertInertia(fn (Assert $p) => $p->where('widgets.0.value', '118000.00'));
    }

    public function test_another_businesses_rates_never_leak(): void
    {
        [$a, $ownerA] = $this->business();
        [$b, $ownerB] = $this->business();
        $this->enter($b, $ownerB, ['22K' => '131313']);

        $this->home($ownerA)->assertInertia(fn (Assert $p) => $p->has('widgets', 0)->where('rateChip', null));
        $this->home($ownerB)->assertInertia(fn (Assert $p) => $p->where('widgets.0.value', '131313.00'));
    }

    public function test_the_chip_is_shared_on_every_page_not_just_home(): void
    {
        [$shop, $owner] = $this->business();
        $this->enter($shop, $owner, ['22K' => '118000']);

        $this->actingAs($owner, 'web')->get('/app/rates')->assertInertia(fn (Assert $p) => $p->where('rateChip.rate', '118000.00'));
        $this->actingAs($owner, 'web')->get('/app/calculator')->assertInertia(fn (Assert $p) => $p->where('rateChip.rate', '118000.00'));
    }
}
