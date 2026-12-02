<?php

namespace Tests\Feature\Karigar;

use App\Models\Account;
use App\Models\Party;
use App\Models\Shop;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\Accounting\AccountRef;
use App\Support\Karigar\KarigarService;
use App\Support\Ledger\ChartOfAccounts;
use App\Support\Ledger\LedgerService;
use App\Support\Math\Decimal;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsInventory;
use Tests\TestCase;

/**
 * Karigar fixtures. "Today" is frozen at 2026-06-01 (Asia/Dhaka).
 *
 * Standard order: karigar "Kalam", wage 100.00 per gram, allowed wastage 2%. Hand-computed scenario:
 *   issue 50 g 24K (fine 50) ; receive one finished 24K piece 49.5 g (fine 49.5) ; complete -> wastage 0.5 g = 1% (within 2%)
 *   wage = 100.00 x 49.5 = 4,950.00 (Dr inventory valuation / Cr karigar payable)
 */
abstract class KarigarTestCase extends TestCase
{
    use BuildsInventory, RefreshDatabase;

    protected Shop $shop;

    protected User $owner;

    protected Party $karigar;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-06-01 10:00:00', 'Asia/Dhaka'));
        Account::flushCache();
        KarigarService::$afterJournal = null;
        [$this->shop, $this->owner] = $this->business();
        $this->karigar = $this->makeKarigar($this->shop);
    }

    protected function tearDown(): void
    {
        KarigarService::$afterJournal = null;
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: Shop, 1: User} */
    protected function business(): array
    {
        [$shop, $owner] = $this->inventoryBusiness();
        ChartOfAccounts::seedFor($shop);
        $this->grantFeature($shop, 'karigar');

        return [$shop, $owner];
    }

    protected function makeKarigar(Shop $shop, array $attrs = []): Party
    {
        Tenancy::set($shop->id);
        $p = Party::create($attrs + ['name' => 'Kalam', 'phone' => '01811'.random_int(100000, 999999), 'is_karigar' => true, 'is_active' => true]);
        Tenancy::clear();

        return $p;
    }

    protected function orderInput(array $over = [], ?Party $karigar = null): array
    {
        return array_merge([
            'client_uuid' => (string) Str::uuid(), 'party_id' => ($karigar ?? $this->karigar)->id, 'description' => 'Bala 2 pcs',
            'order_date' => '2026-05-01', 'wage_type' => 'per_gram', 'wage_value' => '100', 'allowed_wastage_percent' => '2',
        ], $over);
    }

    protected function order(array $over = [], ?User $by = null, ?Shop $at = null, ?Party $karigar = null): WorkOrder
    {
        $by ??= $this->owner;
        $this->actAs($by, $at);

        return KarigarService::createOrder($this->orderInput($over, $karigar), $by);
    }

    protected function issue(WorkOrder $o, string $grams = '50', string $purity = '24K', ?User $by = null, array $over = [])
    {
        return $this->op('issueGold', $o, $over + ['date' => '2026-05-02', 'purity_id' => $this->purityId($this->shopOf($o), $purity), 'weight' => $grams], $by);
    }

    protected function receiveFinished(WorkOrder $o, string $grams = '49.5', string $purity = '24K', ?User $by = null, array $line = [], array $over = [])
    {
        return $this->op('receive', $o, $over + ['date' => '2026-05-20', 'lines' => [$line + ['kind' => 'finished', 'purity_id' => $this->purityId($this->shopOf($o), $purity), 'gross' => $grams, 'description' => 'Bala']]], $by);
    }

    protected function op(string $method, WorkOrder $o, array $input, ?User $by = null)
    {
        $by ??= $this->owner;
        $this->actAs($by, $this->shopOf($o));
        if ($method === 'cancel') {
            return KarigarService::cancel($o->fresh(), (string) ($input['reason'] ?? ''), $by);
        }
        if ($method !== 'complete') {
            $input += ['client_uuid' => (string) Str::uuid()];
        }

        return KarigarService::$method($o->fresh(), $input, $by);
    }

    protected function shopOf(WorkOrder $o): Shop
    {
        return Shop::withoutGlobalScopes()->find($o->shop_id);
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

    /** Net fine gold balance per account key (whole business, as of today). @return array<string, string> */
    protected function goldByAccount(): array
    {
        $this->actAs($this->owner);
        $out = [];
        foreach ($this->ledger()->goldBalances() as $g) {
            $out[$g->account->key()] = $g->balanceFine()->toScale(5);
        }

        return $out;
    }

    protected function moneyBalance(string $key): string
    {
        $this->actAs($this->owner);

        return $this->ledger()->trialBalance(new \DateTimeImmutable('2026-06-01'))->balanceOf($this->acc($key))->toScale(2);
    }
}
