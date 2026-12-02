<?php

namespace Tests\Feature\Ledger;

use App\Models\Account;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\JournalDraft;
use App\Support\Ledger\ChartOfAccounts;
use App\Support\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;

/** The persisted chart: idempotent seeding that keeps edits, system-key lookup, and the account guards. */
class ChartOfAccountsTest extends LedgerTestCase
{
    public function test_seeding_creates_the_template_once_and_no_ledger_rows(): void
    {
        ChartOfAccounts::seedFor($this->shop);
        ChartOfAccounts::seedFor($this->shop);

        $rows = Account::withoutGlobalScopes()->where('shop_id', $this->shop->id)->orderBy('sort')->get();
        $this->assertCount(count(T::accounts()), $rows);
        $this->assertSame(array_column(T::accounts(), 'code'), $rows->pluck('code')->all());

        $cash = $rows->firstWhere('system_key', T::CASH_IN_HAND);
        $this->assertSame(['1010', 'হাতে নগদ', 'Cash in Hand', 'asset', 'money'], [$cash->code, $cash->name_bn, $cash->name_en, $cash->type, $cash->unit]);
        $this->assertTrue($cash->is_system && $cash->is_active && ! $cash->is_memo);
        $this->assertTrue($rows->firstWhere('system_key', T::PLEDGED_ITEMS_HELD)->is_memo);
        $this->assertSame('customer', $rows->firstWhere('system_key', T::ACCOUNTS_RECEIVABLE)->party_type);

        $this->assertSame(0, DB::table('journals')->count(), 'a new business starts with an empty ledger');
        $this->assertSame(0, DB::table('journal_counters')->count());
    }

    public function test_reseeding_never_overwrites_the_shops_edits_and_restores_only_what_is_missing(): void
    {
        Account::bySystemKey(T::CASH_IN_HAND)->update(['name_bn' => 'ক্যাশ বাক্স', 'name_en' => 'Cash box', 'sort' => 1, 'is_active' => false]);
        Account::create(['code' => '1015', 'name_bn' => 'পেটি ক্যাশ', 'name_en' => 'Petty cash', 'type' => 'asset', 'unit' => 'money']);
        DB::table('accounts')->where('shop_id', $this->shop->id)->where('system_key', T::NAGAD)->delete(); // e.g. lost in a data repair

        ChartOfAccounts::seedFor($this->shop);

        $cash = Account::bySystemKey(T::CASH_IN_HAND)->fresh();
        $this->assertSame(['ক্যাশ বাক্স', 'Cash box', 1, false], [$cash->name_bn, $cash->name_en, $cash->sort, $cash->is_active]);
        $this->assertSame('1040', Account::bySystemKey(T::NAGAD)->code, 'the missing system account is restored');
        $this->assertSame(count(T::accounts()) + 1, Account::count());
        $this->assertSame($this->shop->id, (int) Account::where('code', '1015')->value('shop_id'), 'a shop account is stamped with the business root');
    }

    public function test_a_missing_system_account_whose_code_the_shop_reused_is_reported_not_guessed(): void
    {
        DB::table('accounts')->where('shop_id', $this->shop->id)->where('system_key', T::NAGAD)->delete();
        Account::create(['code' => '1040', 'name_bn' => 'রকেট', 'name_en' => 'Rocket', 'type' => 'asset', 'unit' => 'money']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("code 1040 is already used by the shop's own account 'Rocket'");
        ChartOfAccounts::seedFor($this->shop);
    }

    public function test_a_branch_seeds_and_reads_the_business_chart(): void
    {
        $branch = $this->createBranch($this->shop);
        ChartOfAccounts::seedFor($branch);
        $this->assertSame(0, Account::withoutGlobalScopes()->where('shop_id', $branch->id)->count(), 'never a chart per branch');

        Tenancy::set($branch->id);
        $this->assertSame($this->shop->id, (int) Account::bySystemKey(T::BANK)->shop_id);
    }

    public function test_by_system_key_is_cached_per_tenant_and_isolated(): void
    {
        $mine = Account::bySystemKey(T::CASH_IN_HAND);
        DB::enableQueryLog();
        $this->assertSame($mine, Account::bySystemKey(T::CASH_IN_HAND));
        $this->assertSame([], array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'accounts')), 'served from the cache');
        DB::disableQueryLog();

        [$other] = $this->business();
        $theirs = Account::bySystemKey(T::CASH_IN_HAND);
        $this->assertNotSame($mine->id, $theirs->id, 'a tenant change empties the cache');
        $this->assertSame($other->id, (int) $theirs->shop_id);

        Tenancy::set(null);
        $this->expectException(LogicException::class);
        Account::bySystemKey(T::CASH_IN_HAND);
    }

    public function test_accounts_are_invisible_to_another_business(): void
    {
        $mine = Account::bySystemKey(T::CASH_IN_HAND)->id;
        $this->business();

        $this->assertNull(Account::find($mine));
        Tenancy::set(null);
        $this->assertSame(0, Account::count(), 'fail-closed without a tenant');
    }

    public function test_code_type_and_unit_are_frozen_once_the_account_is_used(): void
    {
        $vat = Account::bySystemKey(T::VAT_PAYABLE);
        $vat->update(['code' => '2041']); // unused: allowed
        $this->assertSame('2041', $vat->fresh()->code);

        $this->ledger()->post(JournalDraft::on($this->day('2026-03-01'))
            ->debit($this->acc(T::CASH_IN_HAND), '15.00')->credit($vat->fresh()->toRef(), '15.00'));

        foreach (['code' => '2042', 'type' => 'expense', 'unit' => 'gold'] as $column => $value) {
            try {
                $vat->fresh()->update([$column => $value]);
                $this->fail("{$column} must be frozen");
            } catch (LogicException $e) {
                $this->assertStringContainsString("its {$column} cannot change", $e->getMessage());
            }
        }

        $vat->fresh()->update(['name_en' => 'VAT payable (15%)', 'is_active' => false]);
        $this->assertSame(['2041', 'liability', 'money', 'VAT payable (15%)'], array_values($vat->fresh()->only(['code', 'type', 'unit', 'name_en'])));
    }

    public function test_system_accounts_and_used_accounts_cannot_be_deleted(): void
    {
        try {
            Account::bySystemKey(T::RENT_EXPENSE)->delete();
            $this->fail('system account');
        } catch (LogicException $e) {
            $this->assertStringContainsString('system account and cannot be deleted', $e->getMessage());
        }

        $own = Account::create(['code' => '5195', 'name_bn' => 'চা-নাস্তা', 'name_en' => 'Tea', 'type' => 'expense', 'unit' => 'money']);
        $this->ledger()->post(JournalDraft::on($this->day('2026-03-01'))->debit($own->toRef(), '40.00')->credit($this->acc(T::CASH_IN_HAND), '40.00'));
        try {
            $own->delete();
            $this->fail('used account');
        } catch (LogicException $e) {
            $this->assertStringContainsString('has journal lines', $e->getMessage());
        }

        $this->expectException(QueryException::class); // and the RESTRICT foreign key below the model
        DB::table('accounts')->where('id', $own->id)->delete();
    }

    public function test_system_key_and_flag_of_a_system_account_cannot_change(): void
    {
        $this->expectException(LogicException::class);
        Account::bySystemKey(T::BANK)->update(['system_key' => 'bank2']);
    }

    public function test_invalid_type_or_unit_is_refused_by_the_model_and_the_database(): void
    {
        try {
            Account::create(['code' => '7000', 'name_bn' => 'x', 'name_en' => 'x', 'type' => 'asset', 'unit' => 'silver']);
            $this->fail('model guard');
        } catch (LogicException) {
        }

        $this->expectException(QueryException::class);
        DB::table('accounts')->insert(['shop_id' => $this->shop->id, 'code' => '7001', 'name_bn' => 'x', 'name_en' => 'x', 'type' => 'revenue', 'unit' => 'money']);
    }
}
