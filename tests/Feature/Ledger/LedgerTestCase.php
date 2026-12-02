<?php

namespace Tests\Feature\Ledger;

use App\Models\Account;
use App\Models\Shop;
use App\Models\User;
use App\Support\Accounting\AccountRef;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\PartyRef;
use App\Support\Ledger\ChartOfAccounts;
use App\Support\Ledger\LedgerService;
use App\Support\Tenancy;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * Shared fixtures for the ledger persistence tests. Gold figures (bhori = 11.664 g, 22K = 22/24 pure), worked by hand:
 *   2 bhori = 23.328 g, fine 23.328 x 22 / 24 = 21.384 g
 *   1 bhori = 11.664 g, fine 11.664 x 22 / 24 = 10.692 g
 */
abstract class LedgerTestCase extends TestCase
{
    use CreatesShops, RefreshDatabase;

    protected const TWO_BHORI = '23.328';

    protected const TWO_BHORI_FINE = '21.384';

    protected const ONE_BHORI = '11.664';

    protected const ONE_BHORI_FINE = '10.692';

    protected Shop $shop;

    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Account::flushCache();
        [$this->shop, $this->owner] = $this->business();
    }

    /** @return array{0: Shop, 1: User} a main shop with its chart of accounts, set as the tenant */
    protected function business(): array
    {
        [$shop, $owner] = $this->createShopWithOwner();
        ChartOfAccounts::seedFor($shop);
        Tenancy::set($shop->id);

        return [$shop, $owner];
    }

    protected function actAs(Shop $shop): void
    {
        Tenancy::set($shop->id);
    }

    protected function ledger(): LedgerService
    {
        return new LedgerService;
    }

    protected function acc(string $systemKey): AccountRef
    {
        return Account::bySystemKey($systemKey)->toRef();
    }

    protected function day(string $ymd): DateTimeImmutable
    {
        return new DateTimeImmutable($ymd.' 10:00:00', new DateTimeZone('Asia/Dhaka'));
    }

    /** A plain cash sale: Dr cash / Cr sales. */
    protected function cashSale(string $amount, string $date = '2026-03-01', ?string $key = null): JournalDraft
    {
        return JournalDraft::on($this->day($date), "Cash sale {$amount}")
            ->withIdempotencyKey($key)
            ->debit($this->acc(T::CASH_IN_HAND), $amount)
            ->credit($this->acc(T::SALES_GOLD_JEWELLERY), $amount);
    }

    /** Lend a customer 2 bhori of 22K: In to customer gold due (party), Out of gold stock. */
    protected function lendTwoBhori(PartyRef $customer, string $date = '2026-03-01'): JournalDraft
    {
        return JournalDraft::on($this->day($date), 'Gold lent')
            ->goldIn($this->acc(T::CUSTOMER_GOLD_DUE), '22K', self::TWO_BHORI, self::TWO_BHORI_FINE, $customer)
            ->goldOut($this->acc(T::GOLD_STOCK), '22K', self::TWO_BHORI, self::TWO_BHORI_FINE);
    }
}
