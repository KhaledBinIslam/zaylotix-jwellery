<?php

namespace Tests\Feature\Sales;

use App\Models\ActivityLog;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePayment;
use App\Models\Item;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\PartyRef;
use App\Support\Math\Decimal;
use App\Support\Sales\InvoiceService;
use App\Support\Sales\StaleQuoteException;
use App\Support\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;

/** Business rules of issue() and cancel(): idempotency, stale quotes, permissions, credit, advance, cancel, numbering, atomicity, audit. */
class InvoiceRulesTest extends SalesTestCase
{
    private function assertRefused(callable $fn, string $field, ?string $contains = null): void
    {
        try {
            $fn();
            $this->fail("expected a validation error on {$field}");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors(), json_encode($e->errors(), JSON_UNESCAPED_UNICODE));
            if ($contains) {
                $this->assertStringContainsString($contains, $e->errors()[$field][0]);
            }
        }
    }

    // ------------------------------------------------------------------ idempotency, stale

    public function test_the_same_client_uuid_returns_the_same_invoice_and_posts_once(): void
    {
        $a = $this->piece22();
        $uuid = $this->uuid();
        $first = $this->issue(['client_uuid' => $uuid, 'items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500')]);
        $again = $this->issue(['client_uuid' => $uuid, 'items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500')]);

        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, Invoice::withoutGlobalScopes()->count());
        $this->assertSame(1, DB::table('journals')->where('source_type', 'invoice')->count());
        $this->assertSame(1, DB::table('stock_movements')->where('type', 'sold')->count());
    }

    public function test_a_stale_expected_total_is_refused_with_the_fresh_quote_and_nothing_is_written(): void
    {
        $a = $this->piece22();
        try {
            $this->issue(['items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500'), 'expected_total' => '119000.00']);
            $this->fail('stale quote accepted');
        } catch (StaleQuoteException $e) {
            $this->assertSame('119500.00', $e->quote['totals']['grand_total']);
        }
        $this->assertSame(0, Invoice::withoutGlobalScopes()->count());
        $this->assertSame(Item::IN_STOCK, Item::withoutGlobalScopes()->find($a->id)->status);
    }

    public function test_a_rate_approved_after_the_quote_makes_it_stale(): void
    {
        $a = $this->piece22();
        $this->actAs($this->owner);
        $seen = InvoiceService::quote(['items' => [['item_id' => $a->id]]])['totals']['grand_total'];
        $this->travel(10)->minutes();
        $this->approveRates($this->owner, $this->shop, ['22K' => '119000']);

        $this->expectException(StaleQuoteException::class);
        $this->issue(['items' => [['item_id' => $a->id]], 'payments' => $this->cash($seen), 'expected_total' => $seen]);
    }

    public function test_no_approved_rate_is_a_clear_refusal_never_a_guess(): void
    {
        [$shop, $owner] = $this->inventoryBusiness();
        \App\Support\Ledger\ChartOfAccounts::seedFor($shop);
        $item = $this->stock($owner, ['gross_weight' => '11.664']);
        $this->actAs($owner);
        $this->assertRefused(fn () => InvoiceService::quote(['items' => [['item_id' => $item->id]]]), 'items.0', '22K');
    }

    // ------------------------------------------------------------------ permissions

    public function test_permission_matrix_for_discount_manual_rate_credit_and_cancel(): void
    {
        $seller = $this->createStaff($this->shop, ['pos.sell', 'sales.view']);
        $party = $this->customer();

        $a = $this->piece22();
        $this->assertRefused(fn () => $this->issue(['items' => [['item_id' => $a->id, 'discount' => '100']], 'payments' => $this->cash('119400')], $seller), 'discount');
        $this->assertRefused(fn () => $this->issue(['items' => [['item_id' => $a->id, 'rate' => '100000']], 'payments' => $this->cash('101500')], $seller), 'items');
        $this->assertRefused(fn () => $this->issue(['items' => [['item_id' => $a->id]], 'party_id' => $party->id, 'payments' => $this->cash('100000')], $seller), 'payments');
        $inv = $this->issue(['items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500')], $seller);
        $this->assertRefused(fn () => InvoiceService::cancel($inv, 'mistake', $seller), 'reason');

        $boss = $this->createStaff($this->shop, ['pos.sell', 'sales.view', 'sales.discount', 'sales.credit', 'sales.cancel']);
        $b = $this->piece22();
        $inv2 = $this->issue(['items' => [['item_id' => $b->id, 'discount' => '100']], 'party_id' => $party->id, 'payments' => $this->cash('100000')], $boss);
        $this->assertSame('19400.00', $inv2->due_total);
        $this->assertSame(Invoice::CANCELLED, InvoiceService::cancel($inv2, 'mistake', $boss)->status);

        $nobody = $this->createStaff($this->shop, ['sales.view']);
        $c = $this->piece22();
        $this->assertRefused(fn () => $this->issue(['items' => [['item_id' => $c->id]], 'payments' => $this->cash('119500')], $nobody), 'items');
    }

    // ------------------------------------------------------------------ credit and advance

    public function test_walk_in_must_pay_in_full_and_due_needs_a_customer(): void
    {
        $a = $this->piece22();
        $this->assertRefused(fn () => $this->issue(['items' => [['item_id' => $a->id]], 'payments' => $this->cash('119499.99')]), 'party_id');
        $this->assertRefused(fn () => $this->issue(['items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500.01')]), 'payments');

        $supplierOnly = $this->customer(['is_customer' => false, 'is_supplier' => true]);
        $this->assertRefused(fn () => $this->issue(['items' => [['item_id' => $a->id]], 'party_id' => $supplierOnly->id, 'payments' => $this->cash('1')]), 'party_id');

        $party = $this->customer();
        $inv = $this->issue(['items' => [['item_id' => $a->id]], 'party_id' => $party->id, 'payments' => []]);
        $this->assertSame('119500.00', $inv->due_total);
        $this->assertSame('0.00', $inv->paid_total);
        $this->assertSame('119500.00', $this->moneyOn($inv->journal_id, T::ACCOUNTS_RECEIVABLE, 'debit'));
        $this->actAs($this->owner);
        $bal = $this->ledger()->partyBalances(PartyRef::customer($party->id))->moneyBalance($this->acc(T::ACCOUNTS_RECEIVABLE));
        $this->assertSame('119500.00', $bal->toScale(2));
    }

    public function test_paying_from_advance_needs_a_customer_and_enough_advance(): void
    {
        $a = $this->piece22();
        $party = $this->customer();
        $this->assertRefused(fn () => $this->issue(['items' => [['item_id' => $a->id]], 'payments' => [['method' => 'advance', 'amount' => '119500']]]), 'payments');
        $this->assertRefused(fn () => $this->issue(['items' => [['item_id' => $a->id]], 'party_id' => $party->id, 'payments' => [['method' => 'advance', 'amount' => '100']]]), 'payments', '0.00');

        $this->giveAdvance($party, '20000');
        $this->assertRefused(fn () => $this->issue(['items' => [['item_id' => $a->id]], 'party_id' => $party->id, 'payments' => [['method' => 'advance', 'amount' => '20000.01'], ['method' => 'cash', 'amount' => '99499.99']]]), 'payments', '20000.00');

        $inv = $this->issue(['items' => [['item_id' => $a->id]], 'party_id' => $party->id, 'payments' => [['method' => 'advance', 'amount' => '20000'], ['method' => 'cash', 'amount' => '99500']]]);
        $this->assertSame('20000.00', $this->moneyOn($inv->journal_id, T::CUSTOMER_ADVANCES, 'debit'));
        $this->actAs($this->owner);
        $this->assertTrue($this->ledger()->partyBalances(PartyRef::customer($party->id))->moneyBalance($this->acc(T::CUSTOMER_ADVANCES))->isZero());
    }

    public function test_input_rules_floats_unknown_methods_duplicates_and_too_big_discounts(): void
    {
        $a = $this->piece22();
        $this->assertRefused(fn () => $this->issue(['items' => [['item_id' => $a->id]], 'payments' => [['method' => 'cash', 'amount' => 119500.0]]]), 'payments.0.amount');
        $this->assertRefused(fn () => $this->issue(['items' => [['item_id' => $a->id]], 'payments' => [['method' => 'gold', 'amount' => '1']]]), 'payments.0.method');
        $this->assertRefused(fn () => $this->issue(['items' => [['item_id' => $a->id], ['item_id' => $a->id]], 'payments' => $this->cash('1')]), 'items.1');
        $this->assertRefused(fn () => $this->issue(['items' => [['item_id' => $a->id, 'discount' => '119500.01']], 'payments' => []]), 'items.0.discount');
        $this->assertRefused(fn () => $this->issue(['items' => []]), 'items');
        $this->assertRefused(fn () => $this->issue(['client_uuid' => '', 'items' => [['item_id' => $a->id]]]), 'client_uuid');
    }

    public function test_only_in_stock_items_can_be_sold(): void
    {
        $a = $this->piece22();
        $this->issue(['items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500')]);
        $this->assertRefused(fn () => $this->issue(['items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500')]), 'items.0');

        $b = $this->piece22();
        $this->actAs($this->owner);
        \App\Support\Inventory\StockService::reserve($b, by: $this->owner->id);
        $this->assertRefused(fn () => $this->issue(['items' => [['item_id' => $b->id]], 'payments' => $this->cash('119500')]), 'items.0');
    }

    // ------------------------------------------------------------------ cancellation

    public function test_cancellation_returns_items_and_nets_the_journals_to_zero(): void
    {
        $a = $this->piece22();
        $b = $this->piece21();
        $party = $this->customer();
        $inv = $this->issue(['items' => [['item_id' => $a->id], ['item_id' => $b->id]], 'party_id' => $party->id, 'payments' => $this->cash('100000')]);

        $this->actAs($this->owner);
        $done = InvoiceService::cancel($inv, 'customer changed mind', $this->owner);

        $this->assertSame(Invoice::CANCELLED, $done->status);
        $this->assertNotNull($done->cancel_journal_id);
        foreach ([$a, $b] as $item) {
            $this->assertSame(Item::IN_STOCK, Item::withoutGlobalScopes()->find($item->id)->status);
        }
        foreach ([T::CASH_IN_HAND, T::ACCOUNTS_RECEIVABLE, T::SALES_GOLD_JEWELLERY, T::MAKING_CHARGE_INCOME] as $key) {
            $net = Decimal::of($this->moneyOn($inv->journal_id, $key, 'debit'))->sub($this->moneyOn($inv->journal_id, $key, 'credit'))
                ->add($this->moneyOn($done->cancel_journal_id, $key, 'debit'))->sub($this->moneyOn($done->cancel_journal_id, $key, 'credit'));
            $this->assertTrue($net->isZero(), "{$key} nets to {$net}");
        }
        foreach ([T::GOLD_SOLD, T::FINISHED_JEWELLERY_GOLD] as $key) {
            $net = Decimal::of($this->fineOn($inv->journal_id, $key, 'in'))->sub($this->fineOn($inv->journal_id, $key, 'out'))
                ->add($this->fineOn($done->cancel_journal_id, $key, 'in'))->sub($this->fineOn($done->cancel_journal_id, $key, 'out'));
            $this->assertTrue($net->isZero(), "{$key} nets to {$net}");
        }
        $this->assertTrue($this->ledger()->partyBalances(PartyRef::customer($party->id))->moneyBalance($this->acc(T::ACCOUNTS_RECEIVABLE))->isZero());

        $this->assertRefused(fn () => InvoiceService::cancel($done, 'again', $this->owner), 'invoice');
        $this->assertRefused(fn () => InvoiceService::cancel($done, '   ', $this->owner), 'reason');

        // the returned pieces can be sold again on a new invoice
        $again = $this->issue(['items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500')]);
        $this->assertSame(Invoice::POSTED, $again->status);
    }

    public function test_cancel_must_come_from_the_issuing_branch(): void
    {
        $branch = $this->createBranch($this->shop);
        $a = $this->piece22();
        $inv = $this->issue(['items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500')]);
        $this->actAs($this->owner, $branch);
        $this->assertRefused(fn () => InvoiceService::cancel($inv, 'wrong place', $this->owner), 'invoice');
    }

    // ------------------------------------------------------------------ immutability

    public function test_invoices_lines_and_payments_are_immutable_in_the_model_and_the_database(): void
    {
        $a = $this->piece22();
        $inv = $this->issue(['items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500')]);
        $line = InvoiceLine::where('invoice_id', $inv->id)->first();
        $pay = InvoicePayment::where('invoice_id', $inv->id)->first();

        foreach ([fn () => $inv->update(['grand_total' => '1']), fn () => $inv->delete(), fn () => $line->update(['line_total' => '1']),
            fn () => $line->delete(), fn () => $pay->update(['amount' => '1']), fn () => $pay->delete()] as $i => $attempt) {
            try {
                $attempt();
                $this->fail("model attempt {$i} succeeded");
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        $raw = [
            fn () => DB::table('invoices')->where('id', $inv->id)->update(['grand_total' => '1.00', 'paid_total' => '1.00']),
            fn () => DB::table('invoices')->where('id', $inv->id)->update(['party_id' => 99]),
            fn () => DB::table('invoices')->where('id', $inv->id)->update(['number' => 'X']),
            fn () => DB::table('invoices')->where('id', $inv->id)->update(['status' => 'cancelled']),           // cancel without its columns
            // a complete, otherwise legal cancellation that ALSO rewrites an amount or the customer
            fn () => DB::table('invoices')->where('id', $inv->id)->update(['status' => 'cancelled', 'cancel_journal_id' => $inv->journal_id,
                'cancelled_at' => now(), 'cancelled_by' => $this->owner->id, 'cancel_reason' => 'x', 'grand_total' => '1.00', 'paid_total' => '1.00']),
            fn () => DB::table('invoices')->where('id', $inv->id)->update(['status' => 'cancelled', 'cancel_journal_id' => $inv->journal_id,
                'cancelled_at' => now(), 'cancelled_by' => $this->owner->id, 'cancel_reason' => 'x', 'party_id' => 42]),
            fn () => DB::table('invoices')->where('id', $inv->id)->update(['journal_id' => null]),
            fn () => DB::table('invoices')->where('id', $inv->id)->delete(),
            fn () => DB::table('invoice_lines')->where('id', $line->id)->update(['fine_weight' => '1']),
            fn () => DB::table('invoice_lines')->where('id', $line->id)->delete(),
            fn () => DB::table('invoice_payments')->where('id', $pay->id)->update(['amount' => '2']),
            fn () => DB::table('invoice_payments')->where('id', $pay->id)->delete(),
        ];
        foreach ($raw as $i => $attempt) {
            try {
                $attempt();
                $this->fail("raw attempt {$i} succeeded");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        // after cancellation nothing at all can change
        $this->actAs($this->owner);
        $done = InvoiceService::cancel($inv, 'test', $this->owner);
        $this->expectException(QueryException::class);
        DB::table('invoices')->where('id', $done->id)->update(['cancel_reason' => 'changed']);
    }

    public function test_the_database_refuses_unbalanced_totals(): void
    {
        $a = $this->piece22();
        $inv = $this->issue(['items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500')]);
        $row = (array) DB::table('invoices')->where('id', $inv->id)->first();
        unset($row['id']);
        $row = ['number' => 'Z-1', 'client_uuid' => 'z-1', 'journal_id' => null, 'paid_total' => '100.00', 'due_total' => '100.00'] + $row;

        $this->expectException(QueryException::class);
        DB::table('invoices')->insert($row);
    }

    // ------------------------------------------------------------------ numbering

    public function test_numbers_are_gapless_per_branch_and_a_rolled_back_invoice_gives_its_number_back(): void
    {
        $a = $this->piece22();
        $b = $this->piece22();
        $c = $this->piece22();
        $first = $this->issue(['items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500')]);

        InvoiceService::$afterJournal = fn () => throw new RuntimeException('boom after journal');
        try {
            $this->issue(['items' => [['item_id' => $b->id]], 'payments' => $this->cash('119500')]);
            $this->fail('no failure');
        } catch (RuntimeException) {
        }
        InvoiceService::$afterJournal = null;

        $second = $this->issue(['items' => [['item_id' => $c->id]], 'payments' => $this->cash('119500')]);
        $this->assertSame('INV-'.$this->shop->id.'-000001', $first->number);
        $this->assertSame('INV-'.$this->shop->id.'-000002', $second->number);

        // a branch has its own sequence; the prefix comes from the setting
        $branch = $this->createBranch($this->shop);
        $this->setShop($this->shop, ['invoicing' => ['number_prefix' => 'ab-c']]);
        $this->approveRates($this->owner, $this->shop, ['22K' => '118000']);
        $d = $this->piece22(at: $branch);
        $inBranch = $this->issue(['items' => [['item_id' => $d->id]], 'payments' => $this->cash('119500')], at: $branch);
        $this->assertSame('ABC-'.$branch->id.'-000001', $inBranch->number);
        $this->assertSame($branch->id, $inBranch->shop_id);
    }

    public function test_a_failure_after_the_journal_leaves_nothing_behind(): void
    {
        $a = $this->piece22();
        $before = ['journals' => DB::table('journals')->count(), 'audit' => DB::table('audit_logs')->count(), 'moves' => DB::table('stock_movements')->count()];
        InvoiceService::$afterJournal = fn () => throw new RuntimeException('boom');
        try {
            $this->issue(['items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500')]);
            $this->fail('no failure');
        } catch (RuntimeException) {
        }

        $this->assertSame(0, DB::table('invoices')->count());
        $this->assertSame(0, DB::table('invoice_lines')->count());
        $this->assertSame(0, DB::table('invoice_payments')->count());
        $this->assertSame($before['journals'], DB::table('journals')->count());
        $this->assertSame($before['moves'], DB::table('stock_movements')->count());
        $this->assertSame($before['audit'], DB::table('audit_logs')->count());
        $this->assertSame(Item::IN_STOCK, Item::withoutGlobalScopes()->find($a->id)->status);
    }

    // ------------------------------------------------------------------ audit

    public function test_issue_and_cancel_each_write_a_sensitive_audit_row(): void
    {
        $a = $this->piece22();
        $inv = $this->issue(['items' => [['item_id' => $a->id]], 'payments' => $this->cash('119500')]);
        $this->actAs($this->owner);
        InvoiceService::cancel($inv, 'audit me', $this->owner);

        $issue = ActivityLog::withoutGlobalScopes()->where('action', 'sales.invoice.issue')->sole();
        $cancel = ActivityLog::withoutGlobalScopes()->where('action', 'sales.invoice.cancel')->sole();
        $this->assertTrue((bool) $issue->sensitive);
        $this->assertTrue((bool) $cancel->sensitive);
        $this->assertSame($inv->number, $issue->meta['number']);
        $this->assertSame('119500.00', $issue->meta['grand_total']);
        $this->assertSame('audit me', $cancel->meta['reason']);
        $this->assertArrayNotHasKey('cost_price', $issue->meta);
        Tenancy::clear();
    }
}
