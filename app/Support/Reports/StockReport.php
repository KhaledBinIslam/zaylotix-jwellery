<?php

namespace App\Support\Reports;

use App\Models\Item;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Ledger\LedgerService;
use App\Support\LedgerScreens\LedgerActions;
use App\Support\Math\Decimal;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Stock in hand NOW (items whose status is on hand: in stock, reserved, in transfer) of the branches in scope, the pieces
 * sold in the period, and the reconciliation of stock fine grams to the ledger account FINISHED_JEWELLERY_GOLD.
 * The difference is SHOWN, never hidden or forced to zero. Definitions: docs/jewellery/09_REPORTS.md §2.
 */
final class StockReport
{
    /** Age buckets in whole days since the piece was received: [label, min, max|null]. */
    public const BUCKETS = [['0_30', 0, 30], ['31_90', 31, 90], ['91_180', 91, 180], ['181_365', 181, 365], ['366_plus', 366, null]];

    public static function build(ReportScope $s, ?string $today = null): array
    {
        $today ??= ReportScope::today();
        $names = $s->branchNames();
        $onHand = fn () => DB::table('items as it')->where('it.business_id', $s->rootId)->whereIn('it.shop_id', $s->shopIds)->whereIn('it.status', Item::ON_HAND);
        $sums = fn ($q) => $q->selectRaw('COUNT(*) as n')->selectRaw(Exact::sum('it.net_weight', Exact::G, 'net'))->selectRaw(Exact::sum('it.fine_weight', Exact::G, 'fine'));
        $w = fn ($r) => ['count' => (int) $r->n, 'net_weight' => Exact::str($r->net, Exact::G), 'fine_weight' => Exact::str($r->fine, Exact::G)];

        $total = $w($sums($onHand())->first());
        $byBranch = $sums($onHand())->addSelect('it.shop_id as k')->groupBy('it.shop_id')->orderBy('it.shop_id')->get()
            ->map(fn ($r) => ['branch_id' => (int) $r->k, 'branch' => $names[(int) $r->k] ?? '#'.$r->k] + $w($r))->all();
        $byCategory = $sums($onHand()->join('item_categories as c', 'c.id', '=', 'it.category_id'))
            ->addSelect('c.id as k', 'c.name_bn', 'c.name_en')->groupBy('c.id', 'c.name_bn', 'c.name_en')->orderBy('c.name_en')->get()
            ->map(fn ($r) => ['category_id' => (int) $r->k, 'name_bn' => $r->name_bn, 'name_en' => $r->name_en] + $w($r))->all();
        $byPurity = $sums($onHand()->join('purities as p', 'p.id', '=', 'it.purity_id'))
            ->addSelect('p.code as k')->groupBy('p.code')->orderBy('p.code')->get()
            ->map(fn ($r) => ['purity' => (string) $r->k] + $w($r))->all();

        // ageing: one pass over the pieces, exact Decimal sums per bucket
        $buckets = [];
        foreach (self::BUCKETS as [$key]) {
            $buckets[$key] = ['bucket' => $key, 'count' => 0, 'net' => Decimal::zero(), 'fine' => Decimal::zero()];
        }
        $day = new DateTimeImmutable($today);
        $cursor = $onHand()->select('it.id', 'it.created_at')->selectRaw(Exact::val('it.net_weight', Exact::G, 'net'))
            ->selectRaw(Exact::val('it.fine_weight', Exact::G, 'fine'))->orderBy('it.id')->cursor();
        foreach ($cursor as $r) {
            $received = new DateTimeImmutable(substr((string) $r->created_at, 0, 10));
            $days = $received > $day ? 0 : (int) $received->diff($day)->days;
            $key = self::bucket($days);
            $buckets[$key]['count']++;
            $buckets[$key]['net'] = $buckets[$key]['net']->add(Exact::str($r->net, Exact::G));
            $buckets[$key]['fine'] = $buckets[$key]['fine']->add(Exact::str($r->fine, Exact::G));
        }
        $oldest = $onHand()->select('it.id', 'it.tag_no', 'it.shop_id', 'it.created_at')->selectRaw(Exact::val('it.net_weight', Exact::G, 'net'))
            ->selectRaw(Exact::val('it.fine_weight', Exact::G, 'fine'))->orderBy('it.created_at')->orderBy('it.id')->limit(25)->get()
            ->map(function ($r) use ($day, $names) {
                $received = new DateTimeImmutable(substr((string) $r->created_at, 0, 10));

                return ['id' => (int) $r->id, 'tag_no' => (string) $r->tag_no, 'branch' => $names[(int) $r->shop_id] ?? '#'.$r->shop_id,
                    'received' => $received->format('Y-m-d'), 'days' => $received > $day ? 0 : (int) $received->diff($day)->days,
                    'net_weight' => Exact::str($r->net, Exact::G), 'fine_weight' => Exact::str($r->fine, Exact::G)];
            })->all();
        $ageing = array_values(array_map(fn ($b) => ['bucket' => $b['bucket'], 'count' => $b['count'], 'net_weight' => $b['net']->toScale(5), 'fine_weight' => $b['fine']->toScale(5)], $buckets));

        // sold in the period: lines of POSTED invoices issued in the period by a branch in scope
        $sold = fn () => DB::table('invoice_lines as l')->join('invoices as i', 'i.id', '=', 'l.invoice_id')
            ->where('i.business_id', $s->rootId)->whereIn('i.shop_id', $s->shopIds)->where('i.status', 'posted')->whereBetween('i.issue_date', [$s->from, $s->to])
            ->selectRaw('COUNT(*) as n')->selectRaw(Exact::sum('l.net_weight', Exact::G, 'net'))->selectRaw(Exact::sum('l.fine_weight', Exact::G, 'fine'));
        $soldTotal = $w($sold()->first());
        $soldByPurity = $sold()->addSelect('l.purity_code as k')->groupBy('l.purity_code')->orderBy('l.purity_code')->get()
            ->map(fn ($r) => ['purity' => (string) $r->k] + $w($r))->all();

        return [
            'as_of' => $today,
            'totals' => $total,
            'by_branch' => $byBranch,
            'by_category' => $byCategory,
            'by_purity' => $byPurity,
            'ageing' => $ageing,
            'oldest' => $oldest,
            'sold' => $soldTotal,
            'sold_by_purity' => $soldByPurity,
            'reconciliation' => self::reconcile($s, $byPurity, $total['fine_weight'], $today),
            // ornaments in hand (docs/jewellery/15_ORNAMENTS.md); null when the business has no ornaments
            'ornaments' => OrnamentReport::stock($s, $today),
        ];
    }

    public static function bucket(int $days): string
    {
        foreach (self::BUCKETS as [$key, $min, $max]) {
            if ($days >= $min && ($max === null || $days <= $max)) {
                return $key;
            }
        }

        return '366_plus';
    }

    /**
     * Stock fine grams (from the item rows) against the ledger balance of FINISHED_JEWELLERY_GOLD (fine grams, through
     * today, same branch filter), per purity and in total. difference = stock − ledger.
     */
    private static function reconcile(ReportScope $s, array $stockByPurity, string $stockFine, string $today): array
    {
        $ledger = new LedgerService;
        $account = LedgerActions::acc(T::FINISHED_JEWELLERY_GOLD);
        $rows = [];
        foreach ($stockByPurity as $p) {
            $rows[$p['purity']] = ['purity' => $p['purity'], 'stock_fine' => $p['fine_weight'], 'ledger_fine' => '0.00000'];
        }
        $ledgerTotal = Decimal::zero();
        foreach ($ledger->goldBalancesByPurity(new DateTimeImmutable($today), null, $s->branchId, $account) as $b) {
            $code = (string) $b->purity;
            $rows[$code] ??= ['purity' => $code, 'stock_fine' => '0.00000', 'ledger_fine' => '0.00000'];
            $rows[$code]['ledger_fine'] = $b->balanceFine()->toScale(5);
            $ledgerTotal = $ledgerTotal->add($b->balanceFine());
        }
        ksort($rows, SORT_NATURAL);
        $rows = array_values(array_map(fn ($r) => $r + ['difference' => Decimal::of($r['stock_fine'])->sub($r['ledger_fine'])->toScale(5)], $rows));
        $diff = Decimal::of($stockFine)->sub($ledgerTotal);

        return [
            'account_code' => $account->code, 'account_name' => $account->name,
            'stock_fine' => Decimal::of($stockFine)->toScale(5), 'ledger_fine' => $ledgerTotal->toScale(5),
            'difference' => $diff->toScale(5), 'matches' => $diff->isZero(), 'by_purity' => $rows,
        ];
    }

    public static function csv(array $d): array
    {
        $wh = ['pieces', 'net_g', 'fine_g'];
        $w = fn ($r) => [$r['count'], $r['net_weight'], $r['fine_weight']];
        $rec = $d['reconciliation'];

        return [
            ['totals_as_of_'.$d['as_of'], $wh, [$w($d['totals'])]],
            ['by_branch', array_merge(['branch'], $wh), array_map(fn ($r) => array_merge([$r['branch']], $w($r)), $d['by_branch'])],
            ['by_category', array_merge(['category_bn', 'category_en'], $wh), array_map(fn ($r) => array_merge([$r['name_bn'], $r['name_en']], $w($r)), $d['by_category'])],
            ['by_purity', array_merge(['purity'], $wh), array_map(fn ($r) => array_merge([$r['purity']], $w($r)), $d['by_purity'])],
            ['ageing_days', array_merge(['bucket'], $wh), array_map(fn ($r) => array_merge([$r['bucket']], $w($r)), $d['ageing'])],
            ['sold_in_period', array_merge(['purity'], $wh), array_merge(array_map(fn ($r) => array_merge([$r['purity']], $w($r)), $d['sold_by_purity']), [array_merge(['total'], $w($d['sold']))])],
            ['reconciliation_'.$rec['account_code'], ['purity', 'stock_fine_g', 'ledger_fine_g', 'difference_g'],
                array_merge(array_map(fn ($r) => [$r['purity'], $r['stock_fine'], $r['ledger_fine'], $r['difference']], $rec['by_purity']), [['total', $rec['stock_fine'], $rec['ledger_fine'], $rec['difference']]])],
            ...OrnamentReport::stockCsv($d['ornaments'] ?? null),
        ];
    }
}
