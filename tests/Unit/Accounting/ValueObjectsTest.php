<?php

namespace Tests\Unit\Accounting;

use App\Support\Accounting\AccountRef;
use App\Support\Accounting\AccountType;
use App\Support\Accounting\Direction;
use App\Support\Accounting\LedgerIntegrityException;
use App\Support\Accounting\PartyRef;
use App\Support\Accounting\PartyType;
use App\Support\Accounting\Side;
use App\Support\Accounting\Unit;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

class ValueObjectsTest extends AccountingTestCase
{
    // ------------------------------------------------------------------ account types

    /**
     * asset and expense grow with a debit ("in"); liability, equity and income grow with a credit ("out").
     * Columns: type, normal side, normal direction, on the balance sheet?
     */
    public static function accountTypes(): array
    {
        return [
            'asset' => [AccountType::Asset, Side::Debit, Direction::In, true],
            'expense' => [AccountType::Expense, Side::Debit, Direction::In, false],
            'liability' => [AccountType::Liability, Side::Credit, Direction::Out, true],
            'equity' => [AccountType::Equity, Side::Credit, Direction::Out, true],
            'income' => [AccountType::Income, Side::Credit, Direction::Out, false],
        ];
    }

    #[DataProvider('accountTypes')]
    public function test_every_account_type_has_the_right_normal_side(AccountType $type, Side $side, Direction $direction, bool $onBalanceSheet): void
    {
        $this->assertSame($side, $type->normalSide());
        $this->assertSame($direction, $type->normalDirection());
        $this->assertSame($side === Side::Debit, $type->isDebitNormal());
        $this->assertSame($onBalanceSheet, $type->isBalanceSheet());
        $this->assertSame(! $onBalanceSheet, $type->isProfitAndLoss());
    }

    public function test_the_five_types_and_two_units_are_exactly_the_documented_ones(): void
    {
        $this->assertSame(['asset', 'liability', 'equity', 'income', 'expense'], array_map(fn (AccountType $t) => $t->value, AccountType::cases()));
        $this->assertSame(['money', 'gold'], array_map(fn (Unit $u) => $u->value, Unit::cases()));
        $this->assertSame(['customer', 'supplier', 'karigar', 'employee', 'partner'], array_map(fn (PartyType $t) => $t->value, PartyType::cases()));
    }

    public function test_debit_credit_and_in_out_are_mirror_images_of_each_other(): void
    {
        $this->assertSame(Side::Credit, Side::Debit->opposite());
        $this->assertSame(Side::Debit, Side::Credit->opposite());
        $this->assertSame(Direction::Out, Direction::In->opposite());
        $this->assertSame(Direction::In, Direction::Out->opposite());

        // "in" plays the part of a debit, "out" the part of a credit
        $this->assertSame(Side::Debit, Direction::In->side());
        $this->assertSame(Side::Credit, Direction::Out->side());

        foreach ([Side::Debit, Side::Credit] as $side) {
            $this->assertSame($side, $side->opposite()->opposite());
        }
    }

    // ------------------------------------------------------------------ account refs

    public function test_account_ids_are_compared_as_strings_and_text_is_trimmed(): void
    {
        $a = new AccountRef(7, '  1010 ', ' Cash in Hand ', AccountType::Asset, Unit::Money);
        $b = new AccountRef('7', '1010', 'Cash', AccountType::Asset, Unit::Money);

        $this->assertSame('1010', $a->code);
        $this->assertSame('Cash in Hand', $a->name);
        $this->assertSame('1010 Cash in Hand', $a->label());
        $this->assertSame('7', $a->key());
        $this->assertTrue($a->equals($b), '7 and "7" are the same account');
        $this->assertTrue($a->isSameDefinition($b), 'the display name is a label, not part of the definition');
        $this->assertTrue($a->isMoney());
        $this->assertFalse($a->isGold());
    }

    public function test_the_same_id_with_another_type_or_unit_is_not_the_same_definition(): void
    {
        $asset = new AccountRef(7, '1010', 'Cash', AccountType::Asset, Unit::Money);
        $liability = new AccountRef(7, '1010', 'Cash', AccountType::Liability, Unit::Money);
        $gold = new AccountRef(7, '1010', 'Cash', AccountType::Asset, Unit::Gold);

        $this->assertTrue($asset->equals($liability));
        $this->assertFalse($asset->isSameDefinition($liability));
        $this->assertFalse($asset->isSameDefinition($gold));

        $this->expectException(LedgerIntegrityException::class);
        $asset->assertSameDefinition($liability);
    }

    public static function badAccountInput(): array
    {
        return [
            'zero id' => [0, '1010', 'Cash'],
            'negative id' => [-3, '1010', 'Cash'],
            'blank string id' => ['   ', '1010', 'Cash'],
            'empty code' => [1, '', 'Cash'],
            'blank code' => [1, '  ', 'Cash'],
            'empty name' => [1, '1010', ''],
            'too long code' => [1, str_repeat('9', 33), 'Cash'],
        ];
    }

    #[DataProvider('badAccountInput')]
    public function test_malformed_account_refs_are_rejected(int|string $id, string $code, string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AccountRef($id, $code, $name, AccountType::Asset, Unit::Money);
    }

    // ------------------------------------------------------------------ party refs

    public function test_party_refs_have_a_stable_key_and_value_equality(): void
    {
        $this->assertSame('customer:12', PartyRef::customer(12)->key());
        $this->assertSame('supplier:12', PartyRef::supplier('12')->key());
        $this->assertSame('karigar:3', PartyRef::karigar(3)->key());
        $this->assertSame('employee:4', PartyRef::employee(4)->key());
        $this->assertSame('partner:5', PartyRef::partner(5)->key());

        $this->assertTrue(PartyRef::customer(12)->equals(PartyRef::customer('12')));
        $this->assertFalse(PartyRef::customer(12)->equals(PartyRef::supplier(12)), 'same id, different kind of party');
        $this->assertFalse(PartyRef::customer(12)->equals(PartyRef::customer(13)));
        $this->assertSame(PartyType::Karigar, PartyRef::karigar(1)->type);
    }

    public static function badPartyIds(): array
    {
        return ['zero' => [0], 'negative' => [-1], 'empty' => [''], 'blank' => ['  ']];
    }

    #[DataProvider('badPartyIds')]
    public function test_party_ids_must_be_positive_or_non_blank(int|string $id): void
    {
        $this->expectException(InvalidArgumentException::class);
        PartyRef::customer($id);
    }
}
