<?php

namespace Tests\Feature\LedgerScreens;

use App\Models\Party;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\PartyRef;
use App\Support\LedgerScreens\LedgerActions;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Halkhata\HalkhataTestCase;

/**
 * Gap 6: the ledger index reads every listed customer's balances in grouped queries, not ~3 per customer.
 * The figures must be IDENTICAL to the old per-party path (LedgerService::partyBalances()).
 */
class LedgerIndexBatchTest extends HalkhataTestCase
{
    /** The old path, verbatim from the pre-batch controller. */
    private function oldSummary(Party $p): array
    {
        Tenancy::set($this->shop->id);
        $b = $this->ledger()->partyBalances(PartyRef::customer($p->id));
        $gold = function (string $key) use ($b) {
            $ref = LedgerActions::acc($key);
            $out = [];
            foreach ($b->gold as $g) {
                if ($g->account->key() === $ref->key() && ! $g->balanceFine()->isZero()) {
                    $out[] = ['purity' => $g->purity, 'weight' => $g->balanceWeight()->toScale(5), 'fine' => $g->balanceFine()->toScale(5)];
                }
            }

            return $out;
        };
        $s = [
            'due' => $b->moneyBalance(LedgerActions::acc(T::ACCOUNTS_RECEIVABLE))->toScale(2),
            'advance' => $b->moneyBalance(LedgerActions::acc(T::CUSTOMER_ADVANCES))->toScale(2),
            'gold_due' => $gold(T::CUSTOMER_GOLD_DUE),
            'gold_deposit' => $gold(T::CUSTOMER_GOLD_DEPOSITS),
        ];
        Tenancy::clear();

        return $s;
    }

    private function indexRows(string $url = '/app/ledger'): array
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        Tenancy::clear();

        return $this->actingAs($this->owner, 'web')->get($url)->assertOk()->viewData('page')['props']['parties']['data'];
    }

    private function queries(string $url): int
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        Tenancy::clear();
        Tenancy::forgetShopCache();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->owner, 'web')->get($url)->assertOk();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    }

    public function test_batched_figures_are_identical_to_the_per_party_path(): void
    {
        $a = $this->customer(['name' => 'A Money']);
        $this->openingMoney($a, '9000.05');
        $b = $this->customer(['name' => 'B Gold']);
        $this->openingGold($b, '2.000');
        $this->openingMoney($b, '0.01');
        $c = $this->customer(['name' => 'C Invoice']);
        $this->vatInvoice($c);
        $d = $this->customer(['name' => 'D Nothing']);
        $e = $this->customer(['name' => 'E Collected']);
        $this->openingMoney($e, '500');
        $this->web()->post("/app/ledger/{$e->id}/collect", ['client_uuid' => 'batch-e', 'amount' => '500', 'method' => 'cash'])->assertSessionHasNoErrors();

        $rows = collect($this->indexRows())->keyBy('id');
        foreach ([$a, $b, $c, $d, $e] as $p) {
            $row = $rows[$p->id];
            $this->assertSame($this->oldSummary($p), ['due' => $row['due'], 'advance' => $row['advance'], 'gold_due' => $row['gold_due'], 'gold_deposit' => $row['gold_deposit']], $p->name);
        }
        $this->assertSame('9000.05', $rows[$a->id]['due']);
        $this->assertSame('40849.50', $rows[$c->id]['due']);
        $this->assertSame('0.00', $rows[$d->id]['due']);
        $this->assertSame('0.00', $rows[$e->id]['due']);
        $this->assertNotSame([], $rows[$b->id]['gold_due']);
    }

    public function test_query_count_does_not_grow_with_the_page_size(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->openingMoney($this->customer(['name' => "Small {$i}"]), '10');
        }
        $small = $this->queries('/app/ledger');
        for ($i = 3; $i < 30; $i++) {
            $this->openingMoney($this->customer(['name' => "Big {$i}"]), (string) (10 + $i));
        }
        $big = $this->queries('/app/ledger');   // a full page of 25
        $this->assertLessThanOrEqual($small + 2, $big, "3 customers: {$small} queries; 25 customers: {$big}");
    }
}
