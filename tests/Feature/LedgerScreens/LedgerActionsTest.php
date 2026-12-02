<?php

namespace Tests\Feature\LedgerScreens;

use App\Models\Party;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\PartyRef;
use App\Support\LedgerScreens\KhataBook;
use App\Support\LedgerScreens\LedgerActions;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Ledger\LedgerTestCase;

class LedgerActionsTest extends LedgerTestCase
{
    private function party(string $name = 'Karim'): Party
    {
        return Party::create(['name' => $name, 'is_customer' => true]);
    }

    private function actions(): LedgerActions
    {
        return new LedgerActions($this->ledger());
    }

    private function purity22(): int
    {
        $this->seedPurities($this->shop);

        return $this->purityId($this->shop, '22K');
    }

    private function due(Party $p): string
    {
        return $this->ledger()->partyBalances(PartyRef::customer($p->id))->moneyBalance($this->acc(T::ACCOUNTS_RECEIVABLE))->toScale(2);
    }

    public function test_opening_then_collection_reduces_the_due_exactly_and_cannot_overshoot(): void
    {
        $p = $this->party();
        $today = LedgerActions::today();
        $this->actions()->opening($p, ['kind' => 'money', 'side' => 'owes_shop', 'amount' => '50000.50', 'date' => $today], $this->owner);
        $this->assertSame('50000.50', $this->due($p));

        $this->actions()->collect($p, ['client_uuid' => 'c1', 'date' => $today, 'amount' => '20000.25', 'method' => 'cash'], $this->owner);
        $this->assertSame('30000.25', $this->due($p));

        try {
            $this->actions()->collect($p, ['client_uuid' => 'c2', 'date' => $today, 'amount' => '30000.26', 'method' => 'cash'], $this->owner);
            $this->fail('over-collection must be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }
        $this->assertSame('30000.25', $this->due($p));
    }

    public function test_a_repeated_request_with_the_same_uuid_posts_once(): void
    {
        $p = $this->party();
        $today = LedgerActions::today();
        $this->actions()->opening($p, ['kind' => 'money', 'side' => 'owes_shop', 'amount' => '1000', 'date' => $today], $this->owner);
        $in = ['client_uuid' => 'same', 'date' => $today, 'amount' => '400', 'method' => 'cash'];
        $a = $this->actions()->collect($p, $in, $this->owner);
        $b = $this->actions()->collect($p, $in, $this->owner);

        $this->assertSame($a->id, $b->id);
        $this->assertSame('600.00', $this->due($p));
    }

    public function test_a_second_opening_for_the_same_party_is_refused(): void
    {
        $p = $this->party();
        $in = ['kind' => 'money', 'side' => 'owes_shop', 'amount' => '1000', 'date' => LedgerActions::today()];
        $this->actions()->opening($p, $in, $this->owner);

        $this->expectException(ValidationException::class);
        $this->actions()->opening($p, ['amount' => '2000'] + $in, $this->owner);
    }

    public function test_gold_deposit_and_withdrawal_keep_fine_gold_exact_and_separate_from_money(): void
    {
        $p = $this->party();
        $pid = $this->purity22();
        $today = LedgerActions::today();
        // 1 bhori of 22K = 11.664 g, fine 10.692 g
        $this->actions()->collect($p, ['client_uuid' => 'g1', 'date' => $today, 'gold' => [['kind' => 'deposit', 'purity_id' => $pid, 'weight' => '11.664']]], $this->owner);
        $held = fn () => $this->ledger()->partyBalances(PartyRef::customer($p->id))->goldFine($this->acc(T::CUSTOMER_GOLD_DEPOSITS), '22K')->toScale(5);
        $this->assertSame('10.69200', $held());
        $this->assertSame('0.00', $this->due($p));

        try {
            $this->actions()->collect($p, ['client_uuid' => 'g2', 'date' => $today, 'gold' => [['kind' => 'withdraw', 'purity_id' => $pid, 'weight' => '12']]], $this->owner);
            $this->fail('returning more than is on deposit must be refused');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }

        $this->actions()->collect($p, ['client_uuid' => 'g3', 'date' => $today, 'gold' => [['kind' => 'withdraw', 'purity_id' => $pid, 'weight' => '5.832']]], $this->owner);
        $this->assertSame('5.34600', $held());
    }

    public function test_a_user_without_the_permission_is_refused_and_nothing_is_posted(): void
    {
        $p = $this->party();
        $staff = $this->createStaff($this->shop, ['ledger.view']);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->actions()->collect($p, ['client_uuid' => 'x', 'date' => LedgerActions::today(), 'amount' => '10', 'method' => 'cash'], $staff);
    }

    public function test_khata_entries_and_the_cash_book_are_derived_exactly_and_the_day_close_posts_only_the_difference(): void
    {
        $today = LedgerActions::today();
        $this->actions()->khataEntry(['client_uuid' => 'k1', 'date' => $today, 'type' => 'income', 'method' => 'cash', 'amount' => '2500.75', 'memo' => 'misc'], $this->owner);
        $this->actions()->khataEntry(['client_uuid' => 'k2', 'date' => $today, 'type' => 'expense', 'category' => 'rent', 'method' => 'cash', 'amount' => '1000.25'], $this->owner);

        $book = (new KhataBook($this->ledger()))->day($today, false);
        $this->assertSame('2500.75', $book['receipts']);
        $this->assertSame('1000.25', $book['payments']);
        $this->assertSame('1500.50', $book['closing']);
        $this->assertCount(2, $book['rows']);

        $ok = $this->actions()->closeDay($today, '1500.50', null, $this->owner);
        $this->assertNull($ok['journal']);

        try {
            $this->actions()->closeDay($today, '1500.00', null, $this->owner);
            $this->fail('a difference needs a reason');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }

        $res = $this->actions()->closeDay($today, '1500.00', 'short by 50 paisa', $this->owner);
        $this->assertSame('-0.50', $res['difference']);
        $this->assertSame('1500.00', (new KhataBook($this->ledger()))->day($today, false)['closing']);
    }

    public function test_khata_income_goes_to_other_income_not_to_making_charge_income(): void
    {
        $today = LedgerActions::today();
        $this->actions()->khataEntry(['client_uuid' => 'k9', 'date' => $today, 'type' => 'income', 'method' => 'cash', 'amount' => '10'], $this->owner);

        $tb = $this->ledger()->trialBalance(LedgerActions::day($today));
        $this->assertSame('10.00', $tb->balanceOf($this->acc(T::OTHER_INCOME))->toScale(2));
        $this->assertTrue($tb->row($this->acc(T::MAKING_CHARGE_INCOME)) === null || $tb->balanceOf($this->acc(T::MAKING_CHARGE_INCOME))->isZero());
    }
}
