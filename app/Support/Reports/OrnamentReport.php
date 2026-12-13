<?php

namespace App\Support\Reports;

use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Math\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * The ornament sections of the Sales and Stock reports (docs/jewellery/15_ORNAMENTS.md). Both return NULL for a business
 * that has never had an ornament product, so the reports of a shop without the module are exactly as before.
 * Exact sums only (LedgerSql through Exact); nothing is a float.
 */
final class OrnamentReport
{
    public static function has(ReportScope $s): bool
    {
        return DB::table('ornament_products')->where('business_id', $s->rootId)->exists();
    }

    /** Ornament lines of POSTED invoices of the period (branches in scope), by category and in total. */
    public static function sales(ReportScope $s): ?array
    {
        if (! self::has($s)) {
            return null;
        }
        $q = fn () => DB::table('invoice_ornament_lines as o')->join('invoices as i', 'i.id', '=', 'o.invoice_id')
            ->where('i.business_id', $s->rootId)->whereIn('i.shop_id', $s->shopIds)->where('i.status', 'posted')
            ->whereBetween('i.issue_date', [$s->from, $s->to])
            ->selectRaw('COUNT(*) as n')->selectRaw('COALESCE(SUM(o.quantity), 0) as qty')
            ->selectRaw(Exact::sum('o.subtotal', Exact::M, 'sub'))->selectRaw(Exact::sum('o.line_discount', Exact::M, 'disc'))
            ->selectRaw(Exact::sum('o.tax', Exact::M, 'tax'))->selectRaw(Exact::sum('o.line_total', Exact::M, 'total'))
            ->selectRaw(Exact::sum('o.cost_total', Exact::M, 'cost'));
        $row = fn ($r) => [
            'lines' => (int) $r->n, 'quantity' => (string) (int) $r->qty, 'subtotal' => Exact::str($r->sub, Exact::M),
            'line_discount' => Exact::str($r->disc, Exact::M), 'tax' => Exact::str($r->tax, Exact::M), 'line_total' => Exact::str($r->total, Exact::M),
            'cost' => Exact::str($r->cost, Exact::M),
            'margin' => Decimal::of(Exact::str($r->sub, Exact::M))->sub(Exact::str($r->disc, Exact::M))->sub(Exact::str($r->cost, Exact::M))->toScale(2),
        ];

        return [
            'totals' => $row($q()->first()),
            'by_category' => $q()->selectRaw("COALESCE(o.category, '') as k")->groupBy('o.category')->orderBy('o.category')->get()
                ->map(fn ($r) => ['category' => (string) $r->k] + $row($r))->all(),
        ];
    }

    /**
     * Ornaments in hand NOW at the branches in scope: products with stock, pieces, value at cost and at sale price, low stock.
     * For the whole business the stock value is reconciled to the ORNAMENT_INVENTORY ledger balance (difference shown, never
     * hidden). For one branch there is no reconciliation: transfers move cost between branches without a journal.
     */
    public static function stock(ReportScope $s, string $today): ?array
    {
        if (! self::has($s)) {
            return null;
        }
        $base = fn () => DB::table('ornament_stocks as st')->join('ornament_products as p', 'p.id', '=', 'st.product_id')
            ->where('st.business_id', $s->rootId)->whereIn('st.shop_id', $s->shopIds)->where('st.quantity', '>', 0);
        $sum = fn ($q) => $q->selectRaw('COUNT(DISTINCT st.product_id) as n')->selectRaw('COALESCE(SUM(st.quantity), 0) as qty')
            ->selectRaw(Exact::sum('st.value', Exact::M, 'cost'))->selectRaw(Exact::sum('st.quantity * p.sale_price', Exact::M, 'sale'));
        $row = fn ($r) => ['products' => (int) $r->n, 'pieces' => (string) (int) $r->qty, 'value_cost' => Exact::str($r->cost, Exact::M), 'value_sale' => Exact::str($r->sale, Exact::M)];
        $totals = $row($sum($base())->first());
        $byCategory = $sum($base())->selectRaw("COALESCE(p.category, '') as k")->groupBy('p.category')->orderBy('p.category')->get()
            ->map(fn ($r) => ['category' => (string) $r->k] + $row($r))->all();
        $low = DB::table('ornament_products as p')->where('p.business_id', $s->rootId)->where('p.is_active', true)->where('p.low_stock_level', '>', 0)
            ->whereRaw('(SELECT COALESCE(SUM(x.quantity), 0) FROM ornament_stocks x WHERE x.product_id = p.id AND x.shop_id IN ('.implode(',', array_map('intval', $s->shopIds ?: [0])).')) <= p.low_stock_level')
            ->count();

        $reconciliation = null;
        if ($s->branchId === null) {
            $account = DB::table('accounts')->where('shop_id', $s->rootId)->where('system_key', T::ORNAMENT_INVENTORY)->first(['id', 'code']);
            $ledger = Decimal::zero();
            if ($account) {
                $r = DB::table('journal_money_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')
                    ->where('l.shop_id', $s->rootId)->where('l.account_id', $account->id)->where('j.accounting_date', '<=', $today)
                    ->selectRaw(Exact::sum("CASE WHEN l.side = 'D' THEN l.amount ELSE 0 END", Exact::M, 'd'))
                    ->selectRaw(Exact::sum("CASE WHEN l.side = 'C' THEN l.amount ELSE 0 END", Exact::M, 'c'))->first();
                $ledger = Decimal::of(Exact::str($r->d, Exact::M))->sub(Exact::str($r->c, Exact::M));
            }
            $all = DB::table('ornament_stocks')->where('business_id', $s->rootId)->selectRaw(Exact::sum('value', Exact::M, 'v'))->first();
            $stock = Decimal::of(Exact::str($all->v, Exact::M));
            $diff = $stock->sub($ledger);
            $reconciliation = ['account_code' => $account->code ?? '1235', 'stock_value' => $stock->toScale(2), 'ledger_value' => $ledger->toScale(2),
                'difference' => $diff->toScale(2), 'matches' => $diff->isZero()];
        }

        return ['totals' => $totals + ['low' => $low], 'by_category' => $byCategory, 'reconciliation' => $reconciliation];
    }

    /** @return list<array{0:string,1:list<string>,2:list<list<string|int|null>>}> */
    public static function salesCsv(?array $d): array
    {
        if ($d === null) {
            return [];
        }
        $h = ['lines', 'pieces', 'subtotal', 'discount', 'vat', 'line_total', 'cost', 'margin'];
        $r = fn ($x) => [$x['lines'], $x['quantity'], $x['subtotal'], $x['line_discount'], $x['tax'], $x['line_total'], $x['cost'], $x['margin']];

        return [
            ['ornaments_totals', $h, [$r($d['totals'])]],
            ['ornaments_by_category', array_merge(['category'], $h), array_map(fn ($x) => array_merge([$x['category']], $r($x)), $d['by_category'])],
        ];
    }

    public static function stockCsv(?array $d): array
    {
        if ($d === null) {
            return [];
        }
        $h = ['products', 'pieces', 'value_cost', 'value_sale'];
        $r = fn ($x) => [$x['products'], $x['pieces'], $x['value_cost'], $x['value_sale']];
        $out = [
            ['ornaments_stock', $h, [$r($d['totals'])]],
            ['ornaments_stock_by_category', array_merge(['category'], $h), array_map(fn ($x) => array_merge([$x['category']], $r($x)), $d['by_category'])],
        ];
        if ($rec = $d['reconciliation']) {
            $out[] = ['ornaments_reconciliation_'.$rec['account_code'], ['stock_value', 'ledger_value', 'difference'], [[$rec['stock_value'], $rec['ledger_value'], $rec['difference']]]];
        }

        return $out;
    }
}
