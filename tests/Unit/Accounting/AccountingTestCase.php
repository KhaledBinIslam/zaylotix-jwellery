<?php

namespace Tests\Unit\Accounting;

use App\Support\Accounting\AccountRef;
use App\Support\Accounting\AccountType;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\PartyRef;
use App\Support\Accounting\PostedJournal;
use App\Support\Accounting\Unit;
use App\Support\Math\Decimal;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Shared fixtures. Every number used by the tests is worked out BY HAND in the
 * comments next to it - never copied from what the implementation prints.
 *
 * Gold fixtures (bhori = 11.664 g, 22K = 22/24 pure):
 *   1   bhori = 11.664 g   fine 11.664 x 22/24 = 256.608 / 24 = 10.692 g
 *   2   bhori = 23.328 g   fine 23.328 x 22/24 = 513.216 / 24 = 21.384 g
 *   0.5 bhori =  5.832 g   fine  5.832 x 22/24 = 128.304 / 24 =  5.346 g
 */
abstract class AccountingTestCase extends TestCase
{
    protected const TWO_BHORI = '23.328';

    protected const TWO_BHORI_FINE_22K = '21.384';

    protected const ONE_BHORI = '11.664';

    protected const ONE_BHORI_FINE_22K = '10.692';

    protected const HALF_BHORI = '5.832';

    protected const HALF_BHORI_FINE_22K = '5.346';

    // ---- money accounts (codes follow the default chart)
    protected AccountRef $cash;

    protected AccountRef $bank;

    protected AccountRef $ar;

    protected AccountRef $inventory;

    protected AccountRef $ap;

    protected AccountRef $vat;

    protected AccountRef $advances;

    protected AccountRef $capital;

    protected AccountRef $drawings;

    protected AccountRef $sales;

    protected AccountRef $making;

    protected AccountRef $cogs;

    protected AccountRef $rent;

    protected AccountRef $discounts;

    // ---- gold accounts
    protected AccountRef $goldStock;

    protected AccountRef $oldGold;

    protected AccountRef $custGoldDue;

    protected AccountRef $custGoldDeposit;

    protected AccountRef $karigarGold;

    protected AccountRef $wastage;

    protected function setUp(): void
    {
        parent::setUp();

        $m = Unit::Money;
        $g = Unit::Gold;
        $this->cash = new AccountRef(1, '1010', 'Cash in Hand', AccountType::Asset, $m);
        $this->bank = new AccountRef(2, '1020', 'Bank', AccountType::Asset, $m);
        $this->ar = new AccountRef(3, '1100', 'Accounts Receivable', AccountType::Asset, $m);
        $this->inventory = new AccountRef(4, '1230', 'Inventory Valuation', AccountType::Asset, $m);
        $this->ap = new AccountRef(5, '2010', 'Accounts Payable', AccountType::Liability, $m);
        $this->vat = new AccountRef(6, '2040', 'VAT Payable', AccountType::Liability, $m);
        $this->advances = new AccountRef(14, '2030', 'Customer Advances', AccountType::Liability, $m);
        $this->capital = new AccountRef(7, '3010', 'Capital', AccountType::Equity, $m);
        $this->drawings = new AccountRef(8, '3030', 'Partner Drawings', AccountType::Equity, $m);
        $this->sales = new AccountRef(9, '4010', 'Sales', AccountType::Income, $m);
        $this->making = new AccountRef(10, '4020', 'Making Charge Income', AccountType::Income, $m);
        $this->cogs = new AccountRef(11, '5010', 'Cost of Goods Sold', AccountType::Expense, $m);
        $this->rent = new AccountRef(12, '5100', 'Rent', AccountType::Expense, $m);
        $this->discounts = new AccountRef(13, '5200', 'Discounts Given', AccountType::Expense, $m);

        $this->goldStock = new AccountRef(21, '1200', 'Gold Stock', AccountType::Asset, $g);
        $this->oldGold = new AccountRef(22, '1210', 'Old Gold Stock', AccountType::Asset, $g);
        $this->custGoldDue = new AccountRef(23, '1110', 'Customer Gold Due', AccountType::Asset, $g);
        $this->custGoldDeposit = new AccountRef(24, '2050', 'Customer Gold Deposits', AccountType::Liability, $g);
        $this->karigarGold = new AccountRef(25, '1300', 'Gold with Karigar', AccountType::Asset, $g);
        $this->wastage = new AccountRef(26, '5030', 'Wastage (Gold)', AccountType::Expense, $g);
    }

    // ------------------------------------------------------------------ helpers

    /** An instant on the given Dhaka calendar day. */
    protected function at(string $ymd, string $time = '12:00:00'): DateTimeImmutable
    {
        return new DateTimeImmutable("{$ymd} {$time}", new DateTimeZone('Asia/Dhaka'));
    }

    protected function draft(string $ymd, string $memo = 'test journal'): JournalDraft
    {
        return JournalDraft::on($this->at($ymd), $memo);
    }

    /** Compare against the normalised decimal string ("11250.5", "0", "-0.01"). */
    protected function assertDec(string $expected, Decimal $actual, string $message = ''): void
    {
        $this->assertSame($expected, $actual->toString(), $message);
    }

    /** A plain two-line cash sale: Dr Cash / Cr Sales. */
    protected function cashSale(string $ymd, string $amount, ?int $branch = null): PostedJournal
    {
        $draft = $this->draft($ymd, 'cash sale')->debit($this->cash, $amount)->credit($this->sales, $amount);

        return $draft->withBranch($branch)->finalize();
    }

    /**
     * Lend gold to a customer: In to "Customer gold due" (party), Out of "Gold stock".
     */
    protected function lendGold(string $ymd, string $weight, string $fine, int $customerId = 7, string $purity = '22K', ?int $branch = null): PostedJournal
    {
        return $this->draft($ymd, 'gold lent')
            ->goldIn($this->custGoldDue, $purity, $weight, $fine, PartyRef::customer($customerId))
            ->goldOut($this->goldStock, $purity, $weight, $fine)
            ->withBranch($branch)
            ->finalize();
    }

    /**
     * Customer returns gold: In to "Gold stock", Out of "Customer gold due" (party).
     */
    protected function takeGoldBack(string $ymd, string $weight, string $fine, int $customerId = 7, string $purity = '22K', ?int $branch = null): PostedJournal
    {
        return $this->draft($ymd, 'gold returned')
            ->goldIn($this->goldStock, $purity, $weight, $fine)
            ->goldOut($this->custGoldDue, $purity, $weight, $fine, PartyRef::customer($customerId))
            ->withBranch($branch)
            ->finalize();
    }

    /**
     * A small hand-built set of books (BDT), January 2026, two branches. Ids 1..9.
     *
     *  J1 01-01 b1  Owner invests          Dr Cash 500,000            Cr Capital 500,000 (partner 1)
     *  J2 01-02 b1  Stock bought on credit Dr Inventory 300,000       Cr AP 300,000 (supplier 1)
     *  J3 01-05 b1  Cash sale              Dr Cash 120,000            Cr Sales 100,000, Cr Making 15,000, Cr VAT 5,000
     *  J4 01-05 b1  Cost of that sale      Dr COGS 70,000             Cr Inventory 70,000
     *  J5 01-10 b2  Credit sale, cust 7    Dr AR 60,000 (cust 7), Dr Discounts 2,000      Cr Sales 62,000
     *  J6 01-12 b2  Cost of that sale      Dr COGS 40,000             Cr Inventory 40,000
     *  J7 01-15 b1  Rent paid              Dr Rent 25,000             Cr Cash 25,000
     *  J8 01-20 b2  Cust 7 pays by bank    Dr Bank 35,000             Cr AR 35,000 (cust 7)
     *  J9 01-25 b1  Supplier 1 part-paid   Dr AP 100,000 (supplier 1) Cr Cash 100,000
     *
     * Hand totals over all nine (debit / credit, normal-side balance):
     *   Cash      620,000 / 125,000 -> 495,000      Bank       35,000 /       0 ->  35,000
     *   AR         60,000 /  35,000 ->  25,000      Inventory 300,000 / 110,000 -> 190,000
     *   AP        100,000 / 300,000 -> 200,000      VAT             0 /   5,000 ->   5,000
     *   Capital         0 / 500,000 -> 500,000      Sales           0 / 162,000 -> 162,000
     *   Making          0 /  15,000 ->  15,000      COGS      110,000 /       0 -> 110,000
     *   Rent       25,000 /       0 ->  25,000      Discounts   2,000 /       0 ->   2,000
     *   grand totals: debit 1,252,000 = credit 1,252,000
     *
     * @return list<PostedJournal>
     */
    protected function sampleLedger(): array
    {
        $partner = PartyRef::partner(1);
        $supplier = PartyRef::supplier(1);
        $customer = PartyRef::customer(7);

        return [
            $this->draft('2026-01-01', 'Owner invests')->withBranch(1)
                ->debit($this->cash, '500000.00')->credit($this->capital, '500000.00', $partner)->finalize()->withId(1),
            $this->draft('2026-01-02', 'Stock bought on credit')->withBranch(1)
                ->debit($this->inventory, '300000.00')->credit($this->ap, '300000.00', $supplier)->finalize()->withId(2),
            $this->draft('2026-01-05', 'Cash sale')->withBranch(1)
                ->debit($this->cash, '120000.00')->credit($this->sales, '100000.00')
                ->credit($this->making, '15000.00')->credit($this->vat, '5000.00')->finalize()->withId(3),
            $this->draft('2026-01-05', 'Cost of cash sale')->withBranch(1)
                ->debit($this->cogs, '70000.00')->credit($this->inventory, '70000.00')->finalize()->withId(4),
            $this->draft('2026-01-10', 'Credit sale to customer 7')->withBranch(2)
                ->debit($this->ar, '60000.00', $customer)->debit($this->discounts, '2000.00')
                ->credit($this->sales, '62000.00')->finalize()->withId(5),
            $this->draft('2026-01-12', 'Cost of credit sale')->withBranch(2)
                ->debit($this->cogs, '40000.00')->credit($this->inventory, '40000.00')->finalize()->withId(6),
            $this->draft('2026-01-15', 'Rent paid')->withBranch(1)
                ->debit($this->rent, '25000.00')->credit($this->cash, '25000.00')->finalize()->withId(7),
            $this->draft('2026-01-20', 'Customer 7 pays by bank')->withBranch(2)
                ->debit($this->bank, '35000.00')->credit($this->ar, '35000.00', $customer)->finalize()->withId(8),
            $this->draft('2026-01-25', 'Supplier part payment')->withBranch(1)
                ->debit($this->ap, '100000.00', $supplier)->credit($this->cash, '100000.00')->finalize()->withId(9),
        ];
    }
}
