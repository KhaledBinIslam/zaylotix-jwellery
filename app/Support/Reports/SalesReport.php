<?php

namespace App\Support\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Sales of the period (invoices whose issue_date is within [from, to], issued by a branch in scope).
 * POSTED invoices make every figure; CANCELLED invoices (status as of now) are excluded and listed on their own.
 * Definitions: docs/jewellery/09_REPORTS.md §1.
 */
final class SalesReport
{
    private const MONEY = ['subtotal', 'discount_total', 'tax_total', 'round_off', 'grand_total', 'paid_total', 'due_total'];

    public static function build(ReportScope $s): array
    {
        $names = $s->branchNames();
        $posted = self::invoices($s)->where('i.status', 'posted');

        $totals = self::sums(clone $posted)->selectRaw('COUNT(*) as n')->first();
        $byDay = self::sums(clone $posted)->selectRaw('i.issue_date as k, COUNT(*) as n')->groupBy('i.issue_date')->orderBy('i.issue_date')->get();
        $bySeller = self::sums(clone $posted)->leftJoin('users as u', 'u.id', '=', 'i.created_by')
            ->selectRaw('i.created_by as k, u.name as label, COUNT(*) as n')->groupBy('i.created_by', 'u.name')->orderBy('u.name')->get();
        $byBranch = self::sums(clone $posted)->selectRaw('i.shop_id as k, COUNT(*) as n')->groupBy('i.shop_id')->orderBy('i.shop_id')->get();

        $lines = fn () => DB::table('invoice_lines as l')->joinSub((clone $posted)->select('i.id'), 'pi', 'pi.id', '=', 'l.invoice_id')
            ->selectRaw('COUNT(*) as n')
            ->selectRaw(Exact::sum('l.net_weight', Exact::G, 'net'))->selectRaw(Exact::sum('l.fine_weight', Exact::G, 'fine'))
            ->selectRaw(Exact::sum('l.line_discount', Exact::M, 'discount'))->selectRaw(Exact::sum('l.tax', Exact::M, 'tax'))
            ->selectRaw(Exact::sum('l.line_total', Exact::M, 'total'));
        $byCategory = $lines()->selectRaw("COALESCE(l.category, '') as k")->groupBy('l.category')->orderBy('l.category')->get();
        $byPurity = $lines()->selectRaw('l.purity_code as k')->groupBy('l.purity_code')->orderBy('l.purity_code')->get();

        $rows = self::rows(clone $posted, $names);
        $cancelled = self::invoices($s)->where('i.status', 'cancelled');
        $cancelledTotals = self::sums(clone $cancelled)->selectRaw('COUNT(*) as n')->first();

        return [
            'totals' => self::money($totals) + ['count' => (int) $totals->n],
            'by_day' => $byDay->map(fn ($r) => ['date' => (string) $r->k, 'count' => (int) $r->n] + self::money($r))->all(),
            'by_salesperson' => $bySeller->map(fn ($r) => ['user_id' => (int) $r->k, 'name' => (string) ($r->label ?? '#'.$r->k), 'count' => (int) $r->n] + self::money($r))->all(),
            'by_branch' => $byBranch->map(fn ($r) => ['branch_id' => (int) $r->k, 'branch' => $names[(int) $r->k] ?? '#'.$r->k, 'count' => (int) $r->n] + self::money($r))->all(),
            'by_category' => $byCategory->map(fn ($r) => ['category' => (string) $r->k] + self::lineSums($r))->all(),
            'by_purity' => $byPurity->map(fn ($r) => ['purity' => (string) $r->k] + self::lineSums($r))->all(),
            'invoices' => $rows,
            'cancelled' => self::rows($cancelled, $names, true),
            'cancelled_totals' => self::money($cancelledTotals) + ['count' => (int) $cancelledTotals->n],
            // ornament lines (docs/jewellery/15_ORNAMENTS.md); null when the business has no ornaments. Invoice totals above include them.
            'ornaments' => OrnamentReport::sales($s),
        ];
    }

    /** Invoices of the period issued by a branch in scope (no status filter). */
    private static function invoices(ReportScope $s): Builder
    {
        return DB::table('invoices as i')->where('i.business_id', $s->rootId)->whereIn('i.shop_id', $s->shopIds)
            ->whereBetween('i.issue_date', [$s->from, $s->to]);
    }

    private static function sums(Builder $q): Builder
    {
        foreach (self::MONEY as $c) {
            $q->selectRaw(Exact::sum('i.'.$c, Exact::M, $c));
        }

        return $q;
    }

    private static function money(object $r): array
    {
        $out = [];
        foreach (self::MONEY as $c) {
            $out[$c] = Exact::str($r->{$c}, Exact::M);
        }

        return $out;
    }

    private static function lineSums(object $r): array
    {
        return [
            'lines' => (int) $r->n, 'net_weight' => Exact::str($r->net, Exact::G), 'fine_weight' => Exact::str($r->fine, Exact::G),
            'line_discount' => Exact::str($r->discount, Exact::M), 'tax' => Exact::str($r->tax, Exact::M), 'line_total' => Exact::str($r->total, Exact::M),
        ];
    }

    /** One row per invoice, with the journal that carries it (drill-down). */
    private static function rows(Builder $q, array $names, bool $cancelled = false): array
    {
        $q->leftJoin('parties as p', 'p.id', '=', 'i.party_id')->leftJoin('users as u', 'u.id', '=', 'i.created_by')
            ->select('i.id', 'i.number', 'i.issue_date', 'i.shop_id', 'i.party_id', 'p.name as party', 'u.name as seller', 'i.journal_id', 'i.cancel_journal_id', 'i.cancel_reason');
        foreach (self::MONEY as $c) {
            $q->selectRaw(Exact::val('i.'.$c, Exact::M, $c));
        }

        return $q->orderBy('i.issue_date')->orderBy('i.id')->get()->map(fn ($r) => [
            'id' => (int) $r->id, 'number' => (string) $r->number, 'date' => (string) $r->issue_date,
            'branch' => $names[(int) $r->shop_id] ?? '#'.$r->shop_id, 'party_id' => $r->party_id === null ? null : (int) $r->party_id,
            'party' => $r->party, 'seller' => $r->seller,
            'journal_id' => $r->journal_id === null ? null : (int) $r->journal_id,
        ] + self::money($r) + ($cancelled ? ['cancel_journal_id' => $r->cancel_journal_id === null ? null : (int) $r->cancel_journal_id, 'cancel_reason' => $r->cancel_reason] : []))->all();
    }

    /** @return list<array{0:string, 1:list<string>, 2:list<list<string|int|null>>}> CSV sections: title, header, rows */
    public static function csv(array $d): array
    {
        $m = fn (array $r) => [$r['subtotal'], $r['discount_total'], $r['tax_total'], $r['round_off'], $r['grand_total'], $r['paid_total'], $r['due_total']];
        $mh = ['subtotal', 'discount', 'vat', 'round_off', 'grand_total', 'paid', 'due'];
        $lh = ['lines', 'net_g', 'fine_g', 'line_discount', 'vat', 'line_total'];
        $l = fn (array $r) => [$r['lines'], $r['net_weight'], $r['fine_weight'], $r['line_discount'], $r['tax'], $r['line_total']];

        return [
            ['totals', array_merge(['invoices'], $mh), [array_merge([$d['totals']['count']], $m($d['totals']))]],
            ['by_day', array_merge(['date', 'invoices'], $mh), array_map(fn ($r) => array_merge([$r['date'], $r['count']], $m($r)), $d['by_day'])],
            ['by_salesperson', array_merge(['salesperson', 'invoices'], $mh), array_map(fn ($r) => array_merge([$r['name'], $r['count']], $m($r)), $d['by_salesperson'])],
            ['by_branch', array_merge(['branch', 'invoices'], $mh), array_map(fn ($r) => array_merge([$r['branch'], $r['count']], $m($r)), $d['by_branch'])],
            ['by_category', array_merge(['category'], $lh), array_map(fn ($r) => array_merge([$r['category']], $l($r)), $d['by_category'])],
            ['by_purity', array_merge(['purity'], $lh), array_map(fn ($r) => array_merge([$r['purity']], $l($r)), $d['by_purity'])],
            ['invoices', array_merge(['number', 'date', 'branch', 'customer', 'salesperson', 'journal_id'], $mh),
                array_map(fn ($r) => array_merge([$r['number'], $r['date'], $r['branch'], $r['party'], $r['seller'], $r['journal_id']], $m($r)), $d['invoices'])],
            ['cancelled', array_merge(['number', 'date', 'branch', 'customer', 'journal_id', 'cancel_journal_id', 'reason'], $mh),
                array_map(fn ($r) => array_merge([$r['number'], $r['date'], $r['branch'], $r['party'], $r['journal_id'], $r['cancel_journal_id'], $r['cancel_reason']], $m($r)), $d['cancelled'])],
            ...OrnamentReport::salesCsv($d['ornaments'] ?? null),
        ];
    }
}
