<?php

namespace Tests\Feature\Mortgage;

use App\Models\Account;
use App\Models\Mortgage;
use App\Models\Party;
use App\Models\Shop;
use App\Models\User;
use App\Support\Accounting\AccountRef;
use App\Support\Ledger\ChartOfAccounts;
use App\Support\Ledger\LedgerService;
use App\Support\Math\Decimal;
use App\Support\Mortgage\MortgageService;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsInventory;
use Tests\TestCase;

/**
 * Mortgage fixtures. "Today" is frozen at 2026-06-01 (Asia/Dhaka). 2026 is not a leap year.
 *
 * Standard loan: principal 50,000.00 opened 2026-01-01, maturity 2026-04-01, one 22K piece gross 11.664 g (1 bhori),
 * no stone: net 11.664 g, fine 11.664 x 22/24 = 10.692 g.
 *   1 Jan -> 31 Jan = 30 days ; 31 Jan -> 2 Mar = 30 days.
 */
abstract class MortgageTestCase extends TestCase
{
    use BuildsInventory, RefreshDatabase;

    protected Shop $shop;

    protected User $owner;

    protected Party $party;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-06-01 10:00:00', 'Asia/Dhaka'));
        Account::flushCache();
        MortgageService::$afterJournal = null;
        [$this->shop, $this->owner] = $this->business();
        $this->party = $this->customer($this->shop);
    }

    protected function tearDown(): void
    {
        MortgageService::$afterJournal = null;
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: Shop, 1: User} */
    protected function business(): array
    {
        [$shop, $owner] = $this->inventoryBusiness();
        ChartOfAccounts::seedFor($shop);
        $this->grantFeature($shop, 'mortgage');

        return [$shop, $owner];
    }

    protected function customer(Shop $shop, array $attrs = []): Party
    {
        Tenancy::set($shop->id);
        $p = Party::create($attrs + ['name' => 'Rahima', 'phone' => '01711'.random_int(100000, 999999), 'is_customer' => true, 'is_active' => true]);
        Tenancy::clear();

        return $p;
    }

    protected function policy(array $over = []): array
    {
        return $over + ['interest_method' => 'simple_on_outstanding', 'monthly_rate_percent' => '2', 'day_count' => 'thirty_day_month', 'allocation' => 'interest_first'];
    }

    protected function openInput(array $over = [], ?Shop $shop = null, ?Party $party = null): array
    {
        $shop ??= $this->shop;

        return array_merge($this->policy(), [
            'client_uuid' => (string) Str::uuid(), 'party_id' => ($party ?? $this->party)->id,
            'start_date' => '2026-01-01', 'maturity_date' => '2026-04-01', 'principal' => '50000', 'disbursed_via' => 'cash',
            'items' => [['description' => 'Bala', 'purity_id' => $this->purityId($shop, '22K'), 'gross' => '11.664', 'appraised_value' => '120000']],
        ], $over);
    }

    protected function open(array $over = [], ?User $by = null, ?Shop $at = null): Mortgage
    {
        $by ??= $this->owner;
        $this->actAs($by, $at);

        return MortgageService::open($this->openInput($over, $at ?? $this->shop), $by);
    }

    protected function op(string $method, Mortgage $m, array $input, ?User $by = null)
    {
        $by ??= $this->owner;
        $this->actAs($by, Shop::find($m->shop_id));
        $input += ['client_uuid' => (string) Str::uuid()];

        return MortgageService::$method($m->fresh(), $input, $by);
    }

    protected function ledger(): LedgerService
    {
        return new LedgerService;
    }

    protected function acc(string $key): AccountRef
    {
        return Account::bySystemKey($key)->toRef();
    }

    protected function moneyOn(int $journalId, string $key, string $side): string
    {
        $sum = Decimal::zero();
        foreach ($this->ledger()->find($journalId)->moneyLines as $l) {
            if ($l->account->key() === $this->acc($key)->key() && $l->side->value === $side) {
                $sum = $sum->add($l->amount);
            }
        }

        return $sum->toScale(2);
    }

    protected function fineOn(int $journalId, string $key, string $direction): string
    {
        $sum = Decimal::zero();
        foreach ($this->ledger()->find($journalId)->goldLines as $l) {
            if ($l->account->key() === $this->acc($key)->key() && $l->direction->value === $direction) {
                $sum = $sum->add($l->fineGrams);
            }
        }

        return $sum->toScale(5);
    }

    /** Balance of a money account in the trial balance as of today (debit-normal positive for assets). */
    protected function balance(string $key): string
    {
        $this->actAs($this->owner);

        return $this->ledger()->trialBalance(new \DateTimeImmutable('2026-06-01'))->balanceOf($this->acc($key))->toScale(2);
    }
}
