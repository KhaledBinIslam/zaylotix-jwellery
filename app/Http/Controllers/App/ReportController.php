<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Support\Activity;
use App\Support\Reports\CsvExport;
use App\Support\Reports\DailyReport;
use App\Support\Reports\DuesReport;
use App\Support\Reports\MortgageReport;
use App\Support\Reports\OldGoldReport;
use App\Support\Reports\ReportScope;
use App\Support\Reports\SalesReport;
use App\Support\Reports\StockReport;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * Reports (Module 9). Read-only. Every figure is an exact decimal string computed on the server from stored rows
 * (invoices, items, old-gold transactions, mortgages, ledger lines) and every row carries the id of the document or
 * journal it came from. Scope (period + branch) is resolved by ReportScope: the owner may choose a branch, everybody
 * else sees only the branch they act for. CSV export needs reports.export and is audited.
 */
class ReportController extends Controller
{
    /** report key => [builder class, page component] */
    private const REPORTS = [
        'sales' => [SalesReport::class, 'App/Reports/Sales'],
        'stock' => [StockReport::class, 'App/Reports/Stock'],
        'dues' => [DuesReport::class, 'App/Reports/Dues'],
        'mortgage' => [MortgageReport::class, 'App/Reports/Mortgage'],
        'oldGold' => [OldGoldReport::class, 'App/Reports/OldGold'],
        'daily' => [DailyReport::class, 'App/Reports/Daily'],
    ];

    public function index()
    {
        return Inertia::render('App/Reports/Index', [
            'reports' => array_values(array_filter(array_keys(self::REPORTS), fn ($k) => $k !== 'mortgage' || Tenancy::shop()->hasFeature('mortgage'))),
            'can' => $this->can(),
        ]);
    }

    public function sales(Request $r) { return $this->page($r, 'sales'); }

    public function stock(Request $r) { return $this->page($r, 'stock'); }

    public function dues(Request $r) { return $this->page($r, 'dues'); }

    public function mortgage(Request $r) { return $this->page($r, 'mortgage'); }

    public function oldGold(Request $r) { return $this->page($r, 'oldGold'); }

    public function daily(Request $r) { return $this->page($r, 'daily'); }

    public function export(Request $request, string $report)
    {
        abort_unless(isset(self::REPORTS[$report]), 404);
        if ($report === 'mortgage') {
            abort_unless(Tenancy::shop()->hasFeature('mortgage'), 403);
        }
        $scope = $this->scope($request, $report);
        [$class] = self::REPORTS[$report];
        $data = $class::build($scope);
        $branch = $scope->branchId === null ? 'all' : ($scope->branchNames()[$scope->branchId] ?? (string) $scope->branchId);
        $body = CsvExport::render([
            'report: '.$report,
            'period: '.$scope->from.' .. '.$scope->to,
            'branch: '.$branch,
        ], $class::csv($data));

        Activity::log('reports.export', 'Report '.$report.' exported ('.$scope->from.' .. '.$scope->to.', branch '.$branch.')', null,
            ['report' => $report] + $scope->filters(), true);

        $name = 'report-'.$report.'-'.$scope->from.'-'.$scope->to.($scope->branchId ? '-b'.$scope->branchId : '').'.csv';

        return response($body, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function page(Request $request, string $report)
    {
        $scope = $this->scope($request, $report);
        [$class, $component] = self::REPORTS[$report];

        return Inertia::render($component, [
            'report' => $class::build($scope),
            'filters' => $scope->filters(),
            'branches' => $scope->branchOptions(),
            'can' => $this->can(),
        ]);
    }

    private function scope(Request $request, string $report): ReportScope
    {
        if ($report === 'daily' && $request->filled('date')) {
            $request->merge(['from' => $request->input('date'), 'to' => $request->input('date')]);
        }

        return ReportScope::fromRequest($request, Auth::guard('web')->user());
    }

    private function can(): array
    {
        $user = Auth::guard('web')->user();

        return ['export' => $user->hasPermission('reports.export'), 'owner' => $user->isOwner()];
    }
}
