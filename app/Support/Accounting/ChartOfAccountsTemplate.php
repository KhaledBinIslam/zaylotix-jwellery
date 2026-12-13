<?php

namespace App\Support\Accounting;

use InvalidArgumentException;

/**
 * The default chart of accounts for a Bangladeshi jewellery shop, as PLAIN DATA
 * (no database): the seeder of the persistence step turns each entry into an
 * account row. Every shop may rename, add or deactivate accounts later; the
 * `system_key` is what code uses to find "the cash account" regardless.
 *
 * Each entry:
 *   code        unique 4-digit string; the first digit is the group
 *               (1 assets, 2 liabilities, 3 equity, 4 income, 5 expenses, 9 memo)
 *   system_key  unique snake_case identifier, also exposed as a class constant
 *   name        = name_en (convenience for an `accounts.name` column)
 *   name_en / name_bn   English and Bangla names
 *   type        asset | liability | equity | income | expense
 *   unit        money | gold  (the two PARALLEL ledgers - see Unit)
 *   party_type  the kind of party lines on this account are normally tagged with
 *               (customer, supplier, karigar, employee, partner), or null
 *   memo        true for off-balance MEMO accounts
 *
 * MEMO accounts (codes 9xxx): the shop does not own the gold that customers
 * pledge against a mortgage loan, so it is tracked in a self-balancing pair of
 * gold accounts - pledging posts In to "Pledged items held" and Out of "Pledged
 * items - return obligation", redemption posts the opposite. Being gold-unit
 * accounts they never reach the money trial balance or the balance sheet, so
 * they are off-balance by construction.
 *
 * Gold-unit accounts use the same orientation as money accounts (asset/expense:
 * "In" is the normal direction, liability/equity/income: "Out"), see GoldBalance.
 *
 * Gain/loss accounts are single accounts holding the NET: "Old gold gain/(loss)"
 * is income (negative balance = net loss), "Wastage loss/(gain)" and "Rounding
 * off" are expenses (negative balance = net gain). An accountant may prefer
 * separate gain and loss accounts - that is a naming/policy choice, not a code change.
 */
final class ChartOfAccountsTemplate
{
    // --- money assets
    public const CASH_IN_HAND = 'cash_in_hand';

    public const BANK = 'bank';

    public const BKASH = 'bkash';

    public const NAGAD = 'nagad';

    public const ACCOUNTS_RECEIVABLE = 'accounts_receivable';

    public const INVENTORY_VALUATION = 'inventory_valuation';

    /** Ornaments (imitation / fashion jewellery sold by the piece): their stock at cost. docs/jewellery/15_ORNAMENTS.md */
    public const ORNAMENT_INVENTORY = 'ornament_inventory';

    public const MORTGAGE_LOANS_RECEIVABLE = 'mortgage_loans_receivable';

    public const MORTGAGE_INTEREST_RECEIVABLE = 'mortgage_interest_receivable';

    // --- gold assets
    public const CUSTOMER_GOLD_DUE = 'customer_gold_due';

    public const GOLD_STOCK = 'gold_stock';

    public const OLD_GOLD_STOCK = 'old_gold_stock';

    public const FINISHED_JEWELLERY_GOLD = 'finished_jewellery_gold';

    public const KARIGAR_GOLD = 'karigar_gold';

    public const GOLD_IN_TRANSIT = 'gold_in_transit';

    // --- liabilities
    public const ACCOUNTS_PAYABLE = 'accounts_payable';

    public const KARIGAR_PAYABLE = 'karigar_payable';

    public const CUSTOMER_ADVANCES = 'customer_advances';

    public const VAT_PAYABLE = 'vat_payable';

    public const CUSTOMER_GOLD_DEPOSITS = 'customer_gold_deposits';

    public const SUPPLIER_GOLD_PAYABLE = 'supplier_gold_payable';

    // --- equity
    public const CAPITAL = 'capital';

    public const RETAINED_EARNINGS = 'retained_earnings';

    public const PARTNER_DRAWINGS = 'partner_drawings';

    public const OPENING_BALANCE_EQUITY = 'opening_balance_equity';

    public const GOLD_CAPITAL = 'gold_capital';

    // --- income
    public const SALES_GOLD_JEWELLERY = 'sales_gold_jewellery';

    public const SALES_ORNAMENTS = 'sales_ornaments';

    public const MAKING_CHARGE_INCOME = 'making_charge_income';

    public const MORTGAGE_INTEREST_INCOME = 'mortgage_interest_income';

    public const OLD_GOLD_GAIN_LOSS = 'old_gold_gain_loss';

    public const GOLD_GAIN_LOSS = 'gold_gain_loss';

    public const GOLD_PURCHASED = 'gold_purchased';

    public const OTHER_INCOME = 'other_income';

    // --- expenses
    public const COST_OF_GOODS_SOLD = 'cost_of_goods_sold';

    public const WASTAGE_GAIN_LOSS = 'wastage_gain_loss';

    public const WASTAGE_GOLD = 'wastage_gold';

    public const GOLD_SOLD = 'gold_sold';

    public const RENT_EXPENSE = 'rent_expense';

    public const SALARY_EXPENSE = 'salary_expense';

    public const UTILITIES_EXPENSE = 'utilities_expense';

    public const OTHER_EXPENSE = 'other_expense';

    public const DISCOUNTS_GIVEN = 'discounts_given';

    public const ROUNDING = 'rounding';

    // --- memo (off-balance, gold)
    public const PLEDGED_ITEMS_HELD = 'pledged_items_held';

    public const PLEDGED_ITEMS_OBLIGATION = 'pledged_items_obligation';

    /**
     * @return list<array{code: string, name: string, name_en: string, name_bn: string, type: string, unit: string, system_key: string, party_type: ?string, memo: bool}>
     */
    public static function accounts(): array
    {
        $accounts = [];
        foreach (self::definitions() as [$code, $key, $type, $unit, $en, $bn, $party, $memo]) {
            $accounts[] = [
                'code' => $code,
                'name' => $en,
                'name_en' => $en,
                'name_bn' => $bn,
                'type' => $type->value,
                'unit' => $unit->value,
                'system_key' => $key,
                'party_type' => $party?->value,
                'memo' => $memo,
            ];
        }

        return $accounts;
    }

    /** One entry by its system key. @throws InvalidArgumentException for an unknown key */
    public static function account(string $systemKey): array
    {
        foreach (self::accounts() as $account) {
            if ($account['system_key'] === $systemKey) {
                return $account;
            }
        }

        throw new InvalidArgumentException("Unknown system account key '{$systemKey}'.");
    }

    /**
     * The template as AccountRef objects keyed by system key - handy for dry runs and tests.
     * The ref id is the account CODE; real ids come from the accounts table.
     *
     * @return array<string, AccountRef>
     */
    public static function accountRefs(): array
    {
        $refs = [];
        foreach (self::definitions() as [$code, $key, $type, $unit, $en]) {
            $refs[$key] = new AccountRef($code, $code, $en, $type, $unit);
        }

        return $refs;
    }

    /**
     * @return list<array{0: string, 1: string, 2: AccountType, 3: Unit, 4: string, 5: string, 6: ?PartyType, 7: bool}>
     */
    private static function definitions(): array
    {
        $A = AccountType::Asset;
        $L = AccountType::Liability;
        $E = AccountType::Equity;
        $I = AccountType::Income;
        $X = AccountType::Expense;
        $M = Unit::Money;
        $G = Unit::Gold;

        return [
            // ---------------------------------------------------------------- 1xxx assets
            ['1010', self::CASH_IN_HAND, $A, $M, 'Cash in Hand', 'হাতে নগদ', null, false],
            ['1020', self::BANK, $A, $M, 'Bank Accounts', 'ব্যাংক হিসাব', null, false],
            ['1030', self::BKASH, $A, $M, 'Mobile Banking - bKash', 'মোবাইল ব্যাংকিং - বিকাশ', null, false],
            ['1040', self::NAGAD, $A, $M, 'Mobile Banking - Nagad', 'মোবাইল ব্যাংকিং - নগদ', null, false],
            ['1100', self::ACCOUNTS_RECEIVABLE, $A, $M, 'Accounts Receivable - Customers', 'বাকি পাওনা (গ্রাহক)', PartyType::Customer, false],
            ['1110', self::CUSTOMER_GOLD_DUE, $A, $G, 'Customer Gold Due (Receivable)', 'স্বর্ণের পাওনা (গ্রাহক)', PartyType::Customer, false],
            ['1200', self::GOLD_STOCK, $A, $G, 'Gold Stock (Pure and Bullion)', 'স্বর্ণ মজুদ', null, false],
            ['1210', self::OLD_GOLD_STOCK, $A, $G, 'Old Gold Stock', 'পুরাতন স্বর্ণ মজুদ', null, false],
            ['1220', self::FINISHED_JEWELLERY_GOLD, $A, $G, 'Finished Jewellery Stock (Gold Content)', 'তৈরি গহনা মজুদ (স্বর্ণের পরিমাণ)', null, false],
            ['1230', self::INVENTORY_VALUATION, $A, $M, 'Jewellery Inventory Valuation', 'গহনা মজুদের মূল্য', null, false],
            ['1235', self::ORNAMENT_INVENTORY, $A, $M, 'Ornament Inventory (at cost)', 'অর্নামেন্টস মজুদের মূল্য', null, false],
            ['1240', self::GOLD_IN_TRANSIT, $A, $G, 'Gold in Transit between branches', 'শাখার মধ্যে স্থানান্তরিত স্বর্ণ', null, false],
            ['1300', self::KARIGAR_GOLD, $A, $G, 'Gold with Karigar', 'কারিগরের কাছে স্বর্ণ', PartyType::Karigar, false],
            ['1400', self::MORTGAGE_LOANS_RECEIVABLE, $A, $M, 'Mortgage Loans Receivable (Principal)', 'বন্ধকী ঋণ পাওনা (আসল)', PartyType::Customer, false],
            ['1410', self::MORTGAGE_INTEREST_RECEIVABLE, $A, $M, 'Mortgage Interest Receivable', 'বন্ধকী সুদ পাওনা', PartyType::Customer, false],

            // ---------------------------------------------------------------- 2xxx liabilities
            ['2010', self::ACCOUNTS_PAYABLE, $L, $M, 'Accounts Payable - Suppliers', 'বাকি দেনা (সরবরাহকারী)', PartyType::Supplier, false],
            ['2020', self::KARIGAR_PAYABLE, $L, $M, 'Karigar Payable (Wages)', 'কারিগর দেনা (মজুরি)', PartyType::Karigar, false],
            ['2030', self::CUSTOMER_ADVANCES, $L, $M, 'Customer Advances and Deposits', 'গ্রাহকের অগ্রিম ও জমা', PartyType::Customer, false],
            ['2040', self::VAT_PAYABLE, $L, $M, 'VAT Payable', 'ভ্যাট দেনা', null, false],
            ['2050', self::CUSTOMER_GOLD_DEPOSITS, $L, $G, 'Customer Gold Deposits (Payable)', 'স্বর্ণের দেনা (গ্রাহক)', PartyType::Customer, false],
            ['2060', self::SUPPLIER_GOLD_PAYABLE, $L, $G, 'Supplier Gold Payable', 'স্বর্ণের দেনা (সরবরাহকারী)', PartyType::Supplier, false],

            // ---------------------------------------------------------------- 3xxx equity
            ['3010', self::CAPITAL, $E, $M, 'Capital', 'মূলধন', PartyType::Partner, false],
            ['3020', self::RETAINED_EARNINGS, $E, $M, 'Retained Earnings', 'সঞ্চিত মুনাফা', null, false],
            ['3030', self::PARTNER_DRAWINGS, $E, $M, 'Partner Drawings', 'অংশীদারের উত্তোলন', PartyType::Partner, false],
            ['3040', self::OPENING_BALANCE_EQUITY, $E, $M, 'Opening Balance Equity', 'প্রারম্ভিক জের (ইক্যুইটি)', null, false],
            ['3050', self::GOLD_CAPITAL, $E, $G, 'Gold Capital and Opening Gold', 'স্বর্ণ মূলধন ও প্রারম্ভিক স্বর্ণ', PartyType::Partner, false],

            // ---------------------------------------------------------------- 4xxx income
            ['4010', self::SALES_GOLD_JEWELLERY, $I, $M, 'Sales - Gold Jewellery', 'বিক্রয় - স্বর্ণালংকার', null, false],
            ['4015', self::SALES_ORNAMENTS, $I, $M, 'Sales - Ornaments', 'বিক্রয় - অর্নামেন্টস', null, false],
            ['4020', self::MAKING_CHARGE_INCOME, $I, $M, 'Making Charge Income', 'মজুরি আয় (মেকিং চার্জ)', null, false],
            ['4030', self::MORTGAGE_INTEREST_INCOME, $I, $M, 'Mortgage Interest Income', 'বন্ধকী সুদ আয়', null, false],
            ['4040', self::OLD_GOLD_GAIN_LOSS, $I, $M, 'Old Gold Gain/(Loss)', 'পুরাতন স্বর্ণে লাভ/(ক্ষতি)', null, false],
            ['4050', self::GOLD_GAIN_LOSS, $I, $G, 'Gold Gain/(Loss) - Fine Gold', 'স্বর্ণের লাভ/(ক্ষতি) - বিশুদ্ধ ওজন', null, false],
            ['4060', self::GOLD_PURCHASED, $I, $G, 'Fine Gold Acquired (Purchases)', 'ক্রয়কৃত বিশুদ্ধ স্বর্ণ', null, false],
            ['4070', self::OTHER_INCOME, $I, $M, 'Other Income', 'অন্যান্য আয়', null, false],

            // ---------------------------------------------------------------- 5xxx expenses
            ['5010', self::COST_OF_GOODS_SOLD, $X, $M, 'Cost of Goods Sold', 'বিক্রিত পণ্যের ব্যয়', null, false],
            ['5020', self::WASTAGE_GAIN_LOSS, $X, $M, 'Wastage Loss/(Gain)', 'ক্ষয় (ওয়েস্টেজ) ক্ষতি/(লাভ)', null, false],
            ['5030', self::WASTAGE_GOLD, $X, $G, 'Wastage - Fine Gold', 'ক্ষয় (ওয়েস্টেজ) - বিশুদ্ধ স্বর্ণ', null, false],
            ['5040', self::GOLD_SOLD, $X, $G, 'Fine Gold Sold (out of stock)', 'বিক্রিত বিশুদ্ধ স্বর্ণ', null, false],
            ['5100', self::RENT_EXPENSE, $X, $M, 'Rent', 'ভাড়া', null, false],
            ['5110', self::SALARY_EXPENSE, $X, $M, 'Salaries and Wages', 'বেতন ও মজুরি', PartyType::Employee, false],
            ['5120', self::UTILITIES_EXPENSE, $X, $M, 'Utilities', 'ইউটিলিটি বিল', null, false],
            ['5190', self::OTHER_EXPENSE, $X, $M, 'Other Expenses', 'অন্যান্য ব্যয়', null, false],
            ['5200', self::DISCOUNTS_GIVEN, $X, $M, 'Discounts Given', 'প্রদত্ত ছাড়', null, false],
            ['5900', self::ROUNDING, $X, $M, 'Rounding Off', 'রাউন্ডিং সমন্বয়', null, false],

            // ---------------------------------------------------------------- 9xxx memo (off-balance, gold)
            ['9010', self::PLEDGED_ITEMS_HELD, $A, $G, 'Pledged Items Held (Memo)', 'বন্ধকী গহনা জমা (মেমো)', PartyType::Customer, true],
            ['9020', self::PLEDGED_ITEMS_OBLIGATION, $L, $G, 'Pledged Items - Return Obligation (Memo)', 'বন্ধকী গহনা ফেরত দায় (মেমো)', PartyType::Customer, true],
        ];
    }
}
