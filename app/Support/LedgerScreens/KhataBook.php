<?php

namespace App\Support\LedgerScreens;

use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Ledger\LedgerService;
use App\Support\Ledger\LedgerSql;
use App\Support\Math\Decimal;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

/**
 * The daily cash book (khata) of the ACTING branch for one day. Nothing is stored: every figure is derived from the
 * ledger's money lines of the cash account (and, when asked, bank / bKash / Nagad) on journals of THIS branch.
 *
 *   opening  = balance (debit − credit) through the previous day
 *   receipts = debits on the day, payments = credits on the day
 *   closing  = opening + receipts − payments
 *
 * Journals without a branch (e.g. party opening balances) are not branch cash and never appear here.
 */
class KhataBook
{
    public function __construct(private LedgerService $ledger)
    {
    }

    /** @return array{date: string, accounts: list<array>, opening: string, receipts: string, payments: string, closing: string, rows: list<array>} */
    public function day(string $date, bool $withDigital): array
    {
        $branch = Tenancy::id();
        $keys = $withDigital ? [T::CASH_IN_HAND, T::BANK, T::BKASH, T::NAGAD] : [T::CASH_IN_HAND];
        $refs = array_map(fn ($k) => LedgerActions::acc($k), $keys);
        $day = LedgerActions::day($date);
        $before = $this->ledger->trialBalance($day->modify('-1 day'), $branch);
        $during = $this->ledger->periodTrialBalance($day, $day, $branch);

        $tot = ['opening' => Decimal::zero(), 'receipts' => Decimal::zero(), 'payments' => Decimal::zero()];
        $accounts = [];
        foreach ($refs as $i => $ref) {
            $open = $before->balanceOf($ref);
            $row = $during->row($ref);
            $rec = $row ? $row->debit : Decimal::zero();
            $pay = $row ? $row->credit : Decimal::zero();
            $accounts[] = [
                'key' => $keys[$i], 'name' => $ref->name, 'opening' => $open->toScale(2), 'receipts' => $rec->toScale(2),
                'payments' => $pay->toScale(2), 'closing' => $open->add($rec)->sub($pay)->toScale(2),
            ];
            $tot['opening'] = $tot['opening']->add($open);
            $tot['receipts'] = $tot['receipts']->add($rec);
            $tot['payments'] = $tot['payments']->add($pay);
        }

        $ids = array_map(fn ($r) => (int) $r->id, $refs);
        $byId = array_combine($ids, $keys);
        $lines = DB::table('journal_money_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.shop_id', Tenancy::shop()->businessRootId())->where('j.branch_id', $branch)
            ->where('j.accounting_date', $day->format('Y-m-d'))->whereIn('l.account_id', $ids)
            ->orderBy('j.number')->orderBy('l.id')
            ->select('j.id as journal_id', 'j.number', 'j.memo', 'j.source_type', 'j.source_id', 'l.account_id', 'l.side', 'l.memo as line_memo')
            ->selectRaw(LedgerSql::value('l.amount', LedgerSql::MONEY_SCALE).' as amt')->get();

        $rows = [];
        foreach ($lines as $l) {
            $amt = LedgerSql::decimal($l->amt, LedgerSql::MONEY_SCALE)->toScale(2);
            $rows[] = [
                'journal_id' => (int) $l->journal_id, 'number' => (int) $l->number, 'memo' => $l->line_memo ? $l->memo.' — '.$l->line_memo : $l->memo,
                'source_type' => $l->source_type, 'source_id' => $l->source_id, 'account' => $byId[(int) $l->account_id],
                'receipt' => $l->side === 'D' ? $amt : null, 'payment' => $l->side === 'C' ? $amt : null,
            ];
        }

        return [
            'date' => $date, 'accounts' => $accounts,
            'opening' => $tot['opening']->toScale(2), 'receipts' => $tot['receipts']->toScale(2), 'payments' => $tot['payments']->toScale(2),
            'closing' => $tot['opening']->add($tot['receipts'])->sub($tot['payments'])->toScale(2),
            'rows' => $rows,
        ];
    }
}
