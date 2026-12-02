<?php

namespace App\Support\Reports;

use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\LedgerScreens\LedgerActions;
use App\Support\Math\Decimal;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What customers owe as of `to`: MONEY (ledger account ACCOUNTS_RECEIVABLE) and GOLD (CUSTOMER_GOLD_DUE, fine grams),
 * per customer, aged FIFO: every payment / settlement clears the OLDEST open debit first, and what is still open is aged
 * by the days from its journal date to `to`. Only customers whose balance is greater than zero are listed.
 * Read straight from the ledger lines (exact). Definitions: docs/jewellery/09_REPORTS.md §3.
 */
final class DuesReport
{
    public static function build(ReportScope $s): array
    {
        $names = DB::table('parties')->where('shop_id', $s->rootId)->pluck('name', 'id');
        $money = self::age($s, 'money', $names);
        $gold = self::age($s, 'gold', $names);

        return ['as_of' => $s->to, 'money' => $money, 'gold' => $gold];
    }

    private static function age(ReportScope $s, string $unit, $names): array
    {
        $isMoney = $unit === 'money';
        $scale = $isMoney ? Exact::M : Exact::G;
        $account = LedgerActions::acc($isMoney ? T::ACCOUNTS_RECEIVABLE : T::CUSTOMER_GOLD_DUE);
        $q = DB::table($isMoney ? 'journal_money_lines as l' : 'journal_gold_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('l.shop_id', $s->rootId)->where('j.shop_id', $s->rootId)->where('l.account_id', $account->id)
            ->where('l.party_type', 'customer')->whereNotNull('l.party_id')->where('j.accounting_date', '<=', $s->to)
            ->when($s->branchId !== null, fn ($q) => $q->where('j.branch_id', $s->branchId))
            ->select('l.party_id', 'j.id as journal_id', 'j.accounting_date')
            ->selectRaw($isMoney ? "CASE WHEN l.side = 'D' THEN 1 ELSE 0 END as up" : "CASE WHEN l.direction = 'in' THEN 1 ELSE 0 END as up")
            ->selectRaw(Exact::val($isMoney ? 'l.amount' : 'l.fine_grams', $scale, 'amt'))
            ->orderBy('l.party_id')->orderBy('j.accounting_date')->orderBy('j.number')->orderBy('l.id');

        $to = new DateTimeImmutable($s->to);
        $parties = [];
        foreach ($q->cursor() as $r) {
            $pid = (int) $r->party_id;
            $parties[$pid] ??= ['open' => [], 'carry' => Decimal::zero()];
            $p = &$parties[$pid];
            $amt = Decimal::of(Exact::str($r->amt, $scale));
            if ((int) $r->up === 1) {
                // a new debit first absorbs any unapplied credit
                $use = $amt->min($p['carry']);
                $p['carry'] = $p['carry']->sub($use);
                $amt = $amt->sub($use);
                if ($amt->isPositive()) {
                    $p['open'][] = ['date' => (string) $r->accounting_date, 'journal_id' => (int) $r->journal_id, 'left' => $amt];
                }
            } else {
                foreach ($p['open'] as $i => $o) {
                    if (! $amt->isPositive()) {
                        break;
                    }
                    $use = $amt->min($o['left']);
                    $p['open'][$i]['left'] = $o['left']->sub($use);
                    $amt = $amt->sub($use);
                }
                $p['open'] = array_values(array_filter($p['open'], fn ($o) => $o['left']->isPositive()));
                $p['carry'] = $p['carry']->add($amt);
            }
            unset($p);
        }

        $totals = ['balance' => Decimal::zero()];
        foreach (StockReport::BUCKETS as [$k]) {
            $totals[$k] = Decimal::zero();
        }
        $rows = [];
        foreach ($parties as $pid => $p) {
            if ($p['open'] === []) {
                continue;
            }
            $row = ['party_id' => $pid, 'name' => $names[$pid] ?? '#'.$pid, 'balance' => Decimal::zero()];
            foreach (StockReport::BUCKETS as [$k]) {
                $row[$k] = Decimal::zero();
            }
            foreach ($p['open'] as $o) {
                $days = (int) (new DateTimeImmutable($o['date']))->diff($to)->days;
                $k = StockReport::bucket($days);
                $row[$k] = $row[$k]->add($o['left']);
                $row['balance'] = $row['balance']->add($o['left']);
            }
            $row['oldest_date'] = $p['open'][0]['date'];
            $row['oldest_journal_id'] = $p['open'][0]['journal_id'];
            foreach ($totals as $k => $v) {
                $totals[$k] = $v->add($row[$k]);
            }
            foreach ($row as $k => $v) {
                if ($v instanceof Decimal) {
                    $row[$k] = $v->toScale($scale);
                }
            }
            $rows[] = $row;
        }
        usort($rows, fn ($a, $b) => Decimal::of($b['balance'])->cmp($a['balance']) ?: $a['party_id'] <=> $b['party_id']);

        return [
            'account_code' => $account->code,
            'rows' => $rows,
            'totals' => array_map(fn (Decimal $d) => $d->toScale($scale), $totals),
        ];
    }

    public static function csv(array $d): array
    {
        $b = array_map(fn ($x) => $x[0], StockReport::BUCKETS);
        $section = fn (array $x, string $title) => [$title.'_'.$x['account_code'].'_as_of_'.$d['as_of'], array_merge(['customer', 'balance'], array_map(fn ($k) => 'days_'.$k, $b), ['oldest_date', 'oldest_journal_id']),
            array_merge(
                array_map(fn ($r) => array_merge([$r['name'], $r['balance']], array_map(fn ($k) => $r[$k], $b), [$r['oldest_date'], $r['oldest_journal_id']]), $x['rows']),
                [array_merge(['total', $x['totals']['balance']], array_map(fn ($k) => $x['totals'][$k], $b), ['', ''])],
            )];

        return [$section($d['money'], 'money_due'), $section($d['gold'], 'gold_due_fine_g')];
    }
}
