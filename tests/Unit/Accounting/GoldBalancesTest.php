<?php

namespace Tests\Unit\Accounting;

use App\Support\Accounting\AccountRef;
use App\Support\Accounting\AccountType;
use App\Support\Accounting\GoldBalance;
use App\Support\Accounting\GoldBalances;
use App\Support\Accounting\LedgerIntegrityException;
use App\Support\Accounting\PartyRef;
use App\Support\Accounting\Unit;
use App\Support\Gold\Weight;
use App\Support\Math\Decimal;

/**
 * Orientation used throughout: net = IN minus OUT.
 * Weights: 1 bhori = 11.664 g (fine 10.692 g at 22K), 2 bhori = 23.328 g (fine 21.384 g), half = 5.832 g (fine 5.346 g).
 */
class GoldBalancesTest extends AccountingTestCase
{
    /** @param list<GoldBalance> $rows @return array<string, GoldBalance> keyed by the row key */
    private function byKey(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[$row->key] = $row;
        }

        return $out;
    }

    /** Customer 7 receives 2 bhori of 22K on 1 February and returns 1 bhori on 10 February. */
    private function twoOutOneBack(): array
    {
        return [
            $this->lendGold('2026-02-01', Weight::fromBhori(2)->grams()->toString(), self::TWO_BHORI_FINE_22K),
            $this->takeGoldBack('2026-02-10', Weight::fromBhori(1)->grams()->toString(), self::ONE_BHORI_FINE_22K),
        ];
    }

    public function test_two_bhori_out_and_one_back_leaves_exactly_one_bhori_due_by_account(): void
    {
        $rows = $this->byKey(GoldBalances::byAccount($this->twoOutOneBack()));

        // Customer gold due (id 23): in 23.328 g, out 11.664 g -> 11.664 g = 1 bhori
        //   fine: in 21.384 g, out 10.692 g -> 10.692 g
        $due = $rows['23'];
        $this->assertDec('23.328', $due->inWeight);
        $this->assertDec('11.664', $due->outWeight);
        $this->assertDec('11.664', $due->netWeight());
        $this->assertDec('21.384', $due->inFine);
        $this->assertDec('10.692', $due->outFine);
        $this->assertDec('10.692', $due->netFine());
        $this->assertDec('11.664', $due->balanceWeight(), 'an asset account: the net is the balance');

        // and the stock is the mirror image: 11.664 g are still out with the customer
        $stock = $rows['21'];
        $this->assertDec('11.664', $stock->inWeight);
        $this->assertDec('23.328', $stock->outWeight);
        $this->assertDec('-11.664', $stock->netWeight());
        $this->assertDec('-10.692', $stock->netFine());

        // it really is one bhori, by the Weight class's own definition
        $this->assertTrue(Weight::fromGrams($due->netWeight())->eq(Weight::fromBhori(1)));
        $this->assertSame('1 bhori', Weight::fromGrams($due->netWeight())->format('en'));
    }

    public function test_the_same_position_by_party_and_by_purity(): void
    {
        $journals = $this->twoOutOneBack();

        $byParty = GoldBalances::byParty($journals);
        $this->assertCount(1, $byParty);
        $this->assertSame('customer:7', $byParty[0]->key);
        $this->assertSame('customer:7', $byParty[0]->party?->key());
        $this->assertNull($byParty[0]->account);
        $this->assertDec('11.664', $byParty[0]->netWeight(), 'customer 7 still owes 1 bhori');
        $this->assertDec('10.692', $byParty[0]->netFine());
        $this->assertDec('11.664', $byParty[0]->balanceWeight(), 'party rows have no single account: balance = plain net');

        // restricted to the customer's receivable account / to the customer: purity 22K, 1 bhori
        foreach ([
            GoldBalances::byPurity($journals, account: $this->custGoldDue),
            GoldBalances::byPurity($journals, party: PartyRef::customer(7)),
        ] as $byPurity) {
            $this->assertCount(1, $byPurity);
            $this->assertSame('22K', $byPurity[0]->purity);
            $this->assertDec('11.664', $byPurity[0]->netWeight());
            $this->assertDec('10.692', $byPurity[0]->netFine());
        }

        // over ALL accounts, gold only moved between them: 23.328 + 11.664 in, the same out, net zero
        $all = GoldBalances::byPurity($journals);
        $this->assertDec('34.992', $all[0]->inWeight);
        $this->assertDec('34.992', $all[0]->outWeight);
        $this->assertTrue($all[0]->isZero());
    }

    public function test_a_liability_account_reports_what_the_shop_owes_as_a_positive_balance(): void
    {
        // customer 8 deposits 1 bhori (we owe it back), later takes half a bhori back
        $deposit = $this->draft('2026-02-01', 'gold deposited')
            ->goldIn($this->goldStock, '22K', self::ONE_BHORI, self::ONE_BHORI_FINE_22K)
            ->goldOut($this->custGoldDeposit, '22K', self::ONE_BHORI, self::ONE_BHORI_FINE_22K, PartyRef::customer(8))
            ->finalize();
        $withdraw = $this->draft('2026-02-05', 'gold taken back')
            ->goldOut($this->goldStock, '22K', self::HALF_BHORI, self::HALF_BHORI_FINE_22K)
            ->goldIn($this->custGoldDeposit, '22K', self::HALF_BHORI, self::HALF_BHORI_FINE_22K, PartyRef::customer(8))
            ->finalize();

        $rows = $this->byKey(GoldBalances::byAccount([$deposit, $withdraw]));

        // deposits account (liability): out 11.664, in 5.832 -> net (in - out) = -5.832, balance = +5.832 owed
        $owed = $rows['24'];
        $this->assertDec('-5.832', $owed->netWeight());
        $this->assertDec('5.832', $owed->balanceWeight());
        $this->assertDec('-5.346', $owed->netFine());
        $this->assertDec('5.346', $owed->balanceFine(), '10.692 - 5.346');

        // stock (asset): in 11.664, out 5.832 -> +5.832
        $this->assertDec('5.832', $rows['21']->balanceWeight());

        // by party the sign is the plain net: negative = the shop owes the party
        $party = GoldBalances::byParty([$deposit, $withdraw]);
        $this->assertDec('-5.832', $party[0]->netWeight());
    }

    public function test_purities_are_kept_apart_and_added_exactly(): void
    {
        $journals = [
            $this->lendGold('2026-02-01', self::ONE_BHORI, self::ONE_BHORI_FINE_22K),                        // 22K out 11.664 (fine 10.692)
            $this->lendGold('2026-02-02', self::HALF_BHORI, self::HALF_BHORI, purity: '24K'),                // 24K out 5.832 (fine 5.832)
            $this->takeGoldBack('2026-02-03', self::HALF_BHORI, self::HALF_BHORI_FINE_22K),                  // 22K back 5.832 (fine 5.346)
        ];

        $rows = GoldBalances::byPurity($journals, account: $this->custGoldDue);

        // 22K: in 11.664, out 5.832 -> 5.832 g, fine 10.692 - 5.346 = 5.346 ;  24K: 5.832 g, fine 5.832
        $this->assertSame(['22K', '24K'], array_map(fn (GoldBalance $r) => $r->purity, $rows));
        $this->assertDec('5.832', $rows[0]->netWeight());
        $this->assertDec('5.346', $rows[0]->netFine());
        $this->assertDec('5.832', $rows[1]->netWeight());
        $this->assertDec('5.832', $rows[1]->netFine());

        // the account total: fine 5.346 + 5.832 = 11.178 g
        $this->assertDec('11.178', $rows[0]->netFine()->add($rows[1]->netFine()));
        $byAccount = $this->byKey(GoldBalances::byAccount($journals));
        $this->assertDec('11.178', $byAccount['23']->netFine());
    }

    public function test_purity_rows_are_ordered_naturally(): void
    {
        $journals = [];
        foreach (['24K', '916', '18K', '22K'] as $i => $purity) {
            $journals[] = $this->lendGold('2026-02-0'.($i + 1), '10', '5', purity: $purity);
        }

        $this->assertSame(['18K', '22K', '24K', '916'], array_map(fn (GoldBalance $r) => $r->purity, GoldBalances::byPurity($journals)));
    }

    public function test_the_as_of_from_and_branch_filters_apply_to_gold(): void
    {
        $lend = $this->lendGold('2026-02-01', self::ONE_BHORI, self::ONE_BHORI_FINE_22K, branch: 1);       // +11.664 (branch 1)
        $back = $this->takeGoldBack('2026-02-10', self::HALF_BHORI, self::HALF_BHORI_FINE_22K, branch: 2); // -5.832  (branch 2)
        $journals = [$lend, $back];

        $net = fn (array $rows): array => array_map(fn (GoldBalance $r) => $r->netWeight()->toString(), array_values(array_filter($rows, fn (GoldBalance $r) => $r->account->code === '1110')));

        $this->assertSame(['5.832'], $net(GoldBalances::byAccount($journals)), '11.664 - 5.832');
        $this->assertSame(['11.664'], $net(GoldBalances::byAccount($journals, $this->at('2026-02-05'))), 'as of 5 Feb: only the loan');
        $this->assertSame(['-5.832'], $net(GoldBalances::byAccount($journals, null, $this->at('2026-02-05'))), 'from 5 Feb: only the return');
        $this->assertSame(['11.664'], $net(GoldBalances::byAccount($journals, branchId: 1)));
        $this->assertSame(['-5.832'], $net(GoldBalances::byAccount($journals, branchId: 2)));
        $this->assertSame([], GoldBalances::byAccount($journals, branchId: 3));
        $this->assertSame([], GoldBalances::byParty($journals, branchId: 3));
        $this->assertSame([], GoldBalances::byPurity($journals, branchId: 3));
    }

    public function test_the_fine_weight_of_all_accounts_always_adds_up_to_exactly_zero(): void
    {
        $journals = [
            ...$this->twoOutOneBack(),
            $this->draft('2026-02-12')
                ->goldIn($this->oldGold, '22K', '12', '11')
                ->goldOut($this->custGoldDeposit, '22K', '12', '11', PartyRef::customer(7))
                ->finalize(),
            $this->draft('2026-02-13')
                ->goldOut($this->goldStock, '22K', '12', '11')
                ->goldIn($this->goldStock, '24K', '11', '11')
                ->goldIn($this->karigarGold, '24K', '0.00001', '0.00001', PartyRef::karigar(1))
                ->goldOut($this->wastage, '24K', '0.00001', '0.00001')
                ->finalize(),
        ];

        $sum = Decimal::zero();
        foreach (GoldBalances::byAccount($journals) as $row) {
            $sum = $sum->add($row->netFine());
        }
        $this->assertDec('0', $sum);
    }

    public function test_net_weight_can_be_non_zero_while_fine_weight_is_zero(): void
    {
        // melting: 12 g of 22K (11 g fine) become 11 g of 24K (11 g fine) in the same account
        $melt = $this->draft('2026-02-13')
            ->goldOut($this->goldStock, '22K', '12', '11')
            ->goldIn($this->goldStock, '24K', '11', '11')
            ->finalize();

        $stock = GoldBalances::byAccount([$melt])[0];
        $this->assertDec('-1', $stock->netWeight(), '11 g in - 12 g out');
        $this->assertDec('0', $stock->netFine());
        $this->assertFalse($stock->isZero(), 'the weight did change');

        $byPurity = GoldBalances::byPurity([$melt]);
        $this->assertSame(['22K', '24K'], array_map(fn (GoldBalance $r) => $r->purity, $byPurity));
        $this->assertDec('-12', $byPurity[0]->netWeight());
        $this->assertDec('11', $byPurity[1]->netWeight());
    }

    public function test_parties_are_listed_only_for_tagged_lines_and_can_be_limited_to_one_account(): void
    {
        $journals = [
            $this->lendGold('2026-02-01', self::ONE_BHORI, self::ONE_BHORI_FINE_22K, customerId: 7),
            $this->draft('2026-02-02', 'deposit by 8')
                ->goldIn($this->goldStock, '22K', self::HALF_BHORI, self::HALF_BHORI_FINE_22K)
                ->goldOut($this->custGoldDeposit, '22K', self::HALF_BHORI, self::HALF_BHORI_FINE_22K, PartyRef::customer(8))
                ->finalize(),
        ];

        $all = GoldBalances::byParty($journals);
        $this->assertSame(['customer:7', 'customer:8'], array_map(fn (GoldBalance $r) => $r->key, $all));
        $this->assertDec('11.664', $all[0]->netWeight());
        $this->assertDec('-5.832', $all[1]->netWeight());

        $onlyDue = GoldBalances::byParty($journals, account: $this->custGoldDue);
        $this->assertSame(['customer:7'], array_map(fn (GoldBalance $r) => $r->key, $onlyDue));

        $onlyDeposits = GoldBalances::byParty($journals, account: $this->custGoldDeposit);
        $this->assertSame(['customer:8'], array_map(fn (GoldBalance $r) => $r->key, $onlyDeposits));
    }

    public function test_amounts_are_exact_to_the_fifth_decimal(): void
    {
        $journals = [
            $this->draft('2026-02-01')->goldIn($this->karigarGold, '24K', '0.00002', '0.00002', PartyRef::karigar(1))->goldOut($this->goldStock, '24K', '0.00002', '0.00002')->finalize(),
            $this->draft('2026-02-02')->goldIn($this->goldStock, '24K', '0.00001', '0.00001')->goldOut($this->karigarGold, '24K', '0.00001', '0.00001', PartyRef::karigar(1))->finalize(),
        ];

        $row = GoldBalances::byParty($journals)[0];
        $this->assertDec('0.00001', $row->netWeight(), '0.00002 - 0.00001');
        $this->assertDec('0.00001', $row->netFine());
        $this->assertFalse($row->isZero());
    }

    public function test_one_gold_account_id_with_two_types_is_a_data_error(): void
    {
        $asAsset = new AccountRef(21, '1200', 'Gold Stock', AccountType::Asset, Unit::Gold);
        $asLiability = new AccountRef(21, '1200', 'Gold Stock', AccountType::Liability, Unit::Gold);
        $journals = [
            $this->draft('2026-02-01')->goldIn($asAsset, '24K', '1', '1')->goldOut($this->karigarGold, '24K', '1', '1')->finalize(),
            $this->draft('2026-02-02')->goldIn($this->karigarGold, '24K', '1', '1')->goldOut($asLiability, '24K', '1', '1')->finalize(),
        ];

        $this->expectException(LedgerIntegrityException::class);
        GoldBalances::byAccount($journals);
    }

    public function test_there_is_nothing_to_report_without_gold_journals(): void
    {
        $this->assertSame([], GoldBalances::byAccount([]));
        $this->assertSame([], GoldBalances::byParty([]));
        $this->assertSame([], GoldBalances::byPurity([]));

        // a money-only ledger has no gold either
        $this->assertSame([], GoldBalances::byAccount($this->sampleLedger()));
    }
}
