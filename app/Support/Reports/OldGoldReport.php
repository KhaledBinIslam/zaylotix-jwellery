<?php

namespace App\Support\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Old gold taken in during the period (txn_date within [from, to], by a branch in scope): purchases (paid for in money)
 * and exchanges (taken as part-payment on an invoice). Posted transactions make the figures; cancelled ones are listed
 * apart. Definitions: docs/jewellery/09_REPORTS.md §5.
 */
final class OldGoldReport
{
    public static function build(ReportScope $s): array
    {
        $names = $s->branchNames();
        $base = fn () => DB::table('old_gold_transactions as t')->where('t.business_id', $s->rootId)->whereIn('t.shop_id', $s->shopIds)
            ->whereBetween('t.txn_date', [$s->from, $s->to]);
        $money = fn ($q) => $q->selectRaw('COUNT(*) as n')->selectRaw(Exact::sum('t.gross_value', Exact::M, 'gross'))
            ->selectRaw(Exact::sum('t.deduction_total', Exact::M, 'deduction'))->selectRaw(Exact::sum('t.total_value', Exact::M, 'total'))
            ->selectRaw(Exact::sum('t.paid_total', Exact::M, 'paid'));
        $m = fn ($r) => ['count' => (int) $r->n, 'gross_value' => Exact::str($r->gross, Exact::M), 'deduction_total' => Exact::str($r->deduction, Exact::M),
            'total_value' => Exact::str($r->total, Exact::M), 'paid_total' => Exact::str($r->paid, Exact::M)];

        $byType = $money($base()->where('t.status', 'posted'))->addSelect('t.type as k')->groupBy('t.type')->orderBy('t.type')->get()
            ->map(fn ($r) => ['type' => (string) $r->k] + $m($r))->all();
        $totals = $m($money($base()->where('t.status', 'posted'))->first());

        $lines = DB::table('old_gold_lines as l')->joinSub($base()->where('t.status', 'posted')->select('t.id'), 'pt', 'pt.id', '=', 'l.old_gold_transaction_id')
            ->selectRaw('l.purity_code as k, COUNT(*) as n')->selectRaw(Exact::sum('l.net_weight', Exact::G, 'net'))->selectRaw(Exact::sum('l.fine_weight', Exact::G, 'fine'))
            ->selectRaw(Exact::sum('l.value', Exact::M, 'value'))->groupBy('l.purity_code')->orderBy('l.purity_code')->get()
            ->map(fn ($r) => ['purity' => (string) $r->k, 'lines' => (int) $r->n, 'net_weight' => Exact::str($r->net, Exact::G),
                'fine_weight' => Exact::str($r->fine, Exact::G), 'value' => Exact::str($r->value, Exact::M)])->all();

        return [
            'totals' => $totals,
            'by_type' => $byType,
            'by_purity' => $lines,
            'transactions' => self::rows($base()->where('t.status', 'posted'), $names),
            'cancelled' => self::rows($base()->where('t.status', 'cancelled'), $names),
        ];
    }

    private static function rows(Builder $q, array $names): array
    {
        return $q->leftJoin('parties as p', 'p.id', '=', 't.party_id')->leftJoin('invoices as i', 'i.id', '=', 't.invoice_id')
            ->select('t.id', 't.number', 't.txn_date', 't.type', 't.shop_id', 'p.name as party', 't.invoice_id', 'i.number as invoice_number', 't.journal_id', 't.cancel_journal_id')
            ->selectRaw(Exact::val('t.total_value', Exact::M, 'total'))->selectRaw(Exact::val('t.paid_total', Exact::M, 'paid'))
            ->orderBy('t.txn_date')->orderBy('t.id')->get()->map(fn ($r) => [
                'id' => (int) $r->id, 'number' => (string) $r->number, 'date' => (string) $r->txn_date, 'type' => (string) $r->type,
                'branch' => $names[(int) $r->shop_id] ?? '#'.$r->shop_id, 'party' => $r->party,
                'invoice_id' => $r->invoice_id === null ? null : (int) $r->invoice_id, 'invoice_number' => $r->invoice_number,
                'journal_id' => $r->journal_id === null ? null : (int) $r->journal_id, 'cancel_journal_id' => $r->cancel_journal_id === null ? null : (int) $r->cancel_journal_id,
                'total_value' => Exact::str($r->total, Exact::M), 'paid_total' => Exact::str($r->paid, Exact::M),
            ])->all();
    }

    public static function csv(array $d): array
    {
        $mh = ['transactions', 'gross_value', 'deduction', 'total_value', 'paid'];
        $m = fn ($r) => [$r['count'], $r['gross_value'], $r['deduction_total'], $r['total_value'], $r['paid_total']];
        $row = fn ($r) => [$r['number'], $r['date'], $r['type'], $r['branch'], $r['party'], $r['invoice_number'], $r['journal_id'], $r['total_value'], $r['paid_total']];
        $rh = ['number', 'date', 'type', 'branch', 'customer', 'invoice', 'journal_id', 'total_value', 'paid'];

        return [
            ['totals', $mh, [$m($d['totals'])]],
            ['by_type', array_merge(['type'], $mh), array_map(fn ($r) => array_merge([$r['type']], $m($r)), $d['by_type'])],
            ['by_purity', ['purity', 'lines', 'net_g', 'fine_g', 'value'], array_map(fn ($r) => [$r['purity'], $r['lines'], $r['net_weight'], $r['fine_weight'], $r['value']], $d['by_purity'])],
            ['transactions', $rh, array_map($row, $d['transactions'])],
            ['cancelled', $rh, array_map($row, $d['cancelled'])],
        ];
    }
}
