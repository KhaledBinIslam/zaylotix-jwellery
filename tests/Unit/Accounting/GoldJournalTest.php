<?php

namespace Tests\Unit\Accounting;

use App\Support\Accounting\Direction;
use App\Support\Accounting\GoldLine;
use App\Support\Accounting\InvalidJournalException;
use App\Support\Accounting\PartyRef;
use App\Support\Accounting\UnbalancedJournalException;
use App\Support\Accounting\Unit;
use App\Support\Gold\Weight;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The GOLD side of a journal. Conservation is on FINE weight, exactly, to 0.00001 g.
 */
class GoldJournalTest extends AccountingTestCase
{
    public function test_the_gold_fixtures_are_what_the_comments_say(): void
    {
        $this->assertSame(self::ONE_BHORI, Weight::fromBhori(1)->grams()->toString());
        $this->assertSame(self::TWO_BHORI, Weight::fromBhori(2)->grams()->toString());
        $this->assertSame(self::HALF_BHORI, Weight::fromBhori('0.5')->grams()->toString());
        // 22K = 22/24 pure:  23.328 x 22 = 513.216 ; 513.216 / 24 = 21.384 (exact)
        $this->assertSame(self::TWO_BHORI_FINE_22K, Weight::fromBhori(2)->grams()->mul(22)->div(24, 5)->toString());
        $this->assertSame(self::ONE_BHORI_FINE_22K, Weight::fromBhori(1)->grams()->mul(22)->div(24, 5)->toString());
        $this->assertSame(self::HALF_BHORI_FINE_22K, Weight::fromBhori('0.5')->grams()->mul(22)->div(24, 5)->toString());
    }

    public function test_a_customer_borrowing_two_bhori_is_a_balanced_gold_journal(): void
    {
        // In to "Customer gold due": 23.328 g of 22K, fine 21.384 g
        // Out of "Gold stock":      23.328 g of 22K, fine 21.384 g
        $posted = $this->draft('2026-02-01')
            ->goldIn($this->custGoldDue, '22K', Weight::fromBhori(2)->grams(), self::TWO_BHORI_FINE_22K, PartyRef::customer(7))
            ->goldOut($this->goldStock, '22K', Weight::fromBhori(2)->grams(), self::TWO_BHORI_FINE_22K)
            ->finalize();

        $this->assertDec('21.384', $posted->totalFineIn());
        $this->assertDec('21.384', $posted->totalFineOut());
        $this->assertTrue($posted->hasGold());
        $this->assertFalse($posted->hasMoney());
        $this->assertSame([Direction::In, Direction::Out], array_map(fn (GoldLine $l) => $l->direction, $posted->goldLines));
        $this->assertSame('22K', $posted->goldLines[0]->purity);
        $this->assertDec('23.328', $posted->goldLines[0]->weightGrams);
        $this->assertSame('customer:7', $posted->goldLines[0]->party?->key());
    }

    public function test_one_hundred_thousandth_of_a_gram_too_much_coming_in_is_rejected(): void
    {
        // fine in 21.384 vs fine out 21.38399  ->  in exceeds out by 0.00001 g
        try {
            $this->draft('2026-02-01')
                ->goldIn($this->custGoldDue, '22K', self::TWO_BHORI, '21.384')
                ->goldOut($this->goldStock, '22K', self::TWO_BHORI, '21.38399')
                ->finalize();
            $this->fail('a 0.00001 g imbalance must not post');
        } catch (UnbalancedJournalException $e) {
            $this->assertSame(Unit::Gold, $e->unit);
            $this->assertDec('0.00001', $e->difference());
            $this->assertDec('21.384', $e->totalIn);
            $this->assertDec('21.38399', $e->totalOut);
            $this->assertStringContainsString('difference 0.00001 g', $e->getMessage());
            $this->assertStringContainsString('in exceeds out', $e->getMessage());
            $this->assertStringContainsString('fine weight in 21.38400 g', $e->getMessage());
        }
    }

    public function test_one_hundred_thousandth_of_a_gram_too_much_going_out_is_rejected(): void
    {
        // fine in 21.384 vs fine out 21.38401  ->  out exceeds in by 0.00001 g
        try {
            $this->draft('2026-02-01')
                ->goldIn($this->custGoldDue, '22K', self::TWO_BHORI, '21.384')
                ->goldOut($this->goldStock, '22K', self::TWO_BHORI, '21.38401')
                ->finalize();
            $this->fail('a 0.00001 g imbalance must not post');
        } catch (UnbalancedJournalException $e) {
            $this->assertDec('-0.00001', $e->difference(), 'difference() is fine in minus fine out');
            $this->assertStringContainsString('out exceeds in', $e->getMessage());
        }
    }

    public function test_conservation_is_on_fine_weight_so_net_weights_may_differ(): void
    {
        // 22K in:  12 g net, 12 x 22/24 = 11 g fine
        // 24K out: 11 g net, 11 g fine           -> fine in = fine out = 11, although 12 g != 11 g
        $posted = $this->draft('2026-02-01')
            ->goldIn($this->oldGold, '22K', '12', '11')
            ->goldOut($this->custGoldDeposit, '24K', '11', '11')
            ->finalize();

        $this->assertDec('11', $posted->totalFineIn());
        $this->assertDec('11', $posted->totalFineOut());
        $this->assertDec('12', $posted->goldLines[0]->weightGrams);
        $this->assertDec('11', $posted->goldLines[1]->weightGrams);
    }

    public function test_the_smallest_representable_weight_is_one_hundred_thousandth_of_a_gram(): void
    {
        // one point = 0.01215 g (5 decimals) is representable exactly
        $posted = $this->draft('2026-02-01')
            ->goldIn($this->karigarGold, '24K', Weight::fromPoint(1)->grams(), '0.01215')
            ->goldOut($this->goldStock, '24K', '0.01215', '0.01215')
            ->finalize();
        $this->assertDec('0.01215', $posted->totalFineIn());

        // and 0.00001 g in against 0.00002 g out is off by exactly 0.00001 g
        $this->expectException(UnbalancedJournalException::class);
        $this->draft('2026-02-01')
            ->goldIn($this->karigarGold, '24K', '0.00001', '0.00001')
            ->goldOut($this->goldStock, '24K', '0.00002', '0.00002')
            ->finalize();
    }

    // ------------------------------------------------------------------ line level

    public static function badGoldAmounts(): array
    {
        return [
            'zero weight' => ['0', '0', 'Net weight (grams)', 'greater than zero'],
            'zero fine weight' => ['10', '0', 'Fine weight (grams)', 'greater than zero'],
            'negative weight' => ['-1', '0.5', 'Net weight (grams)', 'greater than zero'],
            'negative fine weight' => ['10', '-0.5', 'Fine weight (grams)', 'greater than zero'],
            'weight with 6 decimals' => ['1.000001', '0.5', 'Net weight (grams)', '6 decimal places'],
            'fine weight with 6 decimals' => ['10', '0.000001', 'Fine weight (grams)', '6 decimal places'],
        ];
    }

    #[DataProvider('badGoldAmounts')]
    public function test_gold_amounts_must_be_positive_and_at_most_five_decimals(string $weight, string $fine, string $what, string $problem): void
    {
        try {
            $this->draft('2026-02-01')->goldIn($this->goldStock, '24K', $weight, $fine);
            $this->fail('bad gold amount accepted');
        } catch (InvalidJournalException $e) {
            $this->assertStringContainsString($what, $e->getMessage());
            $this->assertStringContainsString($problem, $e->getMessage());
        }
    }

    public function test_fine_weight_cannot_exceed_net_weight_but_may_equal_it(): void
    {
        try {
            $this->draft('2026-02-01')->goldIn($this->goldStock, '22K', '10', '10.00001');
            $this->fail('a purity above 100% accepted');
        } catch (InvalidJournalException $e) {
            $this->assertStringContainsString('cannot exceed net weight', $e->getMessage());
        }

        // pure 24K: fine = net
        $line = GoldLine::in($this->goldStock, '24K', '10', '10');
        $this->assertDec('10', $line->fineGrams);
    }

    public function test_float_weights_are_rejected_on_purpose(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Floats are not accepted');
        $this->draft('2026-02-01')->goldIn($this->goldStock, '22K', 11.664, '10.692');
    }

    public function test_purity_codes_are_trimmed_and_upper_cased(): void
    {
        foreach (['22k' => '22K', ' 21k ' => '21K', '916' => '916', '22K/916' => '22K/916', '18.5k' => '18.5K'] as $input => $expected) {
            $this->assertSame($expected, GoldLine::in($this->goldStock, (string) $input, '10', '5')->purity, "purity {$input}");
        }
    }

    public static function badPurityCodes(): array
    {
        return [
            'empty' => [''],
            'blank' => ['   '],
            'injection-looking' => ['22K; DROP TABLE'],
            'bangla letters' => ['২২ক্যারেট'],
            'too long (17 chars)' => [str_repeat('A', 17)],
            'starts with a symbol' => ['-22K'],
        ];
    }

    #[DataProvider('badPurityCodes')]
    public function test_malformed_purity_codes_are_rejected(string $purity): void
    {
        $this->expectException(InvalidJournalException::class);
        $this->expectExceptionMessage('Purity code');
        GoldLine::in($this->goldStock, $purity, '10', '5');
    }

    public function test_a_money_account_cannot_be_used_on_a_gold_line(): void
    {
        try {
            $this->draft('2026-02-01')->goldIn($this->cash, '22K', '10', '9');
            $this->fail('money account accepted on a gold line');
        } catch (InvalidJournalException $e) {
            $this->assertStringContainsString('1010 Cash in Hand', $e->getMessage());
            $this->assertStringContainsString('money ledger', $e->getMessage());
            $this->assertStringContainsString('gold line', $e->getMessage());
        }
    }

    // ------------------------------------------------------------------ whole journal

    public function test_a_single_gold_line_is_rejected_as_too_few_lines(): void
    {
        try {
            $this->draft('2026-02-01')->goldIn($this->goldStock, '22K', '10', '9')->finalize();
            $this->fail('a one-line gold journal accepted');
        } catch (InvalidJournalException $e) {
            $this->assertNotInstanceOf(UnbalancedJournalException::class, $e);
            $this->assertStringContainsString('gold journal needs at least two lines', $e->getMessage());
        }
    }

    public function test_gold_that_leaves_and_re_enters_the_same_account_is_rejected_as_a_wash(): void
    {
        $this->expectException(InvalidJournalException::class);
        $this->expectExceptionMessage('gold lines cancel out completely');
        $this->draft('2026-02-01')
            ->goldIn($this->goldStock, '22K', '12', '11')
            ->goldOut($this->goldStock, '22K', '12', '11')
            ->finalize();
    }

    public function test_melting_one_purity_into_another_inside_one_account_is_not_a_wash(): void
    {
        // 22K 12 g (11 g fine) leaves stock, 24K 11 g (11 g fine) enters stock: the account's composition changes
        $posted = $this->draft('2026-02-01', 'melt 22K into 24K')
            ->goldOut($this->goldStock, '22K', '12', '11')
            ->goldIn($this->goldStock, '24K', '11', '11')
            ->finalize();

        $this->assertDec('11', $posted->totalFineIn());
        $this->assertDec('11', $posted->totalFineOut());
    }

    public function test_gold_totals_so_far_show_how_far_a_draft_is_from_balanced(): void
    {
        $draft = $this->draft('2026-02-01')
            ->goldIn($this->goldStock, '24K', '10.5', '10.5')
            ->goldOut($this->karigarGold, '24K', '4.25', '4.25');

        // 10.5 - 4.25 = 6.25 g still to go out
        $this->assertDec('6.25', $draft->totalFineIn()->sub($draft->totalFineOut()));
    }

    // ------------------------------------------------------------------ both ledgers in one journal

    public function test_an_exchange_journal_with_money_and_gold_balances_each_side_independently(): void
    {
        // Customer 7 hands over old gold, the shop credits his invoice.
        // gold : in to Old gold stock 12 g 22K (fine 11)   /  out of Customer gold deposits 12 g 22K (fine 11)
        // money: Dr Inventory valuation 99,000.00 (11 g x 9,000)  /  Cr Accounts receivable 99,000.00 (customer 7)
        $customer = PartyRef::customer(7);
        $posted = $this->draft('2026-02-01', 'old gold exchange')
            ->goldIn($this->oldGold, '22K', '12', '11')
            ->goldOut($this->custGoldDeposit, '22K', '12', '11', $customer)
            ->debit($this->inventory, '99000.00')
            ->credit($this->ar, '99000.00', $customer)
            ->finalize();

        $this->assertTrue($posted->hasMoney() && $posted->hasGold());
        $this->assertDec('99000', $posted->totalDebit());
        $this->assertDec('99000', $posted->totalCredit());
        $this->assertDec('11', $posted->totalFineIn());
        $this->assertDec('11', $posted->totalFineOut());
    }

    public function test_balanced_money_does_not_excuse_unbalanced_gold(): void
    {
        try {
            $this->draft('2026-02-01')
                ->debit($this->inventory, '100')->credit($this->ar, '100')
                ->goldIn($this->oldGold, '22K', '12', '11')
                ->goldOut($this->custGoldDeposit, '22K', '12', '10.99999')
                ->finalize();
            $this->fail('unbalanced gold accepted');
        } catch (UnbalancedJournalException $e) {
            $this->assertSame(Unit::Gold, $e->unit);
            $this->assertDec('0.00001', $e->difference());
        }
    }

    public function test_balanced_gold_does_not_excuse_unbalanced_money(): void
    {
        try {
            $this->draft('2026-02-01')
                ->debit($this->inventory, '100.01')->credit($this->ar, '100')
                ->goldIn($this->oldGold, '22K', '12', '11')
                ->goldOut($this->custGoldDeposit, '22K', '12', '11')
                ->finalize();
            $this->fail('unbalanced money accepted');
        } catch (UnbalancedJournalException $e) {
            $this->assertSame(Unit::Money, $e->unit);
            $this->assertDec('0.01', $e->difference());
        }
    }

    public function test_when_both_sides_are_unbalanced_the_money_side_is_reported_first(): void
    {
        try {
            $this->draft('2026-02-01')
                ->debit($this->inventory, '100.01')->credit($this->ar, '100')
                ->goldIn($this->oldGold, '22K', '12', '11')
                ->goldOut($this->custGoldDeposit, '22K', '12', '10')
                ->finalize();
            $this->fail('unbalanced journal accepted');
        } catch (UnbalancedJournalException $e) {
            $this->assertSame(Unit::Money, $e->unit);
        }
    }

    public function test_a_journal_with_a_balanced_money_part_and_a_lone_gold_line_is_rejected(): void
    {
        $this->expectException(InvalidJournalException::class);
        $this->expectExceptionMessage('gold journal needs at least two lines');
        $this->draft('2026-02-01')
            ->debit($this->cash, '10')->credit($this->sales, '10')
            ->goldIn($this->goldStock, '22K', '12', '11')
            ->finalize();
    }
}
