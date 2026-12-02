<?php

namespace Tests\Feature\Ledger;

use App\Support\Accounting\PartyRef;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** zaylotix:ledger:verify recomputes from the rows and catches tampering done after dropping the triggers. */
class VerifyLedgerCommandTest extends LedgerTestCase
{
    private int $saleId;

    private int $goldId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->saleId = (int) $this->ledger()->post($this->cashSale('100.00'))->id;
        $this->goldId = (int) $this->ledger()->post($this->lendTwoBhori(PartyRef::customer(1)))->id;
        $this->ledger()->reverse($this->saleId, $this->day('2026-03-02'), 'undo');
    }

    private function verify(): array
    {
        $code = Artisan::call('zaylotix:ledger:verify', ['--business' => $this->shop->id]);

        return [$code, Artisan::output()];
    }

    private function unlock(string $table): void
    {
        DB::unprepared("DROP TRIGGER {$table}_no_update");
        DB::unprepared("DROP TRIGGER {$table}_no_delete");
    }

    public function test_a_missing_append_only_trigger_is_reported_even_when_no_row_was_touched(): void
    {
        $this->unlock('journals');

        [$code, $out] = $this->verify();

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('journals_no_update is missing', $out);
        $this->assertStringContainsString('journals_no_delete is missing', $out);
        $this->assertStringNotContainsString('journal_money_lines_no_update is missing', $out, 'only the dropped triggers are named');
    }

    public function test_an_intact_ledger_passes_with_counts(): void
    {
        [$code, $out] = $this->verify();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('1 business(es), 3 journal(s), 4 money line(s), 2 gold line(s), 1 reversal(s)', $out);
    }

    public function test_an_edited_amount_is_caught(): void
    {
        $this->unlock('journal_money_lines');
        DB::update("UPDATE journal_money_lines SET amount = 99.99 WHERE journal_id = ? AND side = 'D'", [$this->saleId]);

        [$code, $out] = $this->verify();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('journal #1 does not balance: money debits 99.99 vs credits 100.00', $out);
        $this->assertStringContainsString('reversal #3 does not mirror journal #1', $out);
    }

    public function test_a_deleted_gold_line_is_caught(): void
    {
        $this->unlock('journal_gold_lines');
        DB::delete("DELETE FROM journal_gold_lines WHERE journal_id = ? AND direction = 'out'", [$this->goldId]);

        [$code, $out] = $this->verify();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('journal #2 does not balance: fine gold in 21.38400 g vs out 0.00000 g', $out);
        $this->assertStringContainsString('journal #2 has only 1 gold line', $out);
    }

    public function test_a_renumbered_journal_and_a_stale_counter_are_caught(): void
    {
        $this->unlock('journals');
        DB::update('UPDATE journals SET number = 7 WHERE id = ?', [$this->goldId]);
        [$code, $out] = $this->verify();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('journal numbers are not contiguous', $out);
        $this->assertStringContainsString('journal_counters.last_number is 3 but the highest journal number is 7', $out);
    }

    public function test_a_reversal_that_no_longer_mirrors_is_caught(): void
    {
        $this->unlock('journal_money_lines');
        DB::update("UPDATE journal_money_lines SET memo = 'edited' WHERE journal_id = (SELECT id FROM journals WHERE number = 3)");

        [$code, $out] = $this->verify();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('reversal #3 does not mirror journal #1 line for line', $out);
        $this->assertStringNotContainsString('does not balance', $out);
    }

    public function test_a_line_moved_to_another_business_or_account_unit_is_caught(): void
    {
        [$other] = $this->business();
        $this->actAs($this->shop);
        $this->unlock('journal_money_lines');
        $gold = (int) DB::table('accounts')->where('shop_id', $this->shop->id)->where('system_key', 'gold_stock')->value('id');
        DB::update("UPDATE journal_money_lines SET account_id = ? WHERE journal_id = ? AND side = 'C'", [$gold, $this->saleId]);
        DB::update("UPDATE journal_money_lines SET shop_id = ? WHERE journal_id = ? AND side = 'D'", [$other->id, $this->saleId]);

        $code = Artisan::call('zaylotix:ledger:verify');
        $out = Artisan::output();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('is a money line on account 1200, which is a gold account', $out);
        $this->assertStringContainsString("is stamped with business {$other->id} but its journal #1 belongs to business {$this->shop->id}", $out);
    }

    public function test_an_invalid_business_option_is_refused(): void
    {
        $this->assertSame(1, Artisan::call('zaylotix:ledger:verify', ['--business' => 'abc']));
    }
}
