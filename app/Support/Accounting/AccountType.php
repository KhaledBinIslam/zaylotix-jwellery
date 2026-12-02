<?php

namespace App\Support\Accounting;

/**
 * The five classical account types and the side each one normally carries.
 *
 *   asset, expense              -> DEBIT-normal   (a debit / "in" increases them)
 *   liability, equity, income   -> CREDIT-normal  (a credit / "out" increases them)
 *
 * The same orientation is used for gold-unit accounts, with In playing the
 * part of Debit and Out the part of Credit.
 */
enum AccountType: string
{
    case Asset = 'asset';
    case Liability = 'liability';
    case Equity = 'equity';
    case Income = 'income';
    case Expense = 'expense';

    public function normalSide(): Side
    {
        return match ($this) {
            self::Asset, self::Expense => Side::Debit,
            self::Liability, self::Equity, self::Income => Side::Credit,
        };
    }

    /** Gold-ledger twin of normalSide(): the direction that increases this kind of account. */
    public function normalDirection(): Direction
    {
        return $this->normalSide() === Side::Debit ? Direction::In : Direction::Out;
    }

    public function isDebitNormal(): bool
    {
        return $this->normalSide() === Side::Debit;
    }

    /** Asset, liability and equity accounts appear on the balance sheet. */
    public function isBalanceSheet(): bool
    {
        return match ($this) {
            self::Asset, self::Liability, self::Equity => true,
            self::Income, self::Expense => false,
        };
    }

    /** Income and expense accounts appear on the income statement. */
    public function isProfitAndLoss(): bool
    {
        return ! $this->isBalanceSheet();
    }
}
