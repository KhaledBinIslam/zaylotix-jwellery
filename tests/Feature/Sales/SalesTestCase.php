<?php

namespace Tests\Feature\Sales;

use App\Models\Account;
use App\Models\Item;
use App\Models\Party;
use App\Models\Shop;
use App\Models\User;
use App\Support\Accounting\AccountRef;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\PartyRef;
use App\Support\Gold\RateBook;
use App\Support\Ledger\ChartOfAccounts;
use App\Support\Ledger\LedgerService;
use App\Support\Sales\InvoiceService;
use App\Support\Tenancy;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsInventory;
use Tests\TestCase;

/**
 * Sales fixtures. Prices worked by hand (1 bhori = 11.664 g; the calculator prices billable grams × rate / 11.664):
 *   22K piece, gross 11.664 g, no stone, making fixed 1,500, rate 118,000/bhori
 *     gold 118,000.00 + making 1,500.00 = 119,500.00 (no VAT)
 *   21K piece, gross 5.832 g (½ bhori), wastage 10 %, making per gram 200, rate 112,000/bhori
 *     gold 5.832 / 11.664 × 112,000 = 56,000.00; wastage 0.5832 g → 5,600.00; making 5.832 × 200 = 1,166.40
 *     subtotal 62,766.40
 */
abstract class SalesTestCase extends TestCase
{
    use BuildsInventory, RefreshDatabase;

    protected Shop $shop;

    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Account::flushCache();
        InvoiceService::$afterJournal = null;
        [$this->shop, $this->owner] = $this->salesBusiness();
    }

    protected function tearDown(): void
    {
        InvoiceService::$afterJournal = null;
        parent::tearDown();
    }

    /** @return array{0: Shop, 1: User} a business with purities, categories, chart of accounts and approved 22K/21K rates */
    protected function salesBusiness(array $attrs = []): array
    {
        [$shop, $owner] = $this->inventoryBusiness($attrs);
        ChartOfAccounts::seedFor($shop);
        $this->approveRates($owner, $shop, ['22K' => '118000', '21K' => '112000']);

        return [$shop, $owner];
    }

    /** @param array<string,string> $byCode */
    protected function approveRates(User $owner, Shop $shop, array $byCode, ?Shop $branch = null): void
    {
        $this->actAs($owner, $branch ?? $shop);
        $rates = [];
        foreach ($byCode as $code => $r) {
            $rates[$this->purityId($shop, $code)] = $r;
        }
        $created = RateBook::submit($owner, $rates, now()->subMinutes(5), branchId: $branch?->id);
        foreach ($created as $rate) {
            if ($rate->status !== 'approved') {
                RateBook::approve($rate, $owner);
            }
        }
        Tenancy::clear();
    }

    protected function piece22(?User $as = null, ?Shop $at = null, array $attrs = []): Item
    {
        return $this->stock($as ?? $this->owner, $attrs + ['gross_weight' => '11.664', 'making_type' => 'fixed', 'making_value' => '1500'], $at);
    }

    protected function piece21(?User $as = null, ?Shop $at = null, array $attrs = []): Item
    {
        $shop = $at ?? ($as ?? $this->owner)->shop;

        return $this->stock($as ?? $this->owner, $attrs + [
            'purity_id' => $this->purityId($shop, '21K'), 'gross_weight' => '5.832',
            'wastage_type' => 'percent', 'wastage_value' => '10', 'making_type' => 'per_gram', 'making_value' => '200',
        ], $at);
    }

    protected function customer(array $attrs = []): Party
    {
        Tenancy::set($this->shop->id);
        $p = Party::create($attrs + ['name' => 'Rahima', 'phone' => '01711'.random_int(100000, 999999), 'is_customer' => true, 'is_active' => true]);
        Tenancy::clear();

        return $p;
    }

    protected function setShop(Shop $shop, array $settings): void
    {
        $shop->forceFill(['settings' => array_replace_recursive($shop->settings ?? [], $settings)])->save();
        Tenancy::forgetShopCache();
    }

    protected function uuid(): string
    {
        return (string) \Illuminate\Support\Str::uuid();
    }

    protected function issue(array $input, ?User $by = null, ?Shop $at = null)
    {
        $by ??= $this->owner;
        $this->actAs($by, $at);
        $input += ['client_uuid' => $this->uuid()];

        return InvoiceService::issue($input, $by);
    }

    protected function cash(string $amount): array
    {
        return [['method' => 'cash', 'amount' => $amount]];
    }

    protected function ledger(): LedgerService
    {
        return new LedgerService;
    }

    protected function acc(string $key): AccountRef
    {
        return Account::bySystemKey($key)->toRef();
    }

    /** Sum of one account's money lines on one side ('debit'|'credit') of a stored journal. */
    protected function moneyOn(int $journalId, string $key, string $side): string
    {
        $sum = \App\Support\Math\Decimal::zero();
        foreach ($this->ledger()->find($journalId)->moneyLines as $l) {
            if ($l->account->key() === $this->acc($key)->key() && $l->side->value === $side) {
                $sum = $sum->add($l->amount);
            }
        }

        return $sum->toScale(2);
    }

    /** Fine grams on one gold account and direction ('in'|'out') of a stored journal. */
    protected function fineOn(int $journalId, string $key, string $direction): string
    {
        $sum = \App\Support\Math\Decimal::zero();
        foreach ($this->ledger()->find($journalId)->goldLines as $l) {
            if ($l->account->key() === $this->acc($key)->key() && $l->direction->value === $direction) {
                $sum = $sum->add($l->fineGrams);
            }
        }

        return $sum->toScale(5);
    }

    /** Give a customer an advance of $amount (Dr cash / Cr customer advances). */
    protected function giveAdvance(Party $party, string $amount): void
    {
        $this->actAs($this->owner);
        $this->ledger()->post(JournalDraft::on(new DateTimeImmutable('now', new DateTimeZone('Asia/Dhaka')), 'advance')
            ->debit($this->acc('cash_in_hand'), $amount)
            ->credit($this->acc('customer_advances'), $amount, PartyRef::customer($party->id)), $this->owner->id);
    }
}
