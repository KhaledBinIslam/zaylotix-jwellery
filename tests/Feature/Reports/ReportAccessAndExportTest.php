<?php

namespace Tests\Feature\Reports;

use App\Models\ActivityLog;
use App\Support\Mortgage\MortgageService;
use App\Support\Reports\CsvExport;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class ReportAccessAndExportTest extends ReportsTestCase
{
    private const PAGES = ['/app/reports', '/app/reports/sales', '/app/reports/stock', '/app/reports/dues', '/app/reports/old-gold', '/app/reports/daily'];

    public function test_reports_need_reports_view_and_export_needs_reports_export(): void
    {
        $none = $this->createStaff($this->shop, ['sales.view']);
        $viewer = $this->createStaff($this->shop, ['reports.view']);
        foreach (self::PAGES as $url) {
            $this->page($url, $none)->assertForbidden();
            $this->page($url, $viewer)->assertOk();
        }
        foreach (['sales', 'stock', 'dues', 'old-gold', 'daily'] as $r) {
            $this->page("/app/reports/{$r}/export", $viewer)->assertForbidden();
            $this->page("/app/reports/{$r}/export")->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        }
        $this->assertFalse($this->page('/app/reports', $viewer)->viewData('page')['props']['can']['export']);
    }

    public function test_branch_staff_see_only_their_branch_and_the_owner_may_choose(): void
    {
        $branch = $this->createBranch($this->shop, ['name' => 'Branch B']);
        $this->approveRates($this->owner, $this->shop, ['22K' => '118000'], $branch);
        $this->issue(['items' => [['item_id' => $this->piece22()->id]], 'payments' => $this->cash('119500')]);
        $staff = $this->createStaff($branch, ['reports.view', 'reports.export', 'pos.sell']);
        $this->issue(['items' => [['item_id' => $this->piece21(at: $branch)->id]], 'payments' => $this->cash('62766.40')], $staff, $branch);

        $mine = $this->report('/app/reports/sales', $staff);
        $this->assertSame('62766.40', $mine['totals']['grand_total']);
        $this->assertSame([], $this->page('/app/reports/sales', $staff)->viewData('page')['props']['branches']);
        $this->page("/app/reports/sales?branch={$this->shop->id}", $staff)->assertForbidden();
        $this->page("/app/reports/sales/export?branch={$this->shop->id}", $staff)->assertForbidden();
        $this->assertStringNotContainsString('119500.00', $this->page('/app/reports/sales/export', $staff)->getContent());

        $this->assertSame('182266.40', $this->report('/app/reports/sales')['totals']['grand_total']);
        $this->assertSame('119500.00', $this->report("/app/reports/sales?branch={$this->shop->id}")['totals']['grand_total']);
        $this->assertSame('62766.40', $this->report("/app/reports/sales?branch={$branch->id}")['totals']['grand_total']);
        $this->assertCount(2, $this->page('/app/reports/sales')->viewData('page')['props']['branches']);
    }

    public function test_businesses_are_isolated_both_ways(): void
    {
        $this->issue(['items' => [['item_id' => $this->piece22()->id]], 'payments' => $this->cash('119500')]);
        [$other, $otherOwner] = $this->salesBusiness();
        $this->stock($otherOwner, ['gross_weight' => '5.832', 'making_type' => 'fixed', 'making_value' => '1000']);

        $theirs = $this->report('/app/reports/sales', $otherOwner);
        $this->assertSame(0, $theirs['totals']['count']);
        $this->assertSame(1, $this->report('/app/reports/stock', $otherOwner)['totals']['count']);
        $this->page("/app/reports/sales?branch={$this->shop->id}", $otherOwner)->assertNotFound();
        $this->page("/app/reports/stock/export?branch={$this->shop->id}", $otherOwner)->assertNotFound();

        $ours = $this->report('/app/reports/stock');
        $this->assertSame(0, $ours['totals']['count']);         // their piece is not ours; ours was sold
        $this->page("/app/reports/sales?branch={$other->id}")->assertNotFound();
        $this->assertSame('119500.00', $this->report('/app/reports/sales')['totals']['grand_total']);
    }

    public function test_csv_is_utf8_with_bom_exact_strings_formula_safe_and_audited(): void
    {
        $evil = $this->customer(['name' => '=HYPERLINK("http://x","রহিমা")']);
        $this->vatInvoice($evil);
        $res = $this->page('/app/reports/sales/export');
        $res->assertOk();
        $csv = $res->getContent();

        $this->assertStringStartsWith(CsvExport::BOM, $csv);
        $this->assertStringContainsString('attachment; filename="report-sales-', $res->headers->get('content-disposition'));
        $this->assertStringContainsString(',190850.00,', $csv);
        $this->assertStringContainsString(',9088.30,', $csv);
        $this->assertStringContainsString(",'-4.30,", $csv);              // a leading minus is quoted, digits kept
        $this->assertStringContainsString('"\'=HYPERLINK(""http://x"",""রহিমা"")"', $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
        $this->assertStringContainsString("\r\n", $csv);

        $log = ActivityLog::withoutGlobalScopes()->where('action', 'reports.export')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame($this->shop->id, (int) $log->shop_id);
        $this->assertStringContainsString('sales', $log->description);
    }

    public function test_csv_cell_rules(): void
    {
        foreach (['=1+1' => "'=1+1", '+5' => "'+5", '-2.50' => "'-2.50", '@SUM(A1)' => "'@SUM(A1)", "\tx" => "'\tx", '12.30000' => '12.30000', 'রহিমা' => 'রহিমা', '' => ''] as $in => $out) {
            $this->assertSame($out, CsvExport::cell((string) $in));
        }
        $this->assertSame('', CsvExport::cell(null));
        $this->assertSame('7', CsvExport::cell(7));
        $this->expectException(\InvalidArgumentException::class);
        CsvExport::cell(1.5);
    }

    public function test_mortgage_report_needs_the_feature_and_reads_the_library(): void
    {
        $this->page('/app/reports/mortgage')->assertForbidden();
        $this->page('/app/reports/mortgage/export')->assertForbidden();
        $this->assertNotContains('mortgage', $this->page('/app/reports')->viewData('page')['props']['reports']);

        Carbon::setTestNow(Carbon::parse('2026-06-01 10:00:00', 'Asia/Dhaka'));
        try {
            $this->grantFeature($this->shop, 'mortgage');
            Tenancy::forgetShopCache();
            $party = $this->customer();
            $this->actAs($this->owner);
            $m = MortgageService::open([
                'client_uuid' => (string) Str::uuid(), 'party_id' => $party->id, 'start_date' => '2026-01-01', 'maturity_date' => '2026-04-01',
                'principal' => '50000', 'disbursed_via' => 'cash', 'interest_method' => 'simple_on_outstanding', 'monthly_rate_percent' => '2',
                'day_count' => 'thirty_day_month', 'allocation' => 'interest_first',
                'items' => [['description' => 'Bala', 'purity_id' => $this->purityId($this->shop, '22K'), 'gross' => '11.664', 'appraised_value' => '120000']],
            ], $this->owner);

            $r = $this->report('/app/reports/mortgage?to=2026-06-01');
            // the library's day count (MortgageServiceTest): 151 days, 50,000 × 2 × 151 / 3000 = 5,033.33; matured 1 Apr → overdue
            $this->assertSame('2026-06-01', $r['as_of']);
            $this->assertSame(1, $r['count']);
            $this->assertSame(['principal_outstanding' => '50000.00', 'interest_due' => '5033.33', 'payable' => '55033.33'], $r['totals']);
            $this->assertSame($m->id, $r['rows'][0]['id']);
            $this->assertSame('overdue', $r['rows'][0]['flag']);
            $this->assertSame([$m->id], array_column($r['attention'], 'id'));
            $this->assertStringContainsString(',55033.33,', $this->page('/app/reports/mortgage/export')->getContent());

            $early = $this->report('/app/reports/mortgage?from=2026-01-01&to=2026-01-31');   // 30 days: 1,000.00
            $this->assertSame('1000.00', $early['totals']['interest_due']);
            $this->assertSame('active', $early['rows'][0]['flag']);
        } finally {
            Carbon::setTestNow();
        }
    }
}
