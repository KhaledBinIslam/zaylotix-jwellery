<?php

namespace Tests\Feature\Orders;

use App\Models\CustomOrder;
use App\Models\Party;
use App\Models\Shop;
use App\Models\User;
use App\Support\Orders\OrderService;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Feature\Sales\SalesTestCase;

/**
 * Custom order fixtures, on top of the sales fixtures (22K rate 118,000 / bhori, 21K 112,000; piece22 sells for 119,500.00).
 * "Today" is frozen at 2026-06-01 10:00 (Asia/Dhaka).
 *
 * Hand-computed estimate (gold value only, 1 bhori = 11.664 g): 22K, 10 g .. 12 g at 118,000 / bhori
 *   10 x 118,000 / 11.664 = 1,180,000 / 11.664 = 101,165.9807... -> 101,165.98
 *   12 x 118,000 / 11.664 = 1,416,000 / 11.664 = 121,399.1769... -> 121,399.18
 */
abstract class OrdersTestCase extends SalesTestCase
{
    protected Party $customer;

    protected function setUp(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-01 10:00:00', 'Asia/Dhaka'));
        parent::setUp();
        OrderService::$afterJournal = null;
        $this->grantFeature($this->shop, 'custom_orders');
        $this->customer = $this->customer();
    }

    protected function tearDown(): void
    {
        OrderService::$afterJournal = null;
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function orderInput(array $over = [], ?Party $customer = null, ?Shop $shop = null): array
    {
        return array_merge([
            'client_uuid' => (string) Str::uuid(), 'party_id' => ($customer ?? $this->customer)->id, 'description' => 'Bala 2 pcs, flower design',
            'order_date' => '2026-05-30', 'promised_date' => '2026-06-20', 'purity_id' => $this->purityId($shop ?? $this->shop, '22K'),
            'weight_min' => '10', 'weight_max' => '12',
        ], $over);
    }

    protected function order(array $over = [], ?User $by = null, ?Shop $at = null, ?Party $customer = null): CustomOrder
    {
        $by ??= $this->owner;
        $this->actAs($by, $at);

        return OrderService::create($this->orderInput($over, $customer, $at), $by);
    }

    protected function advance(CustomOrder $o, string $amount, string $method = 'cash', ?User $by = null, ?Shop $at = null, array $over = [])
    {
        $this->actAs($by ?? $this->owner, $at ?? $this->shopOf($o));

        return OrderService::receiveAdvance($o->fresh(), $over + ['client_uuid' => (string) Str::uuid(), 'date' => '2026-05-31', 'amount' => $amount, 'method' => $method], $by ?? $this->owner);
    }

    protected function ready(CustomOrder $o, ?User $by = null): CustomOrder
    {
        $this->actAs($by ?? $this->owner, $this->shopOf($o));

        return OrderService::markReady($o->fresh(), ['date' => '2026-06-01'], $by ?? $this->owner);
    }

    protected function deliver(CustomOrder $o, array $items, array $payments = [], ?User $by = null, array $over = []): CustomOrder
    {
        $this->actAs($by ?? $this->owner, $this->shopOf($o));

        return OrderService::deliver($o->fresh(), $over + ['client_uuid' => (string) Str::uuid(), 'items' => $items, 'payments' => $payments], $by ?? $this->owner);
    }

    protected function cancelOrder(CustomOrder $o, array $input, ?User $by = null): CustomOrder
    {
        $this->actAs($by ?? $this->owner, $this->shopOf($o));

        return OrderService::cancel($o->fresh(), $input, $by ?? $this->owner);
    }

    protected function shopOf(CustomOrder $o): Shop
    {
        return Shop::withoutGlobalScopes()->find($o->shop_id);
    }

    protected function moneyBalance(string $key): string
    {
        $this->actAs($this->owner);

        return $this->ledger()->trialBalance(new \DateTimeImmutable('2026-06-01'))->balanceOf($this->acc($key))->toScale(2);
    }

    protected function customerAdvance(?Party $p = null): string
    {
        $this->actAs($this->owner);

        return OrderService::customerAdvanceBalance(($p ?? $this->customer)->id);
    }

    /** debits == credits on a stored journal (money). */
    protected function assertBalanced(int $journalId): void
    {
        $dr = \App\Support\Math\Decimal::zero();
        $cr = \App\Support\Math\Decimal::zero();
        foreach ($this->ledger()->find($journalId)->moneyLines as $l) {
            $l->side->value === 'debit' ? $dr = $dr->add($l->amount) : $cr = $cr->add($l->amount);
        }
        $this->assertTrue($dr->eq($cr), "journal {$journalId}: Dr {$dr} != Cr {$cr}");
        $this->assertTrue($dr->isPositive());
    }

    protected function web(User $user)
    {
        Tenancy::clear();
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }
}
