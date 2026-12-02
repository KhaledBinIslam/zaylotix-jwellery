<?php

namespace Tests\Feature\Ledger;

use App\Support\Accounting\PartyRef;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * What the DATABASE guarantees on its own, attacked with raw SQL that bypasses every PHP check:
 * immutability triggers, value checks, uniqueness and foreign keys.
 */
class LedgerDatabaseGuaranteesTest extends LedgerTestCase
{
    private int $journalId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->journalId = (int) $this->ledger()->post(
            $this->lendTwoBhori(PartyRef::customer(1))
                ->debit($this->acc('cash_in_hand'), '100.00')->credit($this->acc('sales_gold_jewellery'), '100.00')
        )->id;
    }

    private function assertRefused(callable $sql, string $pattern): void
    {
        try {
            $sql();
            $this->fail("the database must refuse this statement ({$pattern})");
        } catch (QueryException $e) {
            $this->assertMatchesRegularExpression($pattern, $e->getMessage());
        }
    }

    public function test_journals_and_lines_cannot_be_updated_or_deleted_with_raw_sql(): void
    {
        foreach (['journals' => 'id', 'journal_money_lines' => 'journal_id', 'journal_gold_lines' => 'journal_id'] as $table => $column) {
            $this->assertRefused(fn () => DB::update("UPDATE {$table} SET shop_id = shop_id WHERE {$column} = ?", [$this->journalId]), '/append-only/');
            $this->assertRefused(fn () => DB::delete("DELETE FROM {$table} WHERE {$column} = ?", [$this->journalId]), '/append-only/');
            $this->assertRefused(fn () => DB::delete("DELETE FROM {$table}"), '/append-only/');
        }

        $this->assertSame('100', (string) DB::table('journal_money_lines')->where('side', 'D')->value(DB::raw('CAST(amount AS INTEGER)')));
        $this->assertSame(1, DB::table('journals')->count());
        $this->assertSame(2, DB::table('journal_money_lines')->count());
        $this->assertSame(2, DB::table('journal_gold_lines')->count());
    }

    public function test_the_counter_is_the_only_mutable_ledger_table(): void
    {
        $this->assertSame(1, DB::update('UPDATE journal_counters SET last_number = last_number WHERE shop_id = ?', [$this->shop->id]));
    }

    public function test_value_checks_refuse_invalid_lines(): void
    {
        $cash = (int) DB::table('accounts')->where('shop_id', $this->shop->id)->where('system_key', 'cash_in_hand')->value('id');
        $stock = (int) DB::table('accounts')->where('shop_id', $this->shop->id)->where('system_key', 'gold_stock')->value('id');
        $money = fn (array $o) => fn () => DB::table('journal_money_lines')->insert(array_merge(
            ['journal_id' => $this->journalId, 'shop_id' => $this->shop->id, 'account_id' => $cash, 'side' => 'D', 'amount' => '1.00'], $o));
        $gold = fn (array $o) => fn () => DB::table('journal_gold_lines')->insert(array_merge(
            ['journal_id' => $this->journalId, 'shop_id' => $this->shop->id, 'account_id' => $stock, 'direction' => 'in', 'purity' => '22K', 'weight_grams' => '1.00000', 'fine_grams' => '0.91667'], $o));

        $this->assertRefused($money(['amount' => '0.00']), '/amount must be greater than zero|jml_amount_positive/');
        $this->assertRefused($money(['amount' => '-5.00']), '/amount must be greater than zero|jml_amount_positive/');
        $this->assertRefused($money(['side' => 'X']), '/side must be D or C|jml_side_check/');
        $this->assertRefused($gold(['direction' => 'up']), '/direction must be in or out|jgl_direction_check/');
        $this->assertRefused($gold(['weight_grams' => '0']), '/weight_grams must be greater than zero|jgl_weight_positive/');
        $this->assertRefused($gold(['fine_grams' => '0']), '/fine_grams must be greater than zero|jgl_fine_positive/');
        $this->assertRefused($gold(['fine_grams' => '1.00001']), '/fine_grams cannot exceed weight_grams|jgl_fine_not_above_weight/');

        $this->assertSame(2, DB::table('journal_money_lines')->count());
    }

    public function test_numbers_and_idempotency_keys_are_unique_per_business(): void
    {
        $row = ['shop_id' => $this->shop->id, 'accounting_date' => '2026-03-01', 'posted_at' => now(), 'memo' => 'raw'];

        try {
            DB::table('journals')->insert($row + ['number' => 1]);
            $this->fail('duplicate number');
        } catch (UniqueConstraintViolationException) {
        }

        DB::table('journals')->insert($row + ['number' => 50, 'idempotency_key' => 'k:1']);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('journals')->insert($row + ['number' => 51, 'idempotency_key' => 'k:1']);
    }

    public function test_foreign_keys_protect_accounts_and_journals(): void
    {
        $this->assertRefused(fn () => DB::delete('DELETE FROM accounts WHERE shop_id = ?', [$this->shop->id]), '/FOREIGN KEY|foreign key/i');
        $this->assertRefused(fn () => DB::table('journal_money_lines')->insert([
            'journal_id' => 999999, 'shop_id' => $this->shop->id, 'account_id' => DB::table('accounts')->value('id'), 'side' => 'D', 'amount' => '1.00',
        ]), '/FOREIGN KEY|foreign key/i');
    }

    public function test_an_unused_business_chart_can_be_bulk_deleted(): void
    {
        // a never-used business's reference rows are removed in one statement (Admin\ShopController::destroy):
        // the chart has no self-referencing foreign key that could trip that delete
        [$fresh] = $this->business();
        $this->assertSame(44, DB::table('accounts')->where('shop_id', $fresh->id)->count());
        DB::table('accounts')->where('shop_id', $fresh->id)->delete();
        $this->assertSame(0, DB::table('accounts')->where('shop_id', $fresh->id)->count());
    }

    public function test_a_business_with_journals_has_financial_history(): void
    {
        [$fresh] = $this->business();
        $this->assertFalse($fresh->hasFinancialHistory(), 'a chart of accounts alone is not history');
        $this->assertTrue($this->shop->hasFinancialHistory());
    }
}
