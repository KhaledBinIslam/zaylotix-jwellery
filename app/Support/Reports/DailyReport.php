<?php

namespace App\Support\Reports;

use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Ledger\LedgerService;
use App\Support\LedgerScreens\LedgerActions;
use App\Support\Math\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * One day (`to`) of the branches in scope: sales, how the sales were paid, cash / bank / bKash / Nagad movement with the
 * closing balances, expenses and old gold. Money movement and balances come from the LEDGER (journals of the branch, or
 * of the whole business when no branch is chosen); sales and old gold from their own documents.
 * Definitions: docs/jewellery/09_REPORTS.md §6.
 */
final class DailyReport
{
    public const CASH_ACCOUNTS = ['cash' => T::CASH_IN_HAND, 'bank' => T::BANK, 'bkash' => T::BKASH, 'nagad' => T::NAGAD];

    public static function build(ReportScope $s): array
    {
        $day = $s->to;
        $date = LedgerActions::day($day);
        $ledger = new LedgerService;

        $inv = DB::table('invoices as i')->where('i.business_id', $s->rootId)->whereIn('i.shop_id', $s->shopIds)->where('i.issue_date', $day)->where('i.status', 'posted');
        $sales = (clone $inv)->selectRaw('COUNT(*) as n')->selectRaw(Exact::sum('i.grand_total', Exact::M, 'grand'))->selectRaw(Exact::sum('i.tax_total', Exact::M, 'tax'))
            ->selectRaw(Exact::sum('i.discount_total', Exact::M, 'discount'))->selectRaw(Exact::sum('i.paid_total', Exact::M, 'paid'))->selectRaw(Exact::sum('i.due_total', Exact::M, 'due'))->first();
        $receipts = DB::table('invoice_payments as p')->joinSub((clone $inv)->select('i.id'), 'pi', 'pi.id', '=', 'p.invoice_id')
            ->selectRaw('p.method as k, COUNT(*) as n')->selectRaw(Exact::sum('p.amount', Exact::M, 'amount'))->groupBy('p.method')->orderBy('p.method')->get()
            ->map(fn ($r) => ['method' => (string) $r->k, 'count' => (int) $r->n, 'amount' => Exact::str($r->amount, Exact::M)])->all();
        $cancelledCount = DB::table('invoices')->where('business_id', $s->rootId)->whereIn('shop_id', $s->shopIds)->where('issue_date', $day)->where('status', 'cancelled')->count();

        $before = $ledger->trialBalance($date->modify('-1 day'), $s->branchId);
        $during = $ledger->periodTrialBalance($date, $date, $s->branchId);
        $accounts = [];
        $ids = [];
        foreach (self::CASH_ACCOUNTS as $key => $sys) {
            $ref = LedgerActions::acc($sys);
            $ids[(int) $ref->id] = $key;
            $open = $before->balanceOf($ref);
            $row = $during->row($ref);
            $in = $row ? $row->debit : Decimal::zero();
            $out = $row ? $row->credit : Decimal::zero();
            $accounts[] = ['key' => $key, 'code' => $ref->code, 'name' => $ref->name, 'opening' => $open->toScale(2), 'receipts' => $in->toScale(2),
                'payments' => $out->toScale(2), 'closing' => $open->add($in)->sub($out)->toScale(2)];
        }

        $expenses = [];
        $expenseTotal = Decimal::zero();
        foreach (LedgerActions::EXPENSES as $key => $sys) {
            $ref = LedgerActions::acc($sys);
            $row = $during->row($ref);
            if ($row === null) {
                continue;
            }
            $amount = $row->debit->sub($row->credit);
            $expenseTotal = $expenseTotal->add($amount);
            $expenses[] = ['key' => $key, 'code' => $ref->code, 'name' => $ref->name, 'amount' => $amount->toScale(2)];
        }

        $og = DB::table('old_gold_transactions as t')->where('t.business_id', $s->rootId)->whereIn('t.shop_id', $s->shopIds)->where('t.txn_date', $day)->where('t.status', 'posted');
        $oldGold = (clone $og)->selectRaw('COUNT(*) as n')->selectRaw(Exact::sum('t.total_value', Exact::M, 'total'))->selectRaw(Exact::sum('t.paid_total', Exact::M, 'paid'))->first();
        $oldGoldFine = DB::table('old_gold_lines as l')->joinSub((clone $og)->select('t.id'), 'pt', 'pt.id', '=', 'l.old_gold_transaction_id')
            ->selectRaw(Exact::sum('l.fine_weight', Exact::G, 'fine'))->value('fine');

        $journals = DB::table('journal_money_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.shop_id', $s->rootId)->where('j.accounting_date', $day)->whereIn('l.account_id', array_keys($ids))
            ->when($s->branchId !== null, fn ($q) => $q->where('j.branch_id', $s->branchId))
            ->orderBy('j.number')->orderBy('l.id')
            ->select('j.id as journal_id', 'j.number', 'j.memo', 'j.source_type', 'j.source_id', 'l.account_id', 'l.side')
            ->selectRaw(Exact::val('l.amount', Exact::M, 'amt'))->get()
            ->map(fn ($l) => ['journal_id' => (int) $l->journal_id, 'number' => (int) $l->number, 'memo' => (string) $l->memo, 'source_type' => $l->source_type,
                'account' => $ids[(int) $l->account_id], 'receipt' => $l->side === 'D' ? Exact::str($l->amt, Exact::M) : null,
                'payment' => $l->side === 'C' ? Exact::str($l->amt, Exact::M) : null])->all();

        return [
            'date' => $day,
            'sales' => ['count' => (int) $sales->n, 'grand_total' => Exact::str($sales->grand, Exact::M), 'tax_total' => Exact::str($sales->tax, Exact::M),
                'discount_total' => Exact::str($sales->discount, Exact::M), 'paid_total' => Exact::str($sales->paid, Exact::M), 'due_total' => Exact::str($sales->due, Exact::M),
                'cancelled_count' => $cancelledCount],
            'receipts_by_method' => $receipts,
            'accounts' => $accounts,
            'expenses' => $expenses,
            'expense_total' => $expenseTotal->toScale(2),
            'old_gold' => ['count' => (int) $oldGold->n, 'total_value' => Exact::str($oldGold->total, Exact::M), 'paid_total' => Exact::str($oldGold->paid, Exact::M),
                'fine_weight' => Exact::str($oldGoldFine, Exact::G)],
            'closing_cash' => $accounts[0]['closing'],
            'journals' => $journals,
        ];
    }

    public static function csv(array $d): array
    {
        $s = $d['sales'];
        $o = $d['old_gold'];

        return [
            ['sales_'.$d['date'], ['invoices', 'grand_total', 'vat', 'discount', 'paid', 'due', 'cancelled_invoices'],
                [[$s['count'], $s['grand_total'], $s['tax_total'], $s['discount_total'], $s['paid_total'], $s['due_total'], $s['cancelled_count']]]],
            ['sales_receipts_by_method', ['method', 'payments', 'amount'], array_map(fn ($r) => [$r['method'], $r['count'], $r['amount']], $d['receipts_by_method'])],
            ['cash_and_bank', ['account', 'code', 'opening', 'receipts', 'payments', 'closing'], array_map(fn ($r) => [$r['key'], $r['code'], $r['opening'], $r['receipts'], $r['payments'], $r['closing']], $d['accounts'])],
            ['expenses', ['expense', 'code', 'amount'], array_merge(array_map(fn ($r) => [$r['key'], $r['code'], $r['amount']], $d['expenses']), [['total', '', $d['expense_total']]])],
            ['old_gold', ['transactions', 'total_value', 'paid', 'fine_g'], [[$o['count'], $o['total_value'], $o['paid_total'], $o['fine_weight']]]],
            ['closing_cash', ['closing_cash'], [[$d['closing_cash']]]],
            ['cash_journal_lines', ['journal_id', 'number', 'memo', 'account', 'receipt', 'payment'], array_map(fn ($r) => [$r['journal_id'], $r['number'], $r['memo'], $r['account'], $r['receipt'], $r['payment']], $d['journals'])],
        ];
    }
}
