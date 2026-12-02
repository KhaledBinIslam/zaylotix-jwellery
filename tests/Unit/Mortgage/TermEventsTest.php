<?php

namespace Tests\Unit\Mortgage;

use App\Support\Mortgage\AllocationOrder;
use App\Support\Mortgage\EventType;
use App\Support\Mortgage\ExtensionEvent;
use App\Support\Mortgage\InterestMethod;
use App\Support\Mortgage\InvalidEventException;
use App\Support\Mortgage\MortgageStatus;
use App\Support\Mortgage\PaymentEvent;
use App\Support\Mortgage\PrincipalIncreaseEvent;
use App\Support\Mortgage\RenewalEvent;
use App\Support\Mortgage\Statement;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Renewal, extension and top-up. Unless stated: 50000 @2% a month (thirty-day), 1 Jan 2026 -> 1 Jul 2026.
 */
class TermEventsTest extends MortgageTestCase
{
    /** Everything that is money, as strings, so two statements can be compared for financial identity. */
    private static function financials(Statement $s): array
    {
        return [
            'principalOutstanding' => self::money($s->principalOutstanding),
            'interestAccrued' => self::money($s->interestAccrued),
            'minimumChargeAdjustment' => self::money($s->minimumChargeAdjustment),
            'interestPaid' => self::money($s->interestPaid),
            'interestDue' => self::money($s->interestDue),
            'totalPayableToRedeem' => self::money($s->totalPayableToRedeem),
            'principalPaid' => self::money($s->principalPaid),
            'segments' => array_map(fn ($seg) => $seg->toArray(2), $s->segments),
        ];
    }

    // ------------------------------------------------------------------ renewal

    public function test_a_flat_renewal_starts_a_new_term_based_on_the_principal_then_outstanding(): void
    {
        // flat 50000; 20000 repaid (principal first) on 31 Jan, ignored by flat. Renewed on 2 Mar (day 60) to 2 Sep.
        //   1 Jan -> 2 Mar: 60d @50000 = 50000×2×60/3000 = 2000.00     (the flat base up to the renewal)
        //   2 Mar -> 1 Apr: 30d @30000 = 30000×2×30/3000 =  600.00     (re-based to the 30000 outstanding)
        //   accrued 2600.00 ; payable 30000 + 2600 = 32600.00 ; without the renewal: 90d @50000 = 3000.00
        $policy = self::policy(method: InterestMethod::FlatOnOriginal);
        $events = [PaymentEvent::on('2026-01-31', '20000', AllocationOrder::PrincipalFirst)];
        $renewed = self::account($policy, events: [...$events, RenewalEvent::on('2026-03-02', '2026-09-02')]);
        $notRenewed = self::account($policy, events: $events);

        $s = $renewed->statement('2026-04-01');

        $this->assertBalances($s, '30000.00', '2600.00', '0.00', '2600.00', '32600.00');
        $this->assertCount(2, $s->segments);
        $this->assertSame([60, '50000.00', '2000.00'], [$s->segments[0]->days, self::money($s->segments[0]->base), self::money($s->segments[0]->interest)]);
        $this->assertSame([30, '30000.00', '600.00'], [$s->segments[1]->days, self::money($s->segments[1]->base), self::money($s->segments[1]->interest)]);
        $this->assertSame(1, $s->renewalCount);
        $this->assertSame('2026-03-02', $s->termStartDate->format('Y-m-d'));
        $this->assertSame('2026-09-02', $s->maturityDate->format('Y-m-d'));

        $this->assertSame('3000.00', self::money($notRenewed->statement('2026-04-01')->interestAccrued));
    }

    public static function methodsUnaffectedByARenewal(): array
    {
        return [
            // simple: 30d @50000 = 1000.00 ; 31 Jan -> 1 Apr = 60d @30000 = 30000×2×60/3000 = 1200.00 ; 2200.00 with or without the renewal
            'simple' => [InterestMethod::SimpleOnOutstanding, '2200.00'],
            // fixed 1000 a month: 90 days × 1000/30 = 3000.00 with or without the renewal
            'fixed' => [InterestMethod::FixedPerMonth, '3000.00'],
        ];
    }

    #[DataProvider('methodsUnaffectedByARenewal')]
    public function test_a_renewal_moves_no_money_under_simple_or_fixed(InterestMethod $method, string $accrued): void
    {
        $policy = self::policy(method: $method);
        $events = [PaymentEvent::on('2026-01-31', '20000', AllocationOrder::PrincipalFirst)];

        $without = self::account($policy, events: $events)->statement('2026-04-01');
        $with = self::account($policy, events: [...$events, RenewalEvent::on('2026-03-02', '2026-09-02')])->statement('2026-04-01');

        $this->assertSame($accrued, self::money($with->interestAccrued));
        $this->assertSame(self::financials($without), self::financials($with));
        $this->assertSame(1, $with->renewalCount);
        $this->assertSame(0, $without->renewalCount);
    }

    public function test_unpaid_interest_is_carried_forward_not_added_to_the_principal(): void
    {
        // no payments for 60 days: 2000.00 interest unpaid. Renewing (interest not settled) leaves it exactly where it is.
        $account = self::account(events: [RenewalEvent::on('2026-03-02', '2026-09-02')]);

        $s = $account->statement('2026-03-02');

        $this->assertBalances($s, '50000.00', '2000.00', '0.00', '2000.00', '52000.00');
        $entry = $s->entries[0];
        $this->assertSame(EventType::Renewal, $entry->type);
        $this->assertSame('0.00', self::money($entry->amount));
        $this->assertSame('50000.00', self::money($entry->principalAfter));
        $this->assertSame('2000.00', self::money($entry->interestDueAfter));
        $this->assertSame('2026-09-02', $entry->maturityAfter->format('Y-m-d'));
    }

    public function test_a_renewal_that_declares_the_interest_settled_is_refused_while_interest_is_due(): void
    {
        $this->expectException(InvalidEventException::class);
        $this->expectExceptionMessage('2000');
        self::account(events: [RenewalEvent::on('2026-03-02', '2026-09-02', interestSettled: true)]);
    }

    public function test_a_settled_renewal_is_accepted_once_the_interest_has_been_paid(): void
    {
        // 2000.00 due on 2 Mar: pay exactly that, then renew declaring it settled
        $account = self::account(events: [
            PaymentEvent::on('2026-03-02', '2000'),
            RenewalEvent::on('2026-03-02', '2026-09-02', interestSettled: true),
        ]);

        $s = $account->statement('2026-03-02');

        $this->assertBalances($s, '50000.00', '2000.00', '2000.00', '0.00', '50000.00');
        $this->assertSame(1, $s->renewalCount);
    }

    public function test_the_same_settled_renewal_is_refused_if_it_comes_before_the_payment(): void
    {
        $this->expectException(InvalidEventException::class);
        self::account(events: [
            RenewalEvent::on('2026-03-02', '2026-09-02', interestSettled: true),
            PaymentEvent::on('2026-03-02', '2000'),
        ]);
    }

    public function test_renewals_stack_and_the_latest_defines_the_term(): void
    {
        $account = self::account(events: [
            RenewalEvent::on('2026-03-02', '2026-09-02'),
            RenewalEvent::on('2026-09-02', '2027-03-02'),
        ]);

        $s = $account->statement('2026-10-01');

        $this->assertSame(2, $s->renewalCount);
        $this->assertSame('2026-09-02', $s->termStartDate->format('Y-m-d'));
        $this->assertSame('2027-03-02', $s->maturityDate->format('Y-m-d'));
        $this->assertSame('2026-01-01', $s->startDate->format('Y-m-d'));
    }

    // ------------------------------------------------------------------ extension

    public static function everyMethod(): array
    {
        return [
            'simple' => [InterestMethod::SimpleOnOutstanding],
            'flat' => [InterestMethod::FlatOnOriginal],
            'fixed' => [InterestMethod::FixedPerMonth],
        ];
    }

    #[DataProvider('everyMethod')]
    public function test_an_extension_changes_the_date_and_nothing_financial(InterestMethod $method): void
    {
        // maturity 1 Mar ; on 20 Feb 1000 of interest is paid, then the maturity is pushed to 1 Jun
        $policy = self::policy(method: $method);
        $history = [PaymentEvent::on('2026-02-10', '1000')];
        $plain = self::account($policy, maturity: '2026-03-01', events: $history);
        $extended = $plain->withEvent(ExtensionEvent::on('2026-02-20', '2026-06-01'));

        $a = $plain->statement('2026-03-02');
        $b = $extended->statement('2026-03-02');

        $this->assertSame(self::financials($a), self::financials($b), 'not a paisa may differ');
        $this->assertSame(MortgageStatus::Overdue, $a->status);
        $this->assertSame(MortgageStatus::Active, $b->status);
        $this->assertSame('2026-03-01', $a->maturityDate->format('Y-m-d'));
        $this->assertSame('2026-06-01', $b->maturityDate->format('Y-m-d'));
        $this->assertSame($a->daysElapsed, $b->daysElapsed);
        $this->assertSame(0, $b->renewalCount, 'an extension is not a new term');
        $this->assertSame('2026-01-01', $b->termStartDate->format('Y-m-d'));
        $this->assertCount(count($a->entries) + 1, $b->entries);
    }

    public function test_an_extension_with_no_other_activity_still_accrues_the_same_hand_computed_interest(): void
    {
        // 1 Jan -> 2 Mar = 60 days: 50000×2×60/3000 = 2000.00
        $s = self::account(maturity: '2026-03-01', events: [ExtensionEvent::on('2026-02-20', '2026-06-01')])->statement('2026-03-02');

        $this->assertBalances($s, '50000.00', '2000.00', '0.00', '2000.00', '52000.00');
        $this->assertCount(1, $s->segments, 'an extension does not cut the accrual segment');
    }

    public function test_an_extension_must_move_maturity_later(): void
    {
        // same date
        $this->assertRejected(fn () => self::account(maturity: '2026-03-01', events: [ExtensionEvent::on('2026-02-20', '2026-03-01')]));
        // earlier than the maturity in force (but still after the extension date, so the event itself is well-formed)
        $this->assertRejected(fn () => self::account(maturity: '2026-03-01', events: [ExtensionEvent::on('2026-02-10', '2026-02-25')]));
        // measured against a renewed maturity, not the original one
        $this->assertRejected(fn () => self::account(maturity: '2026-03-01', events: [
            RenewalEvent::on('2026-03-02', '2026-09-02'),
            ExtensionEvent::on('2026-03-05', '2026-08-01'),
        ]));
    }

    private function assertRejected(\Closure $build): void
    {
        try {
            $build();
            $this->fail('expected an InvalidEventException');
        } catch (InvalidEventException $e) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_the_new_maturity_must_be_after_the_event_date_for_extensions_and_renewals(): void
    {
        foreach ([
            fn () => ExtensionEvent::on('2026-03-01', '2026-03-01'),
            fn () => ExtensionEvent::on('2026-03-01', '2026-02-01'),
            fn () => RenewalEvent::on('2026-03-01', '2026-03-01'),
            fn () => RenewalEvent::on('2026-03-01', '2026-02-01'),
        ] as $make) {
            try {
                $make();
                $this->fail('expected an InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ------------------------------------------------------------------ top-up

    public function test_the_principal_identity_holds_with_top_ups_and_repayments(): void
    {
        // 50000 + 10000 (31 Jan) − 5000 (15 Feb, principal first) = 55000
        $account = self::account(events: [
            PrincipalIncreaseEvent::on('2026-01-31', '10000'),
            PaymentEvent::on('2026-02-15', '5000', AllocationOrder::PrincipalFirst),
        ]);

        $s = $account->statement('2026-03-02');

        $this->assertSame('50000.00', self::money($s->originalPrincipal));
        $this->assertSame('10000.00', self::money($s->principalIncreases));
        $this->assertSame('5000.00', self::money($s->principalPaid));
        $this->assertSame('0.00', self::money($s->interestCapitalised));
        $this->assertSame('55000.00', self::money($s->principalOutstanding));

        $topUp = $s->entries[0];
        $this->assertSame(EventType::PrincipalIncrease, $topUp->type);
        $this->assertSame('10000.00', self::money($topUp->amount));
        $this->assertSame('60000.00', self::money($topUp->principalAfter));
    }

    public function test_a_top_up_raises_the_amount_payable_to_redeem(): void
    {
        // 31 Jan: 30d @50000 = 1000.00 interest due ; +10000 lent -> redeem on that day = 60000 + 1000 = 61000.00
        $account = self::account(events: [PrincipalIncreaseEvent::on('2026-01-31', '10000')]);

        $this->assertSame('61000.00', self::money($account->redemptionAmount('2026-01-31')));
    }
}
