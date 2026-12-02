<?php

namespace Tests\Feature\Performance;

use App\Support\Accounting\JournalDraft;
use App\Support\Ledger\LedgerService;
use App\Support\Tenancy;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Sales\SalesTestCase;

/**
 * Phase 12 performance guard: the main list pages run a BOUNDED number of queries (no N+1).
 *
 * Method: count queries for each page with a handful of rows, then seed 200+ more rows through the real services
 * (StockService, InvoiceService — every sale on credit to its own customer, so customers, invoices, the ledger index
 * and the reports all grow) and count again. A per-row query would add ~a page's worth of queries; we allow a small
 * constant slack. Wall-clock timings are written to stderr and asserted only against generous ceilings.
 */
class QueryCountTest extends SalesTestCase
{
    private const PAGES = [
        'items' => '/app/items',
        'invoices' => '/app/invoices',
        'customers' => '/app/customers',
        'ledger index' => '/app/ledger',
        'accounts (trial balance + journals)' => '/app/accounts',
        'reports: sales' => '/app/reports/sales',
        'reports: stock' => '/app/reports/stock',
        'reports: dues' => '/app/reports/dues',
        'reports: daily' => '/app/reports/daily',
    ];

    /**
     * Pages allowed a per-page cap instead of the general rule. EMPTY since 2026-12-02: the ledger index (formerly capped
     * at 125 for ~3 queries per listed customer) now reads the page's balances with LedgerService::partyBalancesMany()
     * (two grouped queries), so it is held to the same rule as every other page (growth <= 4, total <= 60).
     *
     * @var array<string, int>
     */
    private const PER_PAGE_KNOWN = [];

    private function sale(int $i): void
    {
        $item = $this->piece22();
        $party = $this->customer(['name' => "Customer {$i}"]);
        $this->issue(['items' => [['item_id' => $item->id]], 'party_id' => $party->id, 'payments' => $this->cash('100000')]);
        Tenancy::clear();
    }

    /** @return array{0:int,1:float} queries, seconds */
    private function measure(string $url): array
    {
        Tenancy::clear();
        Tenancy::forgetShopCache();
        $this->app['auth']->forgetGuards();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $t = microtime(true);
        $this->actingAs($this->owner, 'web')->get($url)->assertOk();
        $s = microtime(true) - $t;
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$n, $s];
    }

    public function test_main_list_pages_have_bounded_query_counts_with_200_plus_rows(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->sale($i);
        }
        $small = [];
        foreach (self::PAGES as $name => $url) {
            $small[$name] = $this->measure($url)[0];
        }

        for ($i = 3; $i < 205; $i++) {
            $this->sale($i);
        }
        $this->assertGreaterThanOrEqual(205, \App\Models\Invoice::withoutGlobalScopes()->count());
        $this->assertGreaterThanOrEqual(205, \App\Models\Party::withoutGlobalScopes()->count());

        $report = [];
        $grown = [];
        foreach (self::PAGES as $name => $url) {
            [$n, $s] = $this->measure($url);
            $report[] = sprintf('%-38s queries %3d -> %3d   %.0f ms', $name, $small[$name], $n, $s * 1000);
            $cap = self::PER_PAGE_KNOWN[$name] ?? null;
            if ($cap !== null ? $n > $cap : ($n - $small[$name] > 4 || $n > 60)) {
                $grown[] = "{$name}: {$small[$name]} -> {$n}";
            }
        }
        fwrite(STDERR, "\n[QueryCount] 3 rows -> 205 rows\n".implode("\n", $report)."\n");

        $this->assertSame([], $grown, 'query count grows with rows (N+1?): '.implode('; ', $grown));
    }

    public function test_trial_balance_and_ledger_pages_over_2000_journals_wall_clock(): void
    {
        $this->actAs($this->owner);
        $ledger = new LedgerService;
        $cash = $this->acc('cash_in_hand');
        $sales = $this->acc('sales_gold_jewellery');
        $tz = new DateTimeZone('Asia/Dhaka');
        $t = microtime(true);
        DB::transaction(function () use ($ledger, $cash, $sales, $tz) {
            for ($i = 0; $i < 2000; $i++) {
                $day = (new DateTimeImmutable('2026-01-01 10:00:00', $tz))->modify('+'.($i % 300).' days');
                $amount = (string) (1000 + $i).'.25';
                $ledger->post(JournalDraft::on($day, 'perf '.$i)->debit($cash, $amount)->credit($sales, $amount), $this->owner->id);
            }
        });
        $postSeconds = microtime(true) - $t;
        Tenancy::clear();

        $this->assertGreaterThanOrEqual(2000, DB::table('journals')->count());

        $this->actAs($this->owner);
        $t = microtime(true);
        $tb = $ledger->trialBalance(new DateTimeImmutable('2027-12-31 23:59:59', $tz));
        $tbSeconds = microtime(true) - $t;
        $this->assertTrue($tb->isBalanced());
        // exact: sum of (1000+i).25 for i<2000 = 2000*1000 + 1999*2000/2 + 2000*0.25 = 3,999,500.00
        $this->assertSame('3999500.00', $tb->totalDebit()->toScale(2));
        Tenancy::clear();

        [$accQ, $accS] = $this->measure('/app/accounts?as_of=2027-12-31&from=2026-01-01&to=2027-12-31');
        [$ledQ, $ledS] = $this->measure('/app/ledger');

        fwrite(STDERR, sprintf("\n[2000 journals, SQLite] post %.2f s | trialBalance() %.0f ms | GET /app/accounts %.0f ms (%d queries) | GET /app/ledger %.0f ms (%d queries)\n",
            $postSeconds, $tbSeconds * 1000, $accS * 1000, $accQ, $ledS * 1000, $ledQ));

        $this->assertLessThan(5.0, $tbSeconds);
        $this->assertLessThan(10.0, $accS);
        $this->assertLessThan(40, $accQ);
    }
}
