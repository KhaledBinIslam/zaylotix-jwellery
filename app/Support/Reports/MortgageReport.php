<?php

namespace App\Support\Reports;

use App\Models\Mortgage;
use App\Models\Shop;
use App\Support\Math\Decimal;
use App\Support\Mortgage\MortgageService;
use App\Support\Mortgage\MortgageStatus;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

/**
 * Active gold-mortgage loans of the branches in scope (opened on or before `as_of`), each figure from the mortgage library
 * through MortgageService::statement() as of `as_of` = min(to, today). Overdue / matured / due soon are the library's
 * status, using the shop's due-soon window. Only reachable when the business has the `mortgage` feature.
 * Definitions: docs/jewellery/09_REPORTS.md §4.
 */
final class MortgageReport
{
    public static function build(ReportScope $s): array
    {
        $asOf = min($s->to, ReportScope::today());
        $soon = MortgageService::dueSoonDays(Tenancy::shop());
        $names = $s->branchNames();
        $parties = DB::table('parties')->where('shop_id', $s->rootId)->pluck('name', 'id');
        $list = Mortgage::withoutGlobalScopes()->where('business_id', $s->rootId)->whereIn('shop_id', $s->shopIds)
            ->where('status', Mortgage::ACTIVE)->where('start_date', '<=', $asOf)->orderBy('id')->get();

        $keys = ['principal_outstanding', 'interest_due', 'payable'];
        $totals = array_fill_keys($keys, Decimal::zero());
        $flags = [];
        $rows = [];
        foreach ($list as $m) {
            $st = MortgageService::statement($m, $asOf, $soon);
            $flag = $st->status->value;
            $row = [
                'id' => (int) $m->id, 'number' => (string) $m->number, 'party' => $parties[$m->party_id] ?? '#'.$m->party_id,
                'branch' => $names[(int) $m->shop_id] ?? '#'.$m->shop_id, 'start_date' => $m->start_date->format('Y-m-d'),
                'maturity_date' => $st->maturityDate->format('Y-m-d'), 'days_to_maturity' => $st->daysToMaturity,
                'principal' => Decimal::of((string) $m->principal)->toScale(2),
                'principal_outstanding' => $st->principalOutstanding->toScale(2), 'interest_due' => $st->interestDue->toScale(2),
                'payable' => $st->totalPayableToRedeem->toScale(2), 'flag' => $flag, 'journal_id' => $m->journal_id === null ? null : (int) $m->journal_id,
            ];
            foreach ($keys as $k) {
                $totals[$k] = $totals[$k]->add($row[$k]);
            }
            $flags[$flag] = ($flags[$flag] ?? 0) + 1;
            $rows[] = $row;
        }
        ksort($flags);

        return [
            'as_of' => $asOf, 'due_soon_days' => $soon,
            'count' => count($rows), 'by_flag' => $flags,
            'totals' => array_map(fn (Decimal $d) => $d->toScale(2), $totals),
            'rows' => $rows,
            'attention' => array_values(array_filter($rows, fn ($r) => in_array($r['flag'], [MortgageStatus::Overdue->value, MortgageStatus::Matured->value, MortgageStatus::DueSoon->value], true))),
        ];
    }

    public static function csv(array $d): array
    {
        return [
            ['active_loans_as_of_'.$d['as_of'], ['number', 'customer', 'branch', 'start', 'maturity', 'days_to_maturity', 'status', 'principal', 'principal_outstanding', 'interest_due', 'payable', 'journal_id'],
                array_merge(
                    array_map(fn ($r) => [$r['number'], $r['party'], $r['branch'], $r['start_date'], $r['maturity_date'], $r['days_to_maturity'], $r['flag'], $r['principal'], $r['principal_outstanding'], $r['interest_due'], $r['payable'], $r['journal_id']], $d['rows']),
                    [['total', '', '', '', '', '', '', '', $d['totals']['principal_outstanding'], $d['totals']['interest_due'], $d['totals']['payable'], '']],
                )],
        ];
    }
}
