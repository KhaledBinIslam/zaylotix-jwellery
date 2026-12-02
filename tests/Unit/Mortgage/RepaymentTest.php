<?php

namespace Tests\Unit\Mortgage;

use App\Support\Mortgage\AllocationOrder;
use App\Support\Mortgage\EventType;
use App\Support\Mortgage\ExtensionEvent;
use App\Support\Mortgage\InvalidEventException;
use App\Support\Mortgage\MortgageException;
use App\Support\Mortgage\MortgageStatus;
use App\Support\Mortgage\OverpaymentException;
use App\Support\Mortgage\PaymentEvent;
use App\Support\Mortgage\PrincipalIncreaseEvent;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Payments, how they are split, overpayment, and redemption.
 *
 * Unless stated: 50000 at 2% a month (thirty-day), 1 Jan 2026. On 15 Feb (day 45) 1500.00 of interest is due.
 */
class RepaymentTest extends MortgageTestCase
{
    // ------------------------------------------------------------------ allocation order

    public function test_interest_first_a_partial_payment_pays_interest_only(): void
    {
        // due on day 45: 50000×2×45/3000 = 1500.00 ; pay 1000.00 -> all interest ; 500.00 interest still due
        $account = self::account(events: [PaymentEvent::on('2026-02-15', '1000')]);

        $s = $account->statement('2026-02-15');

        $this->assertBalances($s, '50000.00', '1500.00', '1000.00', '500.00', '50500.00');
        $this->assertSame('0.00', self::money($s->principalPaid));

        $entry = $s->entries[0];
        $this->assertSame(EventType::Payment, $entry->type);
        $this->assertSame('1000.00', self::money($entry->interestPaid));
        $this->assertSame('0.00', self::money($entry->principalPaid));
        $this->assertSame('0.00', self::money($entry->unallocated));
        $this->assertSame('50000.00', self::money($entry->principalAfter));
        $this->assertSame('500.00', self::money($entry->interestDueAfter));
        $this->assertSame(AllocationOrder::InterestFirst, $entry->allocation);
    }

    public function test_principal_first_a_partial_payment_reduces_principal_only(): void
    {
        // pay 1000.00 -> all principal: 49000.00 left ; the 1500.00 interest is untouched ; payable 49000 + 1500
        $account = self::account(self::policy(allocation: AllocationOrder::PrincipalFirst), events: [PaymentEvent::on('2026-02-15', '1000')]);

        $s = $account->statement('2026-02-15');

        $this->assertBalances($s, '49000.00', '1500.00', '0.00', '1500.00', '50500.00');
        $this->assertSame('1000.00', self::money($s->principalPaid));
        $this->assertSame(AllocationOrder::PrincipalFirst, $s->entries[0]->allocation);
    }

    public static function fourThousandOnDay45(): array
    {
        // 4000.00 paid on 15 Feb, then looked at on 2 Mar (15 more days)
        return [
            // interest first: 1500.00 interest + 2500.00 principal -> 47500.00 ; 15d @47500 = 47500×2×15/3000 = 475.00
            // accrued 1500 + 475 = 1975.00 ; paid 1500.00 ; due 475.00 ; payable 47500 + 475 = 47975.00
            'interest first' => [AllocationOrder::InterestFirst, '1500.00', '2500.00', '47500.00', '1975.00', '475.00', '47975.00'],
            // principal first: 4000.00 principal -> 46000.00, no interest paid ; 15d @46000 = 46000×2×15/3000 = 460.00
            // accrued 1500 + 460 = 1960.00 ; paid 0.00 ; due 1960.00 ; payable 46000 + 1960 = 47960.00
            'principal first' => [AllocationOrder::PrincipalFirst, '0.00', '4000.00', '46000.00', '1960.00', '1960.00', '47960.00'],
        ];
    }

    #[DataProvider('fourThousandOnDay45')]
    public function test_the_two_allocation_orders_diverge_afterwards(AllocationOrder $order, string $interestPart, string $principalPart, string $principal, string $accrued, string $due, string $payable): void
    {
        $account = self::account(self::policy(allocation: $order), events: [PaymentEvent::on('2026-02-15', '4000')]);

        $entry = $account->statement('2026-02-15')->entries[0];
        $this->assertSame($interestPart, self::money($entry->interestPaid));
        $this->assertSame($principalPart, self::money($entry->principalPaid));

        $this->assertBalances($account->statement('2026-03-02'), $principal, $accrued, $interestPart, $due, $payable);
    }

    public function test_a_single_payment_can_override_the_policys_allocation_order(): void
    {
        $interestFirstPolicy = self::account(self::policy(allocation: AllocationOrder::InterestFirst), events: [
            PaymentEvent::on('2026-02-15', '4000', AllocationOrder::PrincipalFirst),
        ])->statement('2026-02-15');
        $principalFirstPolicy = self::account(self::policy(allocation: AllocationOrder::PrincipalFirst), events: [
            PaymentEvent::on('2026-02-15', '4000', AllocationOrder::InterestFirst),
        ])->statement('2026-02-15');

        // override to principal first under an interest-first policy: 4000 principal, no interest
        $this->assertSame('4000.00', self::money($interestFirstPolicy->entries[0]->principalPaid));
        $this->assertSame('0.00', self::money($interestFirstPolicy->entries[0]->interestPaid));
        $this->assertSame(AllocationOrder::PrincipalFirst, $interestFirstPolicy->entries[0]->allocation);

        // override to interest first under a principal-first policy: 1500 interest, 2500 principal
        $this->assertSame('1500.00', self::money($principalFirstPolicy->entries[0]->interestPaid));
        $this->assertSame('2500.00', self::money($principalFirstPolicy->entries[0]->principalPaid));
    }

    public function test_a_payment_exactly_equal_to_the_interest_due_clears_interest_and_nothing_else(): void
    {
        // 1500.00 due on day 45 ; pay exactly that
        $account = self::account(events: [PaymentEvent::on('2026-02-15', '1500')]);

        $s = $account->statement('2026-02-15');

        $this->assertBalances($s, '50000.00', '1500.00', '1500.00', '0.00', '50000.00');
        $this->assertSame('0.00', self::money($s->principalPaid));
        $this->assertNotSame(MortgageStatus::Redeemed, $s->status);
        $this->assertCount(1, $s->segments, 'an interest-only payment does not split the accrual segment');
    }

    public function test_one_paisa_more_than_the_interest_due_starts_reducing_principal(): void
    {
        // 1500.01 -> 1500.00 interest + 0.01 principal
        $s = self::account(events: [PaymentEvent::on('2026-02-15', '1500.01')])->statement('2026-02-15');

        $this->assertSame('0.01', self::money($s->principalPaid));
        $this->assertSame('49999.99', self::money($s->principalOutstanding));
        $this->assertSame('0.00', self::money($s->interestDue));
    }

    // ------------------------------------------------------------------ overpayment is rejected, never kept

    public function test_a_payment_larger_than_the_total_payable_is_rejected(): void
    {
        // payable on day 45 = 50000 + 1500.00 = 51500.00 ; 51500.01 is one paisa too much
        try {
            self::account(events: [PaymentEvent::on('2026-02-15', '51500.01')]);
            $this->fail('an overpayment must be rejected');
        } catch (OverpaymentException $e) {
            $this->assertSame('51500.01', $e->attempted->toString());
            $this->assertSame('51500', $e->maximumPayable->toString());
            $this->assertSame('2026-02-15', $e->date->format('Y-m-d'));
            $this->assertStringContainsString('51500.01', $e->getMessage());
        }
    }

    public function test_the_maximum_is_the_payable_on_that_very_date(): void
    {
        // 51500 is exactly payable on day 45 ...
        $this->assertTrue(self::account(events: [PaymentEvent::on('2026-02-15', '51500')])->statement('2026-02-15')->isRedeemed());

        // ... but on day 44 only 50000 + 50000×2×44/3000 (= 1466.667 -> 1466.67) = 51466.67 is owed
        try {
            self::account(events: [PaymentEvent::on('2026-02-14', '51500')]);
            $this->fail('51500 exceeds the 51466.67 payable on 14 Feb');
        } catch (OverpaymentException $e) {
            $this->assertSame('51466.67', self::money($e->maximumPayable));
        }
    }

    public function test_an_overpayment_is_caught_when_the_event_is_added_not_later(): void
    {
        $account = self::account();

        $this->expectException(OverpaymentException::class);
        $account->withEvent(PaymentEvent::on('2026-02-15', '999999'));
    }

    public function test_an_overpayment_can_be_caught_as_a_mortgage_exception(): void
    {
        // on the start date nothing has accrued, so 50000.01 is one paisa more than the 50000 owed
        $this->expectException(MortgageException::class);
        self::account(events: [PaymentEvent::on('2026-01-01', '50000.01')]);
    }

    public function test_an_unallocated_remainder_never_exists(): void
    {
        // every payment is fully allocated: interest + principal == amount, unallocated is exactly zero
        $account = self::account(events: [
            PaymentEvent::on('2026-02-15', '4000'),
            PaymentEvent::on('2026-03-02', '300.25', AllocationOrder::PrincipalFirst),
            PaymentEvent::on('2026-04-01', '1111.11'),
        ]);

        foreach ($account->statement('2026-04-01')->entries as $entry) {
            $this->assertSame(EventType::Payment, $entry->type);
            $this->assertTrue($entry->interestPaid->add($entry->principalPaid)->eq($entry->amount));
            $this->assertTrue($entry->unallocated->isZero());
        }
    }

    // ------------------------------------------------------------------ malformed payments

    public static function badAmounts(): array
    {
        return [
            'zero' => ['0'],
            'negative' => ['-100'],
            'a float' => [100.5],
            'text' => ['fifty'],
        ];
    }

    #[DataProvider('badAmounts')]
    public function test_a_payment_must_be_a_positive_exact_amount(mixed $amount): void
    {
        $this->expectException(InvalidArgumentException::class);
        PaymentEvent::on('2026-02-15', $amount);
    }

    public function test_a_payment_with_sub_paisa_precision_is_rejected(): void
    {
        $this->expectException(InvalidEventException::class);
        self::account(events: [PaymentEvent::on('2026-02-15', '100.005')]);
    }

    public function test_a_top_up_with_sub_paisa_precision_is_rejected(): void
    {
        $this->expectException(InvalidEventException::class);
        self::account(events: [PrincipalIncreaseEvent::on('2026-02-15', '10.001')]);
    }

    public function test_events_on_one_day_are_applied_in_list_order(): void
    {
        // 1000 principal, day 0. Paying 1500 first is an overpayment (payable is 1000)...
        $policy = self::policy();
        try {
            self::account($policy, principal: '1000', events: [
                PaymentEvent::on('2026-01-01', '1500'),
                PrincipalIncreaseEvent::on('2026-01-01', '1000'),
            ]);
            $this->fail('payment-then-top-up must overpay');
        } catch (OverpaymentException $e) {
            $this->assertSame('1000', $e->maximumPayable->toString());
        }

        // ... but after the top-up (payable 2000) the same payment is fine and leaves 500.
        $s = self::account($policy, principal: '1000', events: [
            PrincipalIncreaseEvent::on('2026-01-01', '1000'),
            PaymentEvent::on('2026-01-01', '1500'),
        ])->statement('2026-01-01');

        $this->assertSame('500.00', self::money($s->principalOutstanding));
    }

    // ------------------------------------------------------------------ redemption

    public function test_redemption_amount_is_principal_plus_interest_due(): void
    {
        // day 45: 50000 + 1500 = 51500.00 ; after paying 1000 of interest: 50000 + 500 = 50500.00 ; on day 0: just the principal
        $account = self::account();

        $this->assertSame('51500.00', self::money($account->redemptionAmount('2026-02-15')));
        $this->assertSame('50000.00', self::money($account->redemptionAmount('2026-01-01')));
        $this->assertSame('50500.00', self::money($account->withEvent(PaymentEvent::on('2026-02-15', '1000'))->redemptionAmount('2026-02-15')));
    }

    public function test_paying_the_redemption_amount_leaves_everything_at_zero_and_the_account_redeemed(): void
    {
        $account = self::account();
        $amount = $account->redemptionAmount('2026-02-15');

        $redeemed = $account->withEvent(PaymentEvent::on('2026-02-15', $amount));
        $s = $redeemed->statement('2026-02-15');

        $this->assertBalances($s, '0.00', '1500.00', '1500.00', '0.00', '0.00');
        $this->assertSame('50000.00', self::money($s->principalPaid));
        $this->assertSame(MortgageStatus::Redeemed, $s->status);
        $this->assertTrue($s->isRedeemed());
        $this->assertSame('2026-02-15', $s->redeemedOn->format('Y-m-d'));
        $this->assertSame('0.00', self::money($redeemed->redemptionAmount('2026-02-15')));
    }

    public static function everyAllocation(): array
    {
        return [
            'interest first' => [AllocationOrder::InterestFirst],
            'principal first' => [AllocationOrder::PrincipalFirst],
        ];
    }

    #[DataProvider('everyAllocation')]
    public function test_the_redemption_payment_settles_both_buckets_whatever_the_allocation_order(AllocationOrder $order): void
    {
        $s = self::account(self::policy(allocation: $order), events: [PaymentEvent::on('2026-02-15', '51500')])->statement('2026-02-15');

        $this->assertSame('1500.00', self::money($s->entries[0]->interestPaid));
        $this->assertSame('50000.00', self::money($s->entries[0]->principalPaid));
        $this->assertSame(MortgageStatus::Redeemed, $s->status);
    }

    public function test_a_redeemed_account_stays_redeemed_and_frozen(): void
    {
        $account = self::account(events: [PaymentEvent::on('2026-02-15', '51500')]);

        $before = $account->statement('2026-02-14');
        $on = $account->statement('2026-02-15');
        $later = $account->statement('2026-06-01');

        // the day before, the loan was still open: 44 days = 50000×2×44/3000 = 1466.67
        $this->assertSame(MortgageStatus::Active, $before->status);
        $this->assertBalances($before, '50000.00', '1466.67', '0.00', '1466.67', '51466.67');
        $this->assertNull($before->redeemedOn);

        // on and after the payment date: nothing more accrues, days elapsed are frozen at the redemption date
        $this->assertBalances($later, '0.00', '1500.00', '1500.00', '0.00', '0.00');
        $this->assertSame(MortgageStatus::Redeemed, $later->status);
        $this->assertSame(45, $on->daysElapsed);
        $this->assertSame(45, $later->daysElapsed);
        $this->assertSame('0.00', self::money($account->redemptionAmount('2026-06-01')));
    }

    public function test_redeeming_after_partial_payments(): void
    {
        // 4000 paid on 15 Feb (interest first): 1500.00 interest, 2500.00 principal. On 2 Mar: 15d @47500 = 475.00 interest, payable 47975.00.
        $account = self::account(events: [PaymentEvent::on('2026-02-15', '4000')]);
        $amount = $account->redemptionAmount('2026-03-02');
        $this->assertSame('47975.00', self::money($amount));

        $s = $account->withEvent(PaymentEvent::on('2026-03-02', $amount))->statement('2026-03-02');

        // interest paid 1500 + 475 = 1975.00 ; principal paid 2500 + 47500 = 50000.00
        $this->assertBalances($s, '0.00', '1975.00', '1975.00', '0.00', '0.00');
        $this->assertSame('50000.00', self::money($s->principalPaid));
        $this->assertTrue($s->isRedeemed());
    }

    public function test_clearing_the_principal_first_leaves_the_account_open_until_the_interest_is_paid_too(): void
    {
        // all 50000 principal repaid on 31 Jan (day 30) with 1000.00 interest unpaid -> open, owing 1000.00
        // paying that 1000.00 on 2 Mar settles everything -> redeemed on that date
        $open = self::account(events: [PaymentEvent::on('2026-01-31', '50000', AllocationOrder::PrincipalFirst)]);
        $this->assertNotSame(MortgageStatus::Redeemed, $open->statement('2026-03-02')->status);
        $this->assertSame('1000.00', self::money($open->redemptionAmount('2026-03-02')));

        $closed = $open->withEvent(PaymentEvent::on('2026-03-02', '1000'))->statement('2026-03-02');

        $this->assertBalances($closed, '0.00', '1000.00', '1000.00', '0.00', '0.00');
        $this->assertSame(MortgageStatus::Redeemed, $closed->status);
        $this->assertSame('2026-03-02', $closed->redeemedOn->format('Y-m-d'));
    }

    public static function eventsAfterRedemption(): array
    {
        return [
            'a payment' => [fn () => PaymentEvent::on('2026-03-01', '1')],
            'a top-up' => [fn () => PrincipalIncreaseEvent::on('2026-03-01', '1000')],
            'an extension' => [fn () => ExtensionEvent::on('2026-03-01', '2026-12-31')],
        ];
    }

    #[DataProvider('eventsAfterRedemption')]
    public function test_nothing_can_be_recorded_after_redemption(\Closure $makeEvent): void
    {
        $redeemed = self::account(events: [PaymentEvent::on('2026-02-15', '51500')]);

        $this->expectException(InvalidEventException::class);
        $redeemed->withEvent($makeEvent());
    }
}
