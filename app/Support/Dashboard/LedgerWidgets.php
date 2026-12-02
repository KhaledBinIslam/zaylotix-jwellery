<?php

namespace App\Support\Dashboard;

use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Ledger\LedgerService;
use App\Support\LedgerScreens\LedgerActions;
use DateTimeImmutable;

/**
 * The books' contribution to the owner's home page: cash in hand, what customers owe, and today's sales — each read
 * from the ledger as an exact string. Returns no tiles at all while the ledger is empty (never a row of zeros).
 */
class LedgerWidgets
{
    public function permission(): ?string
    {
        return 'accounts.view';
    }

    /** @return list<array<string, mixed>> */
    public function widgets(): array
    {
        $ledger = new LedgerService;
        $today = LedgerActions::day(LedgerActions::today());
        $tb = $ledger->trialBalance($today);
        if ($tb->rows === []) {
            return [];
        }

        $cash = $tb->balanceOf(LedgerActions::acc(T::CASH_IN_HAND))->toScale(2);
        $due = $tb->balanceOf(LedgerActions::acc(T::ACCOUNTS_RECEIVABLE))->toScale(2);
        $is = $ledger->incomeStatement($today, $today);
        $sales = '0.00';
        foreach ($is->incomeLines as $l) {
            if ($l->account->code === LedgerActions::acc(T::SALES_GOLD_JEWELLERY)->code) {
                $sales = $l->amount->toScale(2);
            }
        }

        return [
            ['key' => 'ledger.sales_today', 'label_bn' => 'আজকের বিক্রি', 'label_en' => 'Sales today', 'value' => $sales, 'format' => 'money', 'trend' => null],
            ['key' => 'ledger.cash', 'label_bn' => 'হাতে নগদ', 'label_en' => 'Cash in hand', 'value' => $cash, 'format' => 'money', 'trend' => null],
            ['key' => 'ledger.due', 'label_bn' => 'গ্রাহকের বাকি', 'label_en' => 'Customer dues', 'value' => $due, 'format' => 'money', 'trend' => null],
        ];
    }
}
