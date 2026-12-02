<?php

namespace Tests\Unit\Accounting;

use App\Support\Accounting\AccountType;
use App\Support\Accounting\BalanceSheet;
use App\Support\Accounting\ChartOfAccountsTemplate as Chart;
use App\Support\Accounting\GoldBalances;
use App\Support\Accounting\IncomeStatement;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\PartyRef;
use App\Support\Accounting\PartyType;
use App\Support\Accounting\TrialBalance;
use App\Support\Accounting\Unit;
use App\Support\Math\Decimal;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

class ChartOfAccountsTemplateTest extends AccountingTestCase
{
    public function test_account_codes_and_system_keys_are_unique(): void
    {
        $accounts = Chart::accounts();
        $this->assertCount(44, $accounts, '14 assets + 6 liabilities + 5 equity + 7 income + 10 expenses + 2 memo');

        $codes = array_column($accounts, 'code');
        $keys = array_column($accounts, 'system_key');
        $this->assertSame($codes, array_values(array_unique($codes)), 'duplicate account code');
        $this->assertSame($keys, array_values(array_unique($keys)), 'duplicate system key');

        foreach ($accounts as $account) {
            $this->assertMatchesRegularExpression('/^[1-9]\d{3}$/', $account['code'], 'code is 4 digits');
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $account['system_key']);
        }
    }

    public function test_every_entry_is_complete_and_uses_valid_types_and_units(): void
    {
        $types = array_map(fn (AccountType $t) => $t->value, AccountType::cases());
        $units = array_map(fn (Unit $u) => $u->value, Unit::cases());
        $parties = array_map(fn (PartyType $p) => $p->value, PartyType::cases());

        foreach (Chart::accounts() as $a) {
            $this->assertSame(['code', 'name', 'name_en', 'name_bn', 'type', 'unit', 'system_key', 'party_type', 'memo'], array_keys($a));
            $this->assertNotSame('', trim($a['name_en']), $a['code']);
            $this->assertNotSame('', trim($a['name_bn']), $a['code']);
            $this->assertSame($a['name_en'], $a['name'], 'name defaults to the English name');
            $this->assertContains($a['type'], $types, $a['code']);
            $this->assertContains($a['unit'], $units, $a['code']);
            $this->assertTrue($a['party_type'] === null || in_array($a['party_type'], $parties, true), $a['code']);
            $this->assertIsBool($a['memo']);
        }
    }

    public function test_the_template_is_plain_data_and_stable(): void
    {
        $this->assertSame(Chart::accounts(), Chart::accounts());

        foreach (Chart::accounts() as $account) {
            foreach ($account as $field => $value) {
                $this->assertTrue($value === null || is_scalar($value), "{$account['code']}.{$field} must be a plain value");
            }
        }
    }

    public function test_every_bangla_name_is_written_in_bangla_script(): void
    {
        foreach (Chart::accounts() as $a) {
            $this->assertMatchesRegularExpression('/\p{Bengali}/u', $a['name_bn'], "{$a['code']} {$a['name_en']} has no Bangla letters: {$a['name_bn']}");
            $this->assertNotSame($a['name_en'], $a['name_bn']);
        }
    }

    public function test_the_key_bangla_terms_are_the_ones_shops_actually_use(): void
    {
        $bn = fn (string $key): string => Chart::account($key)['name_bn'];

        $this->assertStringContainsString('নগদ', $bn(Chart::CASH_IN_HAND));
        $this->assertStringContainsString('ব্যাংক', $bn(Chart::BANK));
        $this->assertStringContainsString('বিকাশ', $bn(Chart::BKASH));
        $this->assertStringContainsString('বাকি পাওনা', $bn(Chart::ACCOUNTS_RECEIVABLE));
        $this->assertStringContainsString('বাকি দেনা', $bn(Chart::ACCOUNTS_PAYABLE));
        $this->assertStringContainsString('স্বর্ণের পাওনা', $bn(Chart::CUSTOMER_GOLD_DUE), 'gold receivable');
        $this->assertStringContainsString('স্বর্ণের দেনা', $bn(Chart::CUSTOMER_GOLD_DEPOSITS), 'gold payable');
        $this->assertStringContainsString('বন্ধক', $bn(Chart::MORTGAGE_LOANS_RECEIVABLE));
        $this->assertStringContainsString('বন্ধক', $bn(Chart::MORTGAGE_INTEREST_INCOME));
        $this->assertStringContainsString('বন্ধক', $bn(Chart::PLEDGED_ITEMS_HELD));
        $this->assertStringContainsString('ভ্যাট', $bn(Chart::VAT_PAYABLE));
        $this->assertStringContainsString('মূলধন', $bn(Chart::CAPITAL));
        $this->assertStringContainsString('ক্ষয়', $bn(Chart::WASTAGE_GOLD), 'wastage (ksoy)');
        $this->assertStringContainsString('কারিগর', $bn(Chart::KARIGAR_GOLD));
    }

    /** key => [type, unit]: the accounts the brief asks for, with the nature each must have. */
    public static function requiredAccounts(): array
    {
        return [
            'cash in hand' => [Chart::CASH_IN_HAND, 'asset', 'money'],
            'bank' => [Chart::BANK, 'asset', 'money'],
            'bKash' => [Chart::BKASH, 'asset', 'money'],
            'Nagad' => [Chart::NAGAD, 'asset', 'money'],
            'customer receivable (money)' => [Chart::ACCOUNTS_RECEIVABLE, 'asset', 'money'],
            'customer gold due (gold receivable)' => [Chart::CUSTOMER_GOLD_DUE, 'asset', 'gold'],
            'gold stock' => [Chart::GOLD_STOCK, 'asset', 'gold'],
            'old gold stock' => [Chart::OLD_GOLD_STOCK, 'asset', 'gold'],
            'finished jewellery (gold)' => [Chart::FINISHED_JEWELLERY_GOLD, 'asset', 'gold'],
            'inventory valuation (money)' => [Chart::INVENTORY_VALUATION, 'asset', 'money'],
            'gold with karigar' => [Chart::KARIGAR_GOLD, 'asset', 'gold'],
            'mortgage principal receivable' => [Chart::MORTGAGE_LOANS_RECEIVABLE, 'asset', 'money'],
            'mortgage interest receivable' => [Chart::MORTGAGE_INTEREST_RECEIVABLE, 'asset', 'money'],
            'accounts payable' => [Chart::ACCOUNTS_PAYABLE, 'liability', 'money'],
            'karigar payable (money)' => [Chart::KARIGAR_PAYABLE, 'liability', 'money'],
            'customer advances' => [Chart::CUSTOMER_ADVANCES, 'liability', 'money'],
            'VAT payable' => [Chart::VAT_PAYABLE, 'liability', 'money'],
            'gold payable to customers' => [Chart::CUSTOMER_GOLD_DEPOSITS, 'liability', 'gold'],
            'capital' => [Chart::CAPITAL, 'equity', 'money'],
            'retained earnings' => [Chart::RETAINED_EARNINGS, 'equity', 'money'],
            'sales (gold jewellery)' => [Chart::SALES_GOLD_JEWELLERY, 'income', 'money'],
            'making charge income' => [Chart::MAKING_CHARGE_INCOME, 'income', 'money'],
            'mortgage interest income' => [Chart::MORTGAGE_INTEREST_INCOME, 'income', 'money'],
            'old gold gain/loss' => [Chart::OLD_GOLD_GAIN_LOSS, 'income', 'money'],
            'wastage gain/loss' => [Chart::WASTAGE_GAIN_LOSS, 'expense', 'money'],
            'cost of goods sold' => [Chart::COST_OF_GOODS_SOLD, 'expense', 'money'],
            'rent' => [Chart::RENT_EXPENSE, 'expense', 'money'],
            'salary' => [Chart::SALARY_EXPENSE, 'expense', 'money'],
            'utilities' => [Chart::UTILITIES_EXPENSE, 'expense', 'money'],
            'other expenses' => [Chart::OTHER_EXPENSE, 'expense', 'money'],
            'discounts given' => [Chart::DISCOUNTS_GIVEN, 'expense', 'money'],
            'rounding' => [Chart::ROUNDING, 'expense', 'money'],
            'pledged items memo (gold)' => [Chart::PLEDGED_ITEMS_HELD, 'asset', 'gold'],
        ];
    }

    #[DataProvider('requiredAccounts')]
    public function test_each_required_account_exists_with_the_right_type_and_unit(string $key, string $type, string $unit): void
    {
        $account = Chart::account($key);

        $this->assertSame($type, $account['type']);
        $this->assertSame($unit, $account['unit']);
        $this->assertSame($key, $account['system_key']);
    }

    public function test_the_off_balance_memo_accounts_are_a_self_balancing_gold_pair(): void
    {
        $memo = array_values(array_filter(Chart::accounts(), fn (array $a) => $a['memo']));

        $this->assertCount(2, $memo);
        $this->assertSame(['pledged_items_held', 'pledged_items_obligation'], array_column($memo, 'system_key'));
        $this->assertSame(['gold', 'gold'], array_column($memo, 'unit'), 'gold-unit accounts never reach the money trial balance or balance sheet');
        $this->assertSame(['asset', 'liability'], array_column($memo, 'type'));

        foreach (Chart::accounts() as $a) {
            $this->assertSame($a['memo'], str_starts_with($a['code'], '9'), "{$a['code']}: only memo accounts live in the 9xxx range");
        }
    }

    public function test_the_gold_ledger_has_an_account_of_every_kind_so_any_gold_journal_can_balance(): void
    {
        $goldTypes = [];
        $moneyTypes = [];
        foreach (Chart::accounts() as $a) {
            if ($a['unit'] === 'gold') {
                $goldTypes[$a['type']] = true;
            } else {
                $moneyTypes[$a['type']] = true;
            }
        }

        $this->assertSame(['asset', 'equity', 'expense', 'income', 'liability'], $this->sorted(array_keys($goldTypes)));
        $this->assertSame(['asset', 'equity', 'expense', 'income', 'liability'], $this->sorted(array_keys($moneyTypes)));
    }

    /** @param list<string> $values */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    public function test_the_class_constants_are_exactly_the_system_keys(): void
    {
        $constants = array_values((new ReflectionClass(Chart::class))->getConstants());
        $keys = array_column(Chart::accounts(), 'system_key');

        sort($constants);
        sort($keys);
        $this->assertSame($keys, $constants);
    }

    public function test_lookup_by_system_key(): void
    {
        $this->assertSame('1010', Chart::account(Chart::CASH_IN_HAND)['code']);
        $this->assertSame('বাকি পাওনা (গ্রাহক)', Chart::account(Chart::ACCOUNTS_RECEIVABLE)['name_bn']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown system account key 'nope'");
        Chart::account('nope');
    }

    public function test_the_account_refs_mirror_the_template(): void
    {
        $refs = Chart::accountRefs();

        $this->assertCount(44, $refs);
        $cash = $refs[Chart::CASH_IN_HAND];
        $this->assertSame('1010', $cash->code);
        $this->assertSame('1010', $cash->id);
        $this->assertSame('Cash in Hand', $cash->name);
        $this->assertSame(AccountType::Asset, $cash->type);
        $this->assertTrue($cash->isMoney());

        $this->assertTrue($refs[Chart::CUSTOMER_GOLD_DUE]->isGold());
        $this->assertSame(AccountType::Liability, $refs[Chart::CUSTOMER_GOLD_DEPOSITS]->type);
        foreach (Chart::accounts() as $a) {
            $this->assertSame($a['unit'], $refs[$a['system_key']]->unit->value);
            $this->assertSame($a['type'], $refs[$a['system_key']]->type->value);
        }
    }

    public function test_a_realistic_set_of_flows_posted_only_with_template_accounts_balances_in_both_ledgers(): void
    {
        $r = Chart::accountRefs();
        $c7 = PartyRef::customer(7);
        $karigar = PartyRef::karigar(3);
        $partner = PartyRef::partner(1);
        $day = fn (string $d): JournalDraft => JournalDraft::on($this->at($d), 'flow');

        $journals = [
            // A  opening capital
            $day('2026-03-01')->debit($r[Chart::CASH_IN_HAND], '200000')->debit($r[Chart::BANK], '300000')->credit($r[Chart::CAPITAL], '500000', $partner)->finalize(),
            // B  opening gold 100 g of 24K
            $day('2026-03-02')->goldIn($r[Chart::GOLD_STOCK], '24K', '100', '100')->goldOut($r[Chart::GOLD_CAPITAL], '24K', '100', '100', $partner)->finalize(),
            // C  customer 7 borrows 1 bhori of 22K
            $day('2026-03-03')->goldIn($r[Chart::CUSTOMER_GOLD_DUE], '22K', self::ONE_BHORI, self::ONE_BHORI_FINE_22K, $c7)->goldOut($r[Chart::GOLD_STOCK], '22K', self::ONE_BHORI, self::ONE_BHORI_FINE_22K)->finalize(),
            // D  mortgage: 80,000 lent against 2 bhori of 22K, held in the memo pair
            $day('2026-03-04')->debit($r[Chart::MORTGAGE_LOANS_RECEIVABLE], '80000', $c7)->credit($r[Chart::CASH_IN_HAND], '80000')
                ->goldIn($r[Chart::PLEDGED_ITEMS_HELD], '22K', self::TWO_BHORI, self::TWO_BHORI_FINE_22K, $c7)
                ->goldOut($r[Chart::PLEDGED_ITEMS_OBLIGATION], '22K', self::TWO_BHORI, self::TWO_BHORI_FINE_22K, $c7)->finalize(),
            // E  interest accrued
            $day('2026-03-31')->debit($r[Chart::MORTGAGE_INTEREST_RECEIVABLE], '1600', $c7)->credit($r[Chart::MORTGAGE_INTEREST_INCOME], '1600')->finalize(),
            // F  50 g issued to karigar 3, 49.5 g of jewellery returned, 0.5 g wastage, wages 5,000 owed
            $day('2026-04-05')->goldIn($r[Chart::KARIGAR_GOLD], '24K', '50', '50', $karigar)->goldOut($r[Chart::GOLD_STOCK], '24K', '50', '50')->finalize(),
            $day('2026-04-06')->goldIn($r[Chart::FINISHED_JEWELLERY_GOLD], '24K', '49.5', '49.5')->goldIn($r[Chart::WASTAGE_GOLD], '24K', '0.5', '0.5')
                ->goldOut($r[Chart::KARIGAR_GOLD], '24K', '50', '50', $karigar)
                ->debit($r[Chart::INVENTORY_VALUATION], '5000')->credit($r[Chart::KARIGAR_PAYABLE], '5000', $karigar)->finalize(),
            // G  sale: 100,000 cash + 40,000 old gold value = 140,000 = 120,000 sales + 15,000 making + 5,000 VAT
            $day('2026-04-07')->debit($r[Chart::CASH_IN_HAND], '100000')->debit($r[Chart::INVENTORY_VALUATION], '40000')
                ->credit($r[Chart::SALES_GOLD_JEWELLERY], '120000')->credit($r[Chart::MAKING_CHARGE_INCOME], '15000')->credit($r[Chart::VAT_PAYABLE], '5000')->finalize(),
            // H  rent 20,000 + utilities 3,500.50 paid in cash
            $day('2026-04-10')->debit($r[Chart::RENT_EXPENSE], '20000')->debit($r[Chart::UTILITIES_EXPENSE], '3500.50')->credit($r[Chart::CASH_IN_HAND], '23500.50')->finalize(),
            // I  discount 500.00 and rounding 0.50 given in cash
            $day('2026-04-11')->debit($r[Chart::DISCOUNTS_GIVEN], '500')->debit($r[Chart::ROUNDING], '0.50')->credit($r[Chart::CASH_IN_HAND], '500.50')->finalize(),
        ];

        // ---- money: cash 200,000 + 100,000 - 80,000 - 23,500.50 - 500.50 = 195,999 ; bank 300,000 ; mortgage 80,000 ; interest 1,600 ; inventory 45,000
        $tb = TrialBalance::from($journals);
        $this->assertTrue($tb->isBalanced());
        $this->assertDec('195999', $tb->balanceOf($r[Chart::CASH_IN_HAND]));
        $this->assertDec('45000', $tb->balanceOf($r[Chart::INVENTORY_VALUATION]));
        $this->assertNull($tb->row($r[Chart::GOLD_STOCK]), 'gold accounts are not in the money trial balance');

        // assets 195,999 + 300,000 + 80,000 + 1,600 + 45,000 = 622,599
        // liabilities 5,000 (karigar) + 5,000 (VAT) = 10,000 ; equity 500,000 ; income 120,000 + 15,000 + 1,600 = 136,600 ;
        // expenses 20,000 + 3,500.50 + 500 + 0.50 = 24,001 ; profit 112,599 ; 10,000 + 500,000 + 112,599 = 622,599
        $sheet = BalanceSheet::from($tb);
        $this->assertDec('622599', $sheet->totalAssets);
        $this->assertDec('112599', $sheet->currentPeriodNetProfit);
        $this->assertDec('622599', $sheet->totalLiabilitiesAndEquity());
        $this->assertTrue($sheet->isBalanced());
        $this->assertDec('112599', IncomeStatement::from($tb)->netProfit());

        // ---- gold: stock 100 - 11.664 - 50 = 38.336 g (fine 100 - 10.692 - 50 = 39.308 g); pledge pair offsets; karigar is back to zero
        $gold = [];
        foreach (GoldBalances::byAccount($journals) as $row) {
            $gold[$row->account->code] = $row;
        }
        $this->assertDec('38.336', $gold['1200']->netWeight());
        $this->assertDec('39.308', $gold['1200']->netFine());
        $this->assertDec('11.664', $gold['1110']->netWeight(), 'customer 7 still owes 1 bhori');
        $this->assertDec('23.328', $gold['9010']->netWeight(), 'pledged items held in custody');
        $this->assertDec('23.328', $gold['9020']->balanceWeight(), 'return obligation, shown positive on its liability side');
        $this->assertTrue($gold['1300']->isZero(), 'all gold issued to the karigar is accounted for');
        $this->assertDec('0.5', $gold['5030']->netFine(), 'wastage');
        $this->assertDec('100', $gold['3050']->balanceFine(), 'opening gold capital');

        $total = Decimal::zero();
        foreach ($gold as $row) {
            $total = $total->add($row->netFine());
        }
        $this->assertDec('0', $total, 'fine gold is conserved over the whole chart');
    }
}
