<?php

namespace Tests\Unit\Mortgage;

use App\Support\Mortgage\AccrualSegment;
use App\Support\Mortgage\AllocationOrder;
use App\Support\Mortgage\EventType;
use App\Support\Mortgage\ExtensionEvent;
use App\Support\Mortgage\InterestPolicy;
use App\Support\Mortgage\InvalidEventException;
use App\Support\Mortgage\LedgerEntry;
use App\Support\Mortgage\MortgageAccount;
use App\Support\Mortgage\MortgageEventFactory;
use App\Support\Mortgage\PaymentEvent;
use App\Support\Mortgage\PrincipalIncreaseEvent;
use App\Support\Mortgage\RenewalEvent;
use App\Support\Mortgage\ScheduleRow;
use App\Support\Mortgage\Statement;
use DateTimeImmutable;
use DateTimeZone;
use Error;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionProperty;

/**
 * Input validation, immutability, determinism and (de)serialisation of the account and its events.
 */
class AccountContractTest extends MortgageTestCase
{
    // ------------------------------------------------------------------ account definition

    public static function badPrincipals(): array
    {
        return [
            'zero' => ['0'],
            'negative' => ['-100'],
            'a float' => [50000.5],
            'more decimals than the policy allows' => ['50000.001'],
            'text' => ['fifty thousand'],
        ];
    }

    #[DataProvider('badPrincipals')]
    public function test_the_principal_must_be_a_positive_exact_amount(mixed $principal): void
    {
        $this->expectException(InvalidArgumentException::class);
        new MortgageAccount($principal, '2026-01-01', '2026-07-01', self::policy());
    }

    public function test_the_principal_may_have_as_many_decimals_as_the_policys_scale(): void
    {
        $account = new MortgageAccount('50000.125', '2026-01-01', '2026-07-01', self::policy(roundingScale: 3));

        $this->assertSame('50000.125', $account->principal()->toString());
    }

    public static function badMaturities(): array
    {
        return [
            'the same day as the start' => ['2026-01-01'],
            'before the start' => ['2025-12-31'],
        ];
    }

    #[DataProvider('badMaturities')]
    public function test_maturity_must_be_after_the_start(string $maturity): void
    {
        $this->expectException(InvalidArgumentException::class);
        new MortgageAccount('50000', '2026-01-01', $maturity, self::policy());
    }

    public function test_impossible_calendar_dates_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new MortgageAccount('50000', '2026-02-30', '2026-07-01', self::policy());
    }

    public function test_date_objects_are_accepted_wherever_a_date_is(): void
    {
        $dhaka = new DateTimeZone('Asia/Dhaka');
        $account = new MortgageAccount('50000', new DateTimeImmutable('2026-01-01 23:30:00', $dhaka), new DateTimeImmutable('2026-07-01 00:10:00', $dhaka), self::policy(), [
            PaymentEvent::on(new DateTimeImmutable('2026-02-15 08:00:00', $dhaka), '1000'),
        ]);

        // the same loan as the string version: 45 days = 1500.00, 1000.00 of it paid
        $s = $account->statement(new DateTimeImmutable('2026-02-15 18:45:00', $dhaka));

        $this->assertBalances($s, '50000.00', '1500.00', '1000.00', '500.00', '50500.00');
        $this->assertSame('2026-01-01', $account->startDate()->format('Y-m-d'));
        $this->assertSame('2026-07-01', $account->initialMaturityDate()->format('Y-m-d'));
    }

    // ------------------------------------------------------------------ the event list

    public function test_events_must_not_go_back_in_time(): void
    {
        $this->expectException(InvalidEventException::class);
        $this->expectExceptionMessage('out of chronological order');
        self::account(events: [PaymentEvent::on('2026-03-01', '100'), PaymentEvent::on('2026-02-01', '100')]);
    }

    public function test_events_may_share_a_date(): void
    {
        $account = self::account(events: [PaymentEvent::on('2026-03-01', '100'), PaymentEvent::on('2026-03-01', '100')]);

        $this->assertCount(2, $account->statement('2026-03-01')->entries);
    }

    public function test_an_event_before_the_loan_started_is_refused(): void
    {
        $this->expectException(InvalidEventException::class);
        $this->expectExceptionMessage('before the loan start');
        self::account(events: [PrincipalIncreaseEvent::on('2025-12-31', '100')]);
    }

    public function test_only_events_may_be_in_the_event_list(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::account(events: ['a payment, please']);
    }

    public function test_an_event_added_later_must_not_precede_the_last_one(): void
    {
        $account = self::account(events: [PaymentEvent::on('2026-03-01', '100')]);

        $this->expectException(InvalidEventException::class);
        $account->withEvent(PaymentEvent::on('2026-02-01', '100'));
    }

    // ------------------------------------------------------------------ immutability and determinism

    public function test_with_event_returns_a_new_account_and_leaves_the_original_untouched(): void
    {
        $original = self::account();
        $before = $original->statement('2026-03-02')->toArray();

        $changed = $original->withEvent(PaymentEvent::on('2026-02-15', '4000'));

        $this->assertNotSame($original, $changed);
        $this->assertCount(0, $original->events());
        $this->assertCount(1, $changed->events());
        $this->assertSame($before, $original->statement('2026-03-02')->toArray());
        $this->assertNotSame($before, $changed->statement('2026-03-02')->toArray());
    }

    public function test_the_event_list_cannot_be_changed_from_outside(): void
    {
        $account = self::account(events: [PaymentEvent::on('2026-03-01', '100')]);

        $copy = $account->events();
        $copy[] = PaymentEvent::on('2026-03-02', '999999');
        array_shift($copy);

        $this->assertCount(1, $account->events());
        $this->assertSame('100', $account->events()[0]->amount()->toString());
    }

    public static function valueClasses(): array
    {
        return [
            [InterestPolicy::class], [MortgageAccount::class], [Statement::class], [AccrualSegment::class], [LedgerEntry::class], [ScheduleRow::class],
            [PaymentEvent::class], [PrincipalIncreaseEvent::class], [RenewalEvent::class], [ExtensionEvent::class],
        ];
    }

    #[DataProvider('valueClasses')]
    public function test_every_property_of_every_value_class_is_readonly(string $class): void
    {
        foreach ((new ReflectionClass($class))->getProperties() as $property) {
            $this->assertTrue($property->isReadOnly(), "{$class}::\${$property->getName()} must be readonly");
        }
        $this->assertTrue((new ReflectionClass($class))->isFinal(), "{$class} must be final");
    }

    public function test_a_statement_cannot_be_modified(): void
    {
        $s = self::account()->statement('2026-02-15');

        $this->expectException(Error::class);
        $s->interestDue = $s->interestDue->add(1); // @phpstan-ignore-line
    }

    public function test_the_same_question_always_gets_the_same_answer(): void
    {
        $account = self::account(events: [PaymentEvent::on('2026-02-15', '4000'), RenewalEvent::on('2026-03-02', '2026-09-02')]);

        $first = $account->statement('2026-04-01', 7);
        $second = $account->statement('2026-04-01', 7);

        $this->assertEquals($first, $second);
        $this->assertSame(json_encode($first->toArray()), json_encode($second->toArray()));
        $this->assertEquals($account->schedule('2026-03-02'), $account->schedule('2026-03-02'));
        $this->assertTrue($account->redemptionAmount('2026-04-01')->eq($account->redemptionAmount('2026-04-01')));
    }

    public function test_the_order_in_which_questions_are_asked_does_not_matter(): void
    {
        // no hidden state: asking about the future first must not change the answer about the past
        $account = self::account(events: [PaymentEvent::on('2026-02-15', '4000')]);
        $fresh = self::account(events: [PaymentEvent::on('2026-02-15', '4000')]);

        $account->statement('2027-01-01');
        $account->schedule('2026-02-15');

        $this->assertSame($fresh->statement('2026-03-02')->toArray(), $account->statement('2026-03-02')->toArray());
    }

    // ------------------------------------------------------------------ serialisation

    public function test_a_statement_serialises_to_plain_strings(): void
    {
        // 50000 @2%; 4000 paid on 15 Feb (1500.00 interest + 2500.00 principal); looked at on 2 Mar (15 more days @47500 = 475.00)
        // 1 Jul is 181 − 60 = 121 days after 2 Mar
        $account = self::account(events: [PaymentEvent::on('2026-02-15', '4000')]);

        $this->assertSame([
            'as_of' => '2026-03-02',
            'start_date' => '2026-01-01',
            'maturity_date' => '2026-07-01',
            'term_start_date' => '2026-01-01',
            'renewal_count' => 0,
            'original_principal' => '50000.00',
            'principal_increases' => '0.00',
            'interest_capitalised' => '0.00',
            'principal_paid' => '2500.00',
            'principal_outstanding' => '47500.00',
            'interest_accrued' => '1975.00',
            'minimum_charge_adjustment' => '0.00',
            'interest_paid' => '1500.00',
            'interest_due' => '475.00',
            'total_payable_to_redeem' => '47975.00',
            'days_elapsed' => 60,
            'days_to_maturity' => 121,
            'status' => 'active',
            'redeemed_on' => null,
            'segments' => [
                ['from' => '2026-01-01', 'to' => '2026-02-15', 'days' => 45, 'base' => '50000.00', 'interest' => '1500.00'],
                ['from' => '2026-02-15', 'to' => '2026-03-02', 'days' => 15, 'base' => '47500.00', 'interest' => '475.00'],
            ],
            'entries' => [[
                'type' => 'payment',
                'date' => '2026-02-15',
                'amount' => '4000.00',
                'interest_paid' => '1500.00',
                'principal_paid' => '2500.00',
                'unallocated' => '0.00',
                'principal_after' => '47500.00',
                'interest_due_after' => '0.00',
                'maturity_after' => '2026-07-01',
                'allocation' => 'interest_first',
            ]],
        ], $account->statement('2026-03-02')->toArray());
    }

    // ------------------------------------------------------------------ events <-> storage rows

    public static function everyEvent(): array
    {
        return [
            'payment' => [PaymentEvent::on('2026-02-15', '1234.50'), ['type' => 'payment', 'date' => '2026-02-15', 'amount' => '1234.5', 'allocation' => null]],
            'payment with an override' => [PaymentEvent::on('2026-02-15', '10', AllocationOrder::PrincipalFirst), ['type' => 'payment', 'date' => '2026-02-15', 'amount' => '10', 'allocation' => 'principal_first']],
            'principal increase' => [PrincipalIncreaseEvent::on('2026-02-15', '5000'), ['type' => 'principal_increase', 'date' => '2026-02-15', 'amount' => '5000']],
            'renewal' => [RenewalEvent::on('2026-03-02', '2026-09-02'), ['type' => 'renewal', 'date' => '2026-03-02', 'new_maturity' => '2026-09-02', 'interest_settled' => false]],
            'settled renewal' => [RenewalEvent::on('2026-03-02', '2026-09-02', true), ['type' => 'renewal', 'date' => '2026-03-02', 'new_maturity' => '2026-09-02', 'interest_settled' => true]],
            'extension' => [ExtensionEvent::on('2026-03-02', '2026-09-02'), ['type' => 'extension', 'date' => '2026-03-02', 'new_maturity' => '2026-09-02']],
        ];
    }

    #[DataProvider('everyEvent')]
    public function test_events_survive_a_storage_round_trip(object $event, array $row): void
    {
        $this->assertSame($row, $event->toArray());
        $this->assertEquals($event, MortgageEventFactory::fromArray($row));
        $this->assertEquals($event, MortgageEventFactory::fromArray(json_decode(json_encode($row), true)));
    }

    public function test_an_account_rebuilt_from_stored_rows_gives_identical_statements(): void
    {
        $events = [PaymentEvent::on('2026-02-15', '4000'), RenewalEvent::on('2026-03-02', '2026-09-02'), PrincipalIncreaseEvent::on('2026-03-20', '2500.75'), ExtensionEvent::on('2026-04-10', '2026-12-01')];
        $rows = array_map(fn ($e) => $e->toArray(), $events);

        $original = self::account(events: $events);
        $rebuilt = self::account(events: MortgageEventFactory::fromArrays($rows));

        foreach (['2026-02-15', '2026-04-10', '2026-08-01'] as $asOf) {
            $this->assertSame($original->statement($asOf, 7)->toArray(), $rebuilt->statement($asOf, 7)->toArray(), $asOf);
        }
    }

    public static function brokenRows(): array
    {
        return [
            'no type' => [['date' => '2026-02-15', 'amount' => '10']],
            'unknown type' => [['type' => 'refund', 'date' => '2026-02-15', 'amount' => '10']],
            'the engine-only capitalization type cannot be supplied' => [['type' => 'capitalization', 'date' => '2026-02-15', 'amount' => '10']],
            'payment without a date' => [['type' => 'payment', 'amount' => '10']],
            'payment without an amount' => [['type' => 'payment', 'date' => '2026-02-15']],
            'payment with a null amount' => [['type' => 'payment', 'date' => '2026-02-15', 'amount' => null]],
            'payment with a float amount' => [['type' => 'payment', 'date' => '2026-02-15', 'amount' => 10.5]],
            'payment with an unknown allocation' => [['type' => 'payment', 'date' => '2026-02-15', 'amount' => '10', 'allocation' => 'random']],
            'renewal without a new maturity' => [['type' => 'renewal', 'date' => '2026-02-15']],
            'extension without a new maturity' => [['type' => 'extension', 'date' => '2026-02-15']],
            'a settled flag that is not a boolean' => [['type' => 'renewal', 'date' => '2026-02-15', 'new_maturity' => '2026-09-01', 'interest_settled' => 'yes']],
            'a zero payment' => [['type' => 'payment', 'date' => '2026-02-15', 'amount' => '0']],
            'a bad date' => [['type' => 'payment', 'date' => '15/02/2026', 'amount' => '10']],
        ];
    }

    #[DataProvider('brokenRows')]
    public function test_malformed_stored_rows_are_refused(array $row): void
    {
        $this->expectException(InvalidArgumentException::class);
        MortgageEventFactory::fromArray($row);
    }

    public function test_database_style_booleans_are_accepted_for_the_settled_flag(): void
    {
        foreach ([true, 1, '1'] as $truthy) {
            $row = ['type' => 'renewal', 'date' => '2026-03-02', 'new_maturity' => '2026-09-02', 'interest_settled' => $truthy];
            $this->assertTrue(MortgageEventFactory::fromArray($row)->interestSettled());
        }
        foreach ([false, 0, '0'] as $falsy) {
            $row = ['type' => 'renewal', 'date' => '2026-03-02', 'new_maturity' => '2026-09-02', 'interest_settled' => $falsy];
            $this->assertFalse(MortgageEventFactory::fromArray($row)->interestSettled());
        }
    }

    public function test_event_types_report_themselves(): void
    {
        $this->assertSame(EventType::Payment, PaymentEvent::on('2026-02-15', '1')->type());
        $this->assertSame(EventType::PrincipalIncrease, PrincipalIncreaseEvent::on('2026-02-15', '1')->type());
        $this->assertSame(EventType::Renewal, RenewalEvent::on('2026-02-15', '2026-09-01')->type());
        $this->assertSame(EventType::Extension, ExtensionEvent::on('2026-02-15', '2026-09-01')->type());
    }
}
