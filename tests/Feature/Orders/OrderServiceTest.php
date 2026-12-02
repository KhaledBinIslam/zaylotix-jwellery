<?php

namespace Tests\Feature\Orders;

use App\Models\CustomOrder;
use App\Models\CustomOrderPayment;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Journal;
use App\Support\Orders\OrderService;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class OrderServiceTest extends OrdersTestCase
{
    // ------------------------------------------------------------------ create / estimate

    public function test_create_snapshots_the_estimate_from_the_rate_book_and_numbers_gaplessly(): void
    {
        $o = $this->order();
        $this->assertSame(CustomOrder::OPEN, $o->status);
        $this->assertSame('CO-'.$this->shop->id.'-000001', $o->number);
        $this->assertSame('22K', $o->purity_code);
        $this->assertSame('118000.00', (string) $o->rate_per_bhori);
        $this->assertSame('101165.98', (string) $o->estimate_min);
        $this->assertSame('121399.18', (string) $o->estimate_max);
        $this->assertSame('10.00000', (string) $o->weight_min);
        $this->assertSame('CO-'.$this->shop->id.'-000002', $this->order()->number);
        $this->assertSame(0, DB::table('journals')->where('source_type', 'custom_order')->count(), 'creating an order posts nothing');
    }

    public function test_estimate_is_null_without_purity_or_rate_and_nothing_is_invented(): void
    {
        $o = $this->order(['purity_id' => null, 'weight_min' => null, 'weight_max' => null]);
        $this->assertNull($o->estimate_min);
        $this->assertNull($o->rate_per_bhori);
        // 18K has no approved rate in the fixtures
        $o2 = $this->order(['purity_id' => $this->purityId($this->shop, '18K')]);
        $this->assertSame('18K', $o2->purity_code);
        $this->assertNull($o2->estimate_max);
    }

    public function test_weight_input_arrays_are_accepted_and_floats_and_bad_ranges_refused(): void
    {
        $o = $this->order(['weight_min' => ['mode' => 'gram', 'gram' => '11.664'], 'weight_max' => '']);
        $this->assertSame('11.66400', (string) $o->weight_min);
        $this->assertSame('118000.00', (string) $o->estimate_min);   // exactly one bhori
        $this->assertNull($o->weight_max);

        foreach ([['weight_min' => 10.5], ['weight_min' => '13', 'weight_max' => '12'], ['weight_min' => '-1'], ['purity_id' => null]] as $bad) {
            try {
                $this->order($bad);
                $this->fail('accepted '.json_encode($bad));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_create_validates_customer_dates_and_is_idempotent(): void
    {
        $uuid = (string) Str::uuid();
        $a = $this->order(['client_uuid' => $uuid]);
        $b = $this->order(['client_uuid' => $uuid, 'description' => 'other']);
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, CustomOrder::withoutGlobalScopes()->count());

        Tenancy::set($this->shop->id);
        $supplier = \App\Models\Party::create(['name' => 'Mahajan', 'phone' => '01799999999', 'is_supplier' => true, 'is_active' => true]);
        foreach ([['party_id' => $supplier->id], ['description' => ' '], ['order_date' => '2026-06-02'], ['promised_date' => '2026-05-01'], ['order_date' => '2026-02-30']] as $bad) {
            try {
                $this->order($bad);
                $this->fail('accepted '.json_encode($bad));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ------------------------------------------------------------------ advance

    public function test_advance_posts_dr_method_cr_customer_advances_and_is_idempotent(): void
    {
        $o = $this->order();
        $uuid = (string) Str::uuid();
        $p1 = $this->advance($o, '50000', 'cash', over: ['client_uuid' => $uuid]);
        $again = $this->advance($o, '50000', 'cash', over: ['client_uuid' => $uuid]);
        $this->assertSame($p1->id, $again->id);
        $p2 = $this->advance($o, '20000.50', 'bkash');

        $this->assertSame('50000.00', $this->moneyOn($p1->journal_id, 'cash_in_hand', 'debit'));
        $this->assertSame('50000.00', $this->moneyOn($p1->journal_id, 'customer_advances', 'credit'));
        $this->assertSame('20000.50', $this->moneyOn($p2->journal_id, 'bkash', 'debit'));
        $this->assertSame('20000.50', $this->moneyOn($p2->journal_id, 'customer_advances', 'credit'));
        $this->assertBalanced($p1->journal_id);
        $this->assertBalanced($p2->journal_id);
        $this->assertSame(2, CustomOrderPayment::withoutGlobalScopes()->count());

        $this->assertSame('70000.50', OrderService::outstandingAdvance($o->fresh()));
        $this->assertSame('70000.50', $this->customerAdvance());
        $journal = $this->ledger()->find($p1->journal_id);
        $this->assertSame($this->shop->id, (int) DB::table('journals')->where('id', $p1->journal_id)->value('branch_id'));
        $this->assertNotNull($journal);
    }

    public function test_advance_refuses_floats_zero_bad_method_and_future_dates(): void
    {
        $o = $this->order();
        foreach ([['amount' => 100.5], ['amount' => '0'], ['amount' => '1.234'], ['method' => 'card'], ['date' => '2026-06-02'], ['date' => '2026-05-29']] as $bad) {
            try {
                $this->advance($o, '100', 'cash', over: $bad);
                $this->fail('accepted '.json_encode($bad));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, CustomOrderPayment::withoutGlobalScopes()->count());
    }

    public function test_an_advance_at_another_branch_books_to_the_acting_branch(): void
    {
        $branch = $this->createBranch($this->shop);
        $o = $this->order();
        $p = $this->advance($o, '1000', 'cash', null, $branch);
        $this->assertSame($branch->id, (int) $p->shop_id);
        $this->assertSame($branch->id, (int) DB::table('journals')->where('id', $p->journal_id)->value('branch_id'));
    }

    // ------------------------------------------------------------------ deliver

    public function test_deliver_issues_the_sale_through_invoice_service_with_the_advance_applied(): void
    {
        $o = $this->order();
        $this->advance($o, '50000', 'cash');
        $this->advance($o, '20000', 'bkash');
        $piece = $this->piece22();
        $this->ready($o);
        $done = $this->deliver($o, [['item_id' => $piece->id]], [['method' => 'cash', 'amount' => '49500']]);

        $this->assertSame(CustomOrder::DELIVERED, $done->status);
        $inv = Invoice::withoutGlobalScopes()->findOrFail($done->invoice_id);
        $this->assertSame('119500.00', (string) $inv->grand_total);
        $this->assertSame('119500.00', (string) $inv->paid_total);
        $this->assertSame('0.00', (string) $inv->due_total);
        $this->assertSame($this->customer->id, (int) $inv->party_id);
        $this->assertSame('70000.00', (string) $done->advance_applied);
        // the invoice journal spends the advance: Dr customer_advances 70,000 + Dr cash 49,500 = Cr sales 119,500
        $this->assertSame('70000.00', $this->moneyOn($inv->journal_id, 'customer_advances', 'debit'));
        $this->assertSame('49500.00', $this->moneyOn($inv->journal_id, 'cash_in_hand', 'debit'));
        $this->assertBalanced($inv->journal_id);
        $this->assertSame(Item::SOLD, $piece->fresh()->status);

        $this->assertSame('0.00', $this->customerAdvance());
        $pos = OrderService::advancePosition($done->fresh());
        $this->assertSame(['70000.00', '0.00', '70000.00', '0.00', '0.00'], [$pos['received'], $pos['refunded'], $pos['applied'], $pos['outstanding'], $pos['left_with_customer']]);
        $this->assertSame('99500.00', $this->moneyBalance('cash_in_hand'));   // 50,000 + 49,500
    }

    public function test_an_advance_larger_than_the_sale_stays_with_the_customer(): void
    {
        $o = $this->order();
        $this->advance($o, '150000', 'bank');
        $piece = $this->piece22();
        $this->ready($o);
        $done = $this->deliver($o, [['item_id' => $piece->id]]);
        $this->assertSame('119500.00', (string) $done->advance_applied);
        $this->assertSame('30500.00', OrderService::advancePosition($done->fresh())['left_with_customer']);
        $this->assertSame('0.00', OrderService::outstandingAdvance($done->fresh()));
        $this->assertSame('30500.00', $this->customerAdvance());
    }

    public function test_a_balance_due_at_delivery_goes_to_receivable_and_needs_sales_credit(): void
    {
        $o = $this->order();
        $this->advance($o, '100000', 'cash');
        $piece = $this->piece22();
        $this->ready($o);

        $clerk = $this->createStaff($this->shop, ['orders.view', 'orders.manage', 'pos.sell']);
        try {
            $this->deliver($o, [['item_id' => $piece->id]], [], $clerk);
            $this->fail('due without sales.credit');
        } catch (ValidationException) {
            $this->assertSame(CustomOrder::READY, $o->fresh()->status);
        }
        $done = $this->deliver($o, [['item_id' => $piece->id]]);
        $inv = Invoice::withoutGlobalScopes()->find($done->invoice_id);
        $this->assertSame('19500.00', (string) $inv->due_total);
        $this->assertSame('19500.00', $this->moneyOn($inv->journal_id, 'accounts_receivable', 'debit'));
    }

    public function test_deliver_refuses_a_manual_advance_payment_and_needs_pos_sell(): void
    {
        $o = $this->order();
        $this->advance($o, '1000', 'cash');
        $piece = $this->piece22();
        $this->ready($o);
        try {
            $this->deliver($o, [['item_id' => $piece->id]], [['method' => 'advance', 'amount' => '1000']]);
            $this->fail('manual advance accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payments.0.method', $e->errors());
        }
        $noSell = $this->createStaff($this->shop, ['orders.view', 'orders.manage']);
        $this->expectException(ValidationException::class);
        $this->deliver($o, [['item_id' => $piece->id]], [['method' => 'cash', 'amount' => '118500']], $noSell);
    }

    public function test_deliver_is_idempotent(): void
    {
        $o = $this->order();
        $piece = $this->piece22();
        $this->ready($o);
        $uuid = (string) Str::uuid();
        $a = $this->deliver($o, [['item_id' => $piece->id]], [['method' => 'cash', 'amount' => '119500']], over: ['client_uuid' => $uuid]);
        $b = $this->deliver($o, [['item_id' => $piece->id]], [['method' => 'cash', 'amount' => '119500']], over: ['client_uuid' => $uuid]);
        $this->assertSame($a->invoice_id, $b->invoice_id);
        $this->assertSame(1, Invoice::withoutGlobalScopes()->count());
    }

    // ------------------------------------------------------------------ cancel

    public function test_cancel_refunds_the_held_advance_by_a_refund_payment(): void
    {
        $o = $this->order();
        $this->advance($o, '50000', 'cash');
        $this->advance($o, '5000', 'nagad');
        $c = $this->cancelOrder($o, ['reason' => 'Customer changed mind', 'refund_method' => 'bank']);

        $this->assertSame(CustomOrder::CANCELLED, $c->status);
        $this->assertSame('55000.00', $this->moneyOn($c->cancel_journal_id, 'customer_advances', 'debit'));
        $this->assertSame('55000.00', $this->moneyOn($c->cancel_journal_id, 'bank', 'credit'));
        $this->assertBalanced($c->cancel_journal_id);
        $refund = CustomOrderPayment::withoutGlobalScopes()->where('kind', 'refund')->sole();
        $this->assertSame('55000.00', (string) $refund->amount);
        $this->assertSame('0.00', $this->customerAdvance());
        $this->assertSame('0.00', OrderService::outstandingAdvance($c->fresh()));
        $this->assertSame('55000.00', OrderService::advancePosition($c->fresh())['refunded']);
        // the advance journals stand; nothing was reversed
        $this->assertSame(0, DB::table('journals')->whereNotNull('reversal_of_id')->count());
    }

    public function test_cancel_needs_a_refund_method_when_an_advance_is_held_but_not_without(): void
    {
        $o = $this->order();
        $this->advance($o, '100', 'cash');
        try {
            $this->cancelOrder($o, ['reason' => 'x']);
            $this->fail('no refund method');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('refund_method', $e->errors());
        }
        $plain = $this->order();
        $c = $this->cancelOrder($plain, ['reason' => 'mistake']);
        $this->assertNull($c->cancel_journal_id);
        $this->assertSame(CustomOrder::CANCELLED, $c->status);
    }

    public function test_cancel_refuses_to_refund_an_advance_already_spent_on_another_sale(): void
    {
        $o = $this->order();
        $this->advance($o, '50000', 'cash');
        // the customer spends the advance at the POS on an unrelated sale
        $this->issue(['party_id' => $this->customer->id, 'items' => [['item_id' => $this->piece22()->id]], 'payments' => [['method' => 'advance', 'amount' => '50000'], ['method' => 'cash', 'amount' => '69500']]]);
        try {
            $this->cancelOrder($o, ['reason' => 'x', 'refund_method' => 'cash']);
            $this->fail('refunded a spent advance');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('refund_method', $e->errors());
        }
        $this->assertSame(CustomOrder::OPEN, $o->fresh()->status);
    }

    // ------------------------------------------------------------------ state machine

    public function test_illegal_transitions_are_refused(): void
    {
        $o = $this->order();
        $piece = $this->piece22();
        $refused = function (callable $f, string $what) {
            try {
                $f();
                $this->fail($what);
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        };
        $refused(fn () => $this->deliver($o, [['item_id' => $piece->id]], [['method' => 'cash', 'amount' => '119500']]), 'deliver an open order');
        $this->ready($o);
        $this->assertSame(CustomOrder::READY, $this->ready($o)->status, 'ready twice is a no-op');
        $refused(fn () => $this->cancelOrder($o, ['reason' => 'x']), 'cancel a ready order');
        $this->advance($o, '1000', 'cash');   // an advance may still come in while ready
        $this->deliver($o, [['item_id' => $piece->id]], [['method' => 'cash', 'amount' => '118500']]);
        $refused(fn () => $this->advance($o, '1', 'cash'), 'advance on a delivered order');
        $refused(fn () => $this->cancelOrder($o, ['reason' => 'x']), 'cancel a delivered order');
        $refused(fn () => $this->ready($o), 'ready a delivered order');

        $c = $this->cancelOrder($this->order(), ['reason' => 'x']);
        $refused(fn () => $this->ready($c), 'ready a cancelled order');
        $refused(fn () => $this->advance($c, '1', 'cash'), 'advance on a cancelled order');
    }

    public function test_ready_deliver_and_cancel_only_from_the_orders_own_branch(): void
    {
        $branch = $this->createBranch($this->shop);
        $o = $this->order();
        $this->actAs($this->owner, $branch);
        $this->expectException(ValidationException::class);
        OrderService::markReady($o->fresh(), ['date' => '2026-06-01'], $this->owner);
    }

    // ------------------------------------------------------------------ permissions / isolation

    public function test_service_rechecks_permissions(): void
    {
        $viewer = $this->createStaff($this->shop, ['orders.view']);
        foreach ([
            fn () => $this->order([], $viewer),
            fn () => $this->advance($this->order(), '100', 'cash', $viewer),
            fn () => $this->ready($this->order(), $viewer),
            fn () => $this->cancelOrder($this->order(), ['reason' => 'x'], $viewer),
        ] as $i => $f) {
            try {
                $f();
                $this->fail("call {$i} allowed");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('order', $e->errors());
            }
        }
    }

    public function test_tenant_isolation_both_ways(): void
    {
        [$other, $otherOwner] = $this->salesBusiness();
        $this->grantFeature($other, 'custom_orders');
        $mine = $this->order();

        // another business cannot use my customer, nor see my order
        $this->actAs($otherOwner, $other);
        $this->assertNull(CustomOrder::find($mine->id));
        try {
            OrderService::create($this->orderInput(['purity_id' => $this->purityId($other, '22K')]), $otherOwner);
            $this->fail('foreign customer accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('party_id', $e->errors());
        }
        // and the reverse: my business cannot see theirs
        Tenancy::set($other->id);
        $theirCustomer = \App\Models\Party::create(['name' => 'Karim', 'phone' => '01712121212', 'is_customer' => true, 'is_active' => true]);
        $theirs = OrderService::create($this->orderInput(['purity_id' => $this->purityId($other, '22K')], $theirCustomer), $otherOwner);
        $this->actAs($this->owner);
        $this->assertNull(CustomOrder::find($theirs->id));
        $this->assertSame('CO-'.$other->id.'-000001', $theirs->number);
        // a work order of another business cannot be linked
        try {
            $this->order(['work_order_id' => 999999]);
            $this->fail('unknown work order accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('work_order_id', $e->errors());
        }
    }

    // ------------------------------------------------------------------ atomicity

    public function test_a_failure_after_the_advance_journal_leaves_nothing(): void
    {
        $o = $this->order();
        $journals = DB::table('journals')->count();
        OrderService::$afterJournal = fn () => throw new RuntimeException('boom');
        try {
            $this->advance($o, '1000', 'cash');
            $this->fail('no exception');
        } catch (RuntimeException) {
        }
        $this->assertSame($journals, DB::table('journals')->count());
        $this->assertSame(0, CustomOrderPayment::withoutGlobalScopes()->count());
    }

    public function test_a_failure_after_the_invoice_leaves_the_order_ready_and_the_piece_in_stock(): void
    {
        $o = $this->order();
        $this->advance($o, '1000', 'cash');
        $piece = $this->piece22();
        $this->ready($o);
        OrderService::$afterJournal = fn () => throw new RuntimeException('boom');
        try {
            $this->deliver($o, [['item_id' => $piece->id]], [['method' => 'cash', 'amount' => '118500']]);
            $this->fail('no exception');
        } catch (RuntimeException) {
        }
        $this->assertSame(0, Invoice::withoutGlobalScopes()->count());
        $this->assertSame(CustomOrder::READY, $o->fresh()->status);
        $this->assertSame(Item::IN_STOCK, $piece->fresh()->status);
        $this->assertSame('1000.00', $this->customerAdvance());
    }

    public function test_a_failure_after_the_refund_journal_leaves_the_order_open(): void
    {
        $o = $this->order();
        $this->advance($o, '1000', 'cash');
        $journals = DB::table('journals')->count();
        OrderService::$afterJournal = fn () => throw new RuntimeException('boom');
        try {
            $this->cancelOrder($o, ['reason' => 'x', 'refund_method' => 'cash']);
            $this->fail('no exception');
        } catch (RuntimeException) {
        }
        $this->assertSame($journals, DB::table('journals')->count());
        $this->assertSame(CustomOrder::OPEN, $o->fresh()->status);
        $this->assertSame(0, CustomOrderPayment::withoutGlobalScopes()->where('kind', 'refund')->count());
    }

    // ------------------------------------------------------------------ immutability (triggers, raw SQL)

    public function test_rows_are_immutable_even_for_raw_sql(): void
    {
        $o = $this->order();
        $p = $this->advance($o, '1000', 'cash');
        $c = $this->cancelOrder($this->order(), ['reason' => 'x']);
        $attempts = [
            fn () => DB::table('custom_orders')->where('id', $o->id)->update(['description' => 'changed']),
            fn () => DB::table('custom_orders')->where('id', $o->id)->update(['estimate_max' => '1.00']),
            fn () => DB::table('custom_orders')->where('id', $o->id)->update(['status' => 'delivered']),           // skips ready
            fn () => DB::table('custom_orders')->where('id', $c->id)->update(['status' => 'open']),                  // back from cancelled
            fn () => DB::table('custom_orders')->where('id', $o->id)->delete(),
            fn () => DB::table('custom_order_payments')->where('id', $p->id)->update(['amount' => '1.00']),
            fn () => DB::table('custom_order_payments')->where('id', $p->id)->delete(),
            fn () => DB::table('custom_order_payments')->insert(['custom_order_id' => $c->id, 'shop_id' => $this->shop->id, 'business_id' => $this->shop->id, 'party_id' => $c->party_id,
                'kind' => 'advance', 'paid_on' => '2026-06-01', 'method' => 'cash', 'amount' => '5', 'client_uuid' => 'raw', 'journal_id' => $p->journal_id, 'created_by' => $this->owner->id]),
        ];
        foreach ($attempts as $i => $f) {
            try {
                $f();
                $this->fail("raw write {$i} went through");
            } catch (\Illuminate\Database\QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('Bala 2 pcs, flower design', $o->fresh()->description);

        $this->expectException(\LogicException::class);
        $o->fresh()->forceFill(['description' => 'x'])->save();
    }
}
