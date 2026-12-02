<?php

namespace Tests\Unit\Mortgage;

use App\Support\Math\Decimal;
use App\Support\Math\RoundingMode;
use App\Support\Mortgage\AccrualSegment;
use App\Support\Mortgage\AllocationOrder;
use App\Support\Mortgage\Capitalization;
use App\Support\Mortgage\DayCount;
use App\Support\Mortgage\EventType;
use App\Support\Mortgage\ExtensionEvent;
use App\Support\Mortgage\InterestMethod;
use App\Support\Mortgage\InterestPolicy;
use App\Support\Mortgage\LedgerEntry;
use App\Support\Mortgage\MortgageAccount;
use App\Support\Mortgage\MortgageEvent;
use App\Support\Mortgage\MortgageStatus;
use App\Support\Mortgage\OverpaymentException;
use App\Support\Mortgage\PaymentEvent;
use App\Support\Mortgage\PrincipalIncreaseEvent;
use App\Support\Mortgage\RenewalEvent;
use App\Support\Mortgage\Statement;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Whole-account tests: one long hand-computed history, and hundreds of random ones checked
 * against the properties that must hold for ANY history.
 */
class InvariantsTest extends MortgageTestCase
{
    // ===================================================================================
    //  The invariants themselves
    // ===================================================================================

    /**
     * Properties that must hold for every account on every date.
     */
    private function assertInvariants(MortgageAccount $account, Statement $s, string $context, bool $checkRedemption = true): void
    {
        $policy = $account->policy();

        // 1. every taka paid went to exactly one of the two buckets
        $paidIn = Decimal::zero();
        foreach ($account->events() as $event) {
            if ($event instanceof PaymentEvent && $event->date() <= $s->asOf) {
                $paidIn = $paidIn->add($event->amount());
            }
        }
        $this->assertTrue($s->interestPaid->add($s->principalPaid)->eq($paidIn), "{$context}: interestPaid {$s->interestPaid} + principalPaid {$s->principalPaid} != payments {$paidIn}");

        // 2. principal bookkeeping, exactly
        $expectedPrincipal = $s->originalPrincipal->add($s->principalIncreases)->add($s->interestCapitalised)->sub($s->principalPaid);
        $this->assertTrue($s->principalOutstanding->eq($expectedPrincipal), "{$context}: principal {$s->principalOutstanding} != original + increases + capitalised - paid = {$expectedPrincipal}");

        // 3. nothing is ever negative
        foreach (['originalPrincipal', 'principalIncreases', 'interestCapitalised', 'principalPaid', 'principalOutstanding', 'interestAccrued', 'minimumChargeAdjustment', 'interestPaid', 'interestDue', 'totalPayableToRedeem'] as $field) {
            $this->assertFalse($s->{$field}->isNegative(), "{$context}: {$field} is negative ({$s->{$field}})");
        }

        // 4. interest due is EXACTLY accrued - paid - capitalised: the "never negative" clamp must never have had to act
        $this->assertTrue($s->interestDue->eq($s->interestAccrued->sub($s->interestPaid)->sub($s->interestCapitalised)), "{$context}: interestDue {$s->interestDue} != accrued - paid - capitalised");

        // 5. the headline number
        $this->assertTrue($s->totalPayableToRedeem->eq($s->principalOutstanding->add($s->interestDue)), "{$context}: totalPayable");

        // 6. accrued interest is the sum of its rounded segments plus the minimum-charge adjustment
        $segmentSum = array_reduce($s->segments, fn (Decimal $c, AccrualSegment $seg) => $c->add($seg->interest), Decimal::zero());
        $this->assertTrue($s->interestAccrued->eq($segmentSum->add($s->minimumChargeAdjustment)), "{$context}: accrued {$s->interestAccrued} != segments {$segmentSum} + adjustment {$s->minimumChargeAdjustment}");

        // 7. segments are real, ordered stretches of at least one day, and every figure has at most 2 decimals
        $previousEnd = null;
        foreach ($s->segments as $segment) {
            $this->assertGreaterThanOrEqual(1, $segment->days, "{$context}: zero-day segment recorded");
            $this->assertTrue($segment->from < $segment->to, "{$context}: segment from >= to");
            $this->assertSame((int) $segment->from->diff($segment->to)->days, $segment->days, "{$context}: segment days");
            $this->assertTrue($segment->to <= $s->asOf, "{$context}: segment runs past the as-of date");
            if ($previousEnd !== null) {
                $this->assertTrue($segment->from >= $previousEnd, "{$context}: overlapping segments");
            }
            $this->assertLessThanOrEqual($policy->roundingScale, $segment->interest->scale(), "{$context}: segment interest not rounded");
            $previousEnd = $segment->to;
        }
        foreach (['interestAccrued', 'interestPaid', 'interestDue', 'principalOutstanding', 'principalPaid'] as $field) {
            $this->assertLessThanOrEqual($policy->roundingScale, $s->{$field}->scale(), "{$context}: {$field} has stray decimals");
        }

        // 8. the ledger
        $lastDate = null;
        foreach ($s->entries as $entry) {
            /** @var LedgerEntry $entry */
            $this->assertTrue($entry->date <= $s->asOf, "{$context}: entry after as-of");
            if ($lastDate !== null) {
                $this->assertTrue($entry->date >= $lastDate, "{$context}: entries out of order");
            }
            $lastDate = $entry->date;
            $this->assertFalse($entry->principalAfter->isNegative(), "{$context}: principal after an event is negative");
            $this->assertFalse($entry->interestDueAfter->isNegative(), "{$context}: interest due after an event is negative");
            if ($entry->type === EventType::Payment) {
                $this->assertTrue($entry->interestPaid->add($entry->principalPaid)->eq($entry->amount), "{$context}: payment not fully allocated");
                $this->assertTrue($entry->unallocated->isZero(), "{$context}: unallocated money");
            }
        }

        // 9. capitalisation only ever happens when the policy says so
        if ($policy->capitalization === Capitalization::None) {
            $this->assertTrue($s->interestCapitalised->isZero(), "{$context}: capitalised without being asked");
            $this->assertTrue($s->principalOutstanding->lte($s->originalPrincipal->add($s->principalIncreases)), "{$context}: principal exceeds what was lent");
            foreach ($s->entries as $entry) {
                $this->assertNotSame(EventType::Capitalization, $entry->type, "{$context}: capitalisation entry");
            }
        }

        // 10. redeemed means redeemed
        if ($s->status === MortgageStatus::Redeemed) {
            $this->assertTrue($s->principalOutstanding->isZero() && $s->interestDue->isZero() && $s->totalPayableToRedeem->isZero(), "{$context}: redeemed with a balance");
            $this->assertNotNull($s->redeemedOn);
            $this->assertTrue($s->redeemedOn <= $s->asOf);
        } else {
            $this->assertNull($s->redeemedOn);
        }

        // 11. the redemption helper agrees with the statement
        if ($checkRedemption) {
            $this->assertTrue($account->redemptionAmount($s->asOf)->eq($s->totalPayableToRedeem), "{$context}: redemptionAmount");
        }
    }

    // ===================================================================================
    //  Twenty events in one account, worked out by hand
    // ===================================================================================

    /**
     * 100000 at 3.6% a month, thirty-day, simple, interest first, 1 Jan 2026.
     * 3.6% / 3000 = 0.0012 a day, so a base of 1000 earns 1.20 a day and every figure below is exact.
     *
     *   day  date    event                                  principal after   segment closed (days × base × 0.0012)          interest closed
     *    10  11 Jan  E1  pay 3000 (principal first)         97000             10 × 100000 = 120.0 a day                       1200.00
     *    20  21 Jan  E2  top-up 5000                        102000            10 ×  97000 = 116.4 a day                       1164.00  (total 2364.00)
     *    25  26 Jan  E3  pay 2000 (interest first)          102000            interest only, no cut; due was 2364 + 5×122.4 = 2976.00 -> 2000 of it paid
     *    31   1 Feb  E4  extension to 1 May                 102000            no money
     *    31   1 Feb  E5  pay 4710.40 (interest first)       99000             11 × 102000 = 122.4 a day                       1346.40  (total 3710.40); due 3710.40 − 2000 = 1710.40 interest + 3000.00 principal
     *    36   6 Feb  E6  pay 1000 (principal first)         98000              5 ×  99000 = 118.8 a day                        594.00  (total 4304.40)
     *    41  11 Feb  E7  renewal to 1 Jun                   98000             no money (simple: no re-basing)
     *    46  16 Feb  E8  pay 1770 (interest first)          98000             interest only; due = 4304.40 + 10×117.6 − 3710.40 = 1770.00
     *    51  21 Feb  E9  top-up 2000                        100000            15 ×  98000 = 117.6 a day                       1764.00  (total 6068.40)
     *    51  21 Feb  E10 pay 1000 (principal first)         99000             a second cut on the same day: zero days, nothing booked
     *    59   1 Mar  E11 pay 500 (interest first)           99000             interest only
     *    64   6 Mar  E12 pay 4632.40 (interest first)       96000             13 ×  99000 = 118.8 a day                       1544.40  (total 7612.80); due 7612.80 − 5980.40 = 1632.40 interest + 3000.00 principal
     *    69  11 Mar  E13 extension to 1 Jul                 96000             no money
     *    69  11 Mar  E14 pay 1000 (principal first)         95000              5 ×  96000 = 115.2 a day                        576.00  (total 8188.80)
     *    74  16 Mar  E15 top-up 5000                        100000             5 ×  95000 = 114.0 a day                        570.00  (total 8758.80)
     *    79  21 Mar  E16 pay 600 (interest first)           100000            interest only
     *    84  26 Mar  E17 pay 1746 (interest first)          100000            interest only; due = 8758.80 + 10×120 − 8212.80 = 1746.00, so it clears the interest
     *    84  26 Mar  E18 renewal to 26 Sep, interest settled 100000           accepted because no interest is due any more
     *    90   1 Apr  E19 pay 10000 (principal first)         90000            16 × 100000 = 120.0 a day                       1920.00  (total 10678.80)
     *   100  11 Apr  E20 pay 1800 (interest first)           90000            interest only; due = 10678.80 + 10×108 − 9958.80 = 1800.00
     */
    private static function twentyEvents(): array
    {
        return [
            PaymentEvent::on('2026-01-11', '3000', AllocationOrder::PrincipalFirst),
            PrincipalIncreaseEvent::on('2026-01-21', '5000'),
            PaymentEvent::on('2026-01-26', '2000'),
            ExtensionEvent::on('2026-02-01', '2026-05-01'),
            PaymentEvent::on('2026-02-01', '4710.40'),
            PaymentEvent::on('2026-02-06', '1000', AllocationOrder::PrincipalFirst),
            RenewalEvent::on('2026-02-11', '2026-06-01'),
            PaymentEvent::on('2026-02-16', '1770'),
            PrincipalIncreaseEvent::on('2026-02-21', '2000'),
            PaymentEvent::on('2026-02-21', '1000', AllocationOrder::PrincipalFirst),
            PaymentEvent::on('2026-03-01', '500'),
            PaymentEvent::on('2026-03-06', '4632.40'),
            ExtensionEvent::on('2026-03-11', '2026-07-01'),
            PaymentEvent::on('2026-03-11', '1000', AllocationOrder::PrincipalFirst),
            PrincipalIncreaseEvent::on('2026-03-16', '5000'),
            PaymentEvent::on('2026-03-21', '600'),
            PaymentEvent::on('2026-03-26', '1746'),
            RenewalEvent::on('2026-03-26', '2026-09-26', interestSettled: true),
            PaymentEvent::on('2026-04-01', '10000', AllocationOrder::PrincipalFirst),
            PaymentEvent::on('2026-04-11', '1800'),
        ];
    }

    private static function twentyEventAccount(): MortgageAccount
    {
        return self::account(self::policy(monthlyRatePercent: '3.6'), principal: '100000', maturity: '2026-04-01', events: self::twentyEvents());
    }

    public function test_the_twenty_event_account_ends_exactly_where_the_hand_calculation_says(): void
    {
        $this->assertCount(20, self::twentyEvents());

        $s = self::twentyEventAccount()->statement('2026-04-11');

        // principal: 100000 + (5000 + 2000 + 5000) − (3000 + 3000 + 1000 + 1000 + 3000 + 1000 + 10000) = 112000 − 22000 = 90000
        // interest: 11758.80 accrued, 11758.80 paid (2000 + 1710.40 + 1770 + 500 + 1632.40 + 600 + 1746 + 1800)
        $this->assertBalances($s, '90000.00', '11758.80', '11758.80', '0.00', '90000.00');
        $this->assertSame('100000.00', self::money($s->originalPrincipal));
        $this->assertSame('12000.00', self::money($s->principalIncreases));
        $this->assertSame('22000.00', self::money($s->principalPaid));
        $this->assertSame('0.00', self::money($s->interestCapitalised));
        $this->assertSame(100, $s->daysElapsed);

        // 13 payments totalling 3000 + 2000 + 4710.40 + 1000 + 1770 + 1000 + 500 + 4632.40 + 1000 + 600 + 1746 + 10000 + 1800 = 33758.80 = 11758.80 + 22000
        $payments = array_filter($s->entries, fn ($e) => $e->type === EventType::Payment);
        $this->assertCount(13, $payments);
        $this->assertSame('33758.80', self::money(array_reduce($payments, fn ($c, $e) => $c->add($e->amount), Decimal::zero())));

        $this->assertCount(20, $s->entries);
        $this->assertSame(2, $s->renewalCount);
        $this->assertSame('2026-03-26', $s->termStartDate->format('Y-m-d'));
        $this->assertSame('2026-09-26', $s->maturityDate->format('Y-m-d'));
        $this->assertSame(MortgageStatus::Active, $s->status);

        // nine closed segments and the open one, each rounded on its own
        $this->assertSame(
            [[10, '100000.00', '1200.00'], [10, '97000.00', '1164.00'], [11, '102000.00', '1346.40'], [5, '99000.00', '594.00'], [15, '98000.00', '1764.00'],
                [13, '99000.00', '1544.40'], [5, '96000.00', '576.00'], [5, '95000.00', '570.00'], [16, '100000.00', '1920.00'], [10, '90000.00', '1080.00']],
            array_map(fn (AccrualSegment $seg) => [$seg->days, self::money($seg->base), self::money($seg->interest)], $s->segments),
        );
    }

    public function test_the_twenty_event_account_in_the_middle_of_its_life(): void
    {
        $account = self::twentyEventAccount();

        // after E10 (21 Feb, day 51): principal 99000 ; accrued 6068.40 ; paid 2000 + 1710.40 + 1770 = 5480.40 ; due 588.00 ; payable 99588.00
        $this->assertBalances($account->statement('2026-02-21'), '99000.00', '6068.40', '5480.40', '588.00', '99588.00', '21 Feb');

        // after E11 (1 Mar, day 59): 8d @99000 = 950.40 more -> accrued 7018.80 ; paid 5980.40 ; due 1038.40 ; payable 99000 + 1038.40
        $this->assertBalances($account->statement('2026-03-01'), '99000.00', '7018.80', '5980.40', '1038.40', '100038.40', '1 Mar');

        // after E18 (26 Mar, day 84): accrued 8758.80 + 10×120 = 9958.80, all paid
        $this->assertBalances($account->statement('2026-03-26'), '100000.00', '9958.80', '9958.80', '0.00', '100000.00', '26 Mar');

        // the day before E1 (10 Jan is day 9, E1 is on day 10): 9 days of 100000 × 0.0012 = 9 × 120.00 = 1080.00 accrued, nothing paid yet
        $this->assertBalances($account->statement('2026-01-10'), '100000.00', '1080.00', '0.00', '1080.00', '101080.00', '10 Jan');
    }

    public function test_the_twenty_event_account_satisfies_every_invariant_on_every_day(): void
    {
        $account = self::twentyEventAccount();
        $day = new DateTimeImmutable('2026-01-01', new DateTimeZone('UTC'));

        for ($i = 0; $i <= 160; $i++) {
            $date = $day->modify("+{$i} days")->format('Y-m-d');
            $this->assertInvariants($account, $account->statement($date, 7), $date, checkRedemption: $i % 5 === 0);
        }
    }

    // ===================================================================================
    //  Random histories
    // ===================================================================================

    private static function randomPolicy(): InterestPolicy
    {
        $rates = ['0', '1', '1.5', '2', '2.5', '3', '3.6', '4.25'];
        $modes = RoundingMode::cases();

        return new InterestPolicy(
            method: InterestMethod::cases()[mt_rand(0, 2)],
            dayCount: mt_rand(0, 1) === 0 ? DayCount::ThirtyDayMonth : DayCount::Actual365,
            allocation: mt_rand(0, 1) === 0 ? AllocationOrder::InterestFirst : AllocationOrder::PrincipalFirst,
            monthlyRatePercent: $rates[mt_rand(0, count($rates) - 1)],
            fixedMonthlyAmount: mt_rand(100, 5000).'.'.sprintf('%02d', mt_rand(0, 99)),
            minimumChargeDays: [0, 0, 0, 7, 15, 30, 45][mt_rand(0, 6)],
            graceDays: mt_rand(0, 10),
            capitalization: mt_rand(0, 3) === 0 ? Capitalization::Monthly : Capitalization::None,
            roundingScale: 2,
            roundingMode: $modes[mt_rand(0, count($modes) - 1)],
        );
    }

    /** A random but always VALID history, built event by event through withEvent(). */
    private static function randomAccount(): MortgageAccount
    {
        $policy = self::randomPolicy();
        $start = (new DateTimeImmutable('2024-01-01', new DateTimeZone('UTC')))->modify('+'.mt_rand(0, 1100).' days'); // spans leap day 2024-02-29 and month ends
        $maturity = $start->modify('+'.mt_rand(30, 400).' days');
        $account = new MortgageAccount(mt_rand(1000, 500000).'.'.sprintf('%02d', mt_rand(0, 99)), $start, $maturity, $policy);

        $cursor = $start;
        $currentMaturity = $maturity;

        for ($n = mt_rand(0, 9); $n > 0; $n--) {
            $cursor = $cursor->modify('+'.mt_rand(0, 40).' days');
            $now = $account->statement($cursor);
            if ($now->isRedeemed()) {
                break;
            }

            $roll = mt_rand(1, 100);
            if ($roll <= 55) {
                // a payment of 1..100% of what is owed that day (rounded down to the paisa); sometimes the whole lot
                $percent = mt_rand(1, 12) === 1 ? 100 : mt_rand(1, 100);
                $amount = $now->totalPayableToRedeem->mul($percent)->div(100, 2, RoundingMode::Down);
                if (! $amount->isPositive()) {
                    continue;
                }
                $override = [null, null, AllocationOrder::InterestFirst, AllocationOrder::PrincipalFirst][mt_rand(0, 3)];
                $event = PaymentEvent::on($cursor, $amount, $override);
            } elseif ($roll <= 70) {
                $event = PrincipalIncreaseEvent::on($cursor, (string) mt_rand(100, 60000).(mt_rand(0, 1) === 0 ? '' : '.50'));
            } elseif ($roll <= 85) {
                // one renewal in three is "interest settled": clear the interest first, as a shop would, so that it can honestly say so
                $settle = $now->principalOutstanding->isPositive() && mt_rand(0, 2) === 0;
                if ($settle) {
                    // A statement dated on a capitalisation anniversary already shows the interest moved into principal, but a
                    // payment dated that same day is applied BEFORE the capitalisation: so what is due when the payment lands is
                    // the statement's interest due plus whatever was capitalised that day.
                    $due = $now->interestDue;
                    foreach ($now->entries as $entry) {
                        if ($entry->type === EventType::Capitalization && $entry->date->format('Y-m-d') === $cursor->format('Y-m-d')) {
                            $due = $due->add($entry->amount);
                        }
                    }
                    if ($due->isPositive()) {
                        $account = $account->withEvent(PaymentEvent::on($cursor, $due, AllocationOrder::InterestFirst));
                    }
                }
                $currentMaturity = $cursor->modify('+'.mt_rand(30, 365).' days');
                $event = RenewalEvent::on($cursor, $currentMaturity, $settle);
            } else {
                $base = $currentMaturity > $cursor ? $currentMaturity : $cursor;
                $currentMaturity = $base->modify('+'.mt_rand(1, 200).' days');
                $event = ExtensionEvent::on($cursor, $currentMaturity);
            }

            $account = $account->withEvent($event);
        }

        return $account;
    }

    /**
     * The dates worth asking about: the start, around events, around maturity and well beyond —
     * at most 6, spread evenly, always including the first and the last.
     *
     * @return list<string>
     */
    private static function sampleDates(MortgageAccount $account): array
    {
        $dates = [$account->startDate()];
        foreach ($account->events() as $event) {
            $dates[] = $event->date();
            $dates[] = $event->date()->modify('+'.mt_rand(1, 45).' days');
        }
        $dates[] = $account->initialMaturityDate();
        $dates[] = $account->initialMaturityDate()->modify('+'.mt_rand(1, 20).' days');
        $dates[] = $account->startDate()->modify('+'.mt_rand(1, 700).' days');

        usort($dates, fn (DateTimeImmutable $a, DateTimeImmutable $b) => $a <=> $b);
        $unique = array_values(array_unique(array_map(fn ($d) => $d->format('Y-m-d'), $dates)));

        if (count($unique) <= 6) {
            return $unique;
        }

        $picked = [];
        for ($k = 0; $k < 6; $k++) {
            $picked[] = $unique[intdiv($k * (count($unique) - 1), 5)];
        }

        return array_values(array_unique($picked));
    }

    public function test_random_histories_obey_every_invariant(): void
    {
        $coverage = ['histories' => 0, 'events' => 0, 'redeemed' => 0, 'capitalised' => 0, 'minimum' => 0, 'overdue' => 0, 'payments' => 0, 'settledRenewals' => 0, 'schedules' => 0, 'prefixChecks' => 0];
        $methods = [];

        for ($i = 0; $i < 300; $i++) {
            // every history has its own seed, so any failure can be reproduced on its own: mt_srand(20261129 + $i); randomAccount();
            mt_srand(20261129 + $i);
            $account = self::randomAccount();
            $policy = $account->policy();
            $label = "history #{$i} ({$policy->method->value}, {$policy->dayCount->value}, {$policy->allocation->value}, cap {$policy->capitalization->value}, min {$policy->minimumChargeDays}, {$policy->roundingMode->value})";

            $coverage['histories']++;
            $coverage['events'] += count($account->events());
            $methods[$policy->method->value] = true;
            foreach ($account->events() as $event) {
                $coverage['payments'] += $event instanceof PaymentEvent ? 1 : 0;
                $coverage['settledRenewals'] += $event instanceof RenewalEvent && $event->interestSettled() ? 1 : 0;
            }

            $previous = null;
            foreach (self::sampleDates($account) as $k => $date) {
                $s = $account->statement($date, 10);
                $this->assertInvariants($account, $s, "{$label} on {$date}", checkRedemption: $k % 2 === 0);

                $coverage['redeemed'] += $s->isRedeemed() ? 1 : 0;
                $coverage['capitalised'] += $s->interestCapitalised->isPositive() ? 1 : 0;
                $coverage['minimum'] += $s->minimumChargeAdjustment->isPositive() ? 1 : 0;
                $coverage['overdue'] += $s->status === MortgageStatus::Overdue ? 1 : 0;

                // time only moves forward: nothing that has been accrued, paid or capitalised can shrink
                if ($previous !== null) {
                    $this->assertTrue($s->interestAccrued->gte($previous->interestAccrued), "{$label} on {$date}: accrued interest went down");
                    $this->assertTrue($s->interestPaid->gte($previous->interestPaid), "{$label} on {$date}: interest paid went down");
                    $this->assertTrue($s->principalPaid->gte($previous->principalPaid), "{$label} on {$date}: principal paid went down");
                    $this->assertTrue($s->interestCapitalised->gte($previous->interestCapitalised), "{$label} on {$date}: capitalised went down");
                    $this->assertGreaterThanOrEqual($previous->renewalCount, $s->renewalCount);
                }
                $previous = $s;

                // the heavier cross-checks take turns, so every one of them runs on every kind of history
                if ($k % 3 === 0) {
                    // same question, same answer
                    $this->assertEquals($s, $account->statement($date, 10), "{$label} on {$date}: not deterministic");
                } elseif ($k % 3 === 1) {
                    // as-of view: the answer depends only on the events up to that day
                    $this->assertEquals($s, self::untilThen($account, $s)->statement($date, 10), "{$label} on {$date}: later events leaked into the past");
                    $coverage['prefixChecks']++;
                } elseif ($policy->minimumChargeDays === 0) {
                    // the schedule is a projection that adds up to the statement (minimum-charge policies spread nothing, so they are skipped)
                    $truncated = self::untilThen($account, $s);
                    $rows = $truncated->schedule($date);
                    if ($s->isRedeemed()) {
                        $this->assertSame([], $rows, "{$label} on {$date}: a schedule for a redeemed account");
                    }
                    if ($rows !== []) {
                        $coverage['schedules']++;
                        $sum = array_reduce($rows, fn (Decimal $c, $r) => $c->add($r->expectedInterest), Decimal::zero());
                        $atEnd = $truncated->statement(end($rows)->dueDate)->interestAccrued->sub($s->interestAccrued);
                        $this->assertTrue($sum->eq($atEnd), "{$label} on {$date}: schedule {$sum} vs statement {$atEnd}");
                        $this->assertSame($s->maturityDate->format('Y-m-d'), end($rows)->dueDate->format('Y-m-d'));
                        $lastDue = $s->asOf;
                        foreach ($rows as $row) {
                            $this->assertTrue($row->dueDate > $lastDue, "{$label}: schedule not strictly increasing");
                            $this->assertGreaterThanOrEqual(1, $row->days);
                            $lastDue = $row->dueDate;
                        }
                    }
                }
            }

            // paying exactly the redemption amount always redeems; one paisa more is always refused
            $events = $account->events();
            $last = $events === [] ? $account->startDate() : end($events)->date();
            $owed = $account->redemptionAmount($last);
            if ($owed->isPositive()) {
                $redeemed = $account->withEvent(PaymentEvent::on($last, $owed))->statement($last);
                $this->assertTrue($redeemed->isRedeemed(), "{$label}: paying the redemption amount did not redeem");
                $this->assertTrue($redeemed->totalPayableToRedeem->isZero());
                $this->assertTrue($redeemed->principalOutstanding->isZero());
                $this->assertTrue($redeemed->interestDue->isZero());

                try {
                    $account->withEvent(PaymentEvent::on($last, $owed->add('0.01')));
                    $this->fail("{$label}: an overpayment of one paisa was accepted");
                } catch (OverpaymentException) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        // the generator really did exercise the interesting corners (a guard against it quietly degenerating;
        // with the fixed seeds the actual counts are roughly twice these thresholds or more)
        $this->assertSame(300, $coverage['histories']);
        $this->assertSame(3, count($methods), 'all three methods appear');
        $this->assertGreaterThan(600, $coverage['events']);
        $this->assertGreaterThan(300, $coverage['payments']);
        $this->assertGreaterThan(100, $coverage['redeemed'], 'redeemed accounts');
        $this->assertGreaterThan(50, $coverage['capitalised'], 'statements with capitalised interest');
        $this->assertGreaterThan(50, $coverage['minimum'], 'statements inside a minimum-charge window');
        $this->assertGreaterThan(50, $coverage['overdue'], 'overdue statements');
        $this->assertGreaterThan(10, $coverage['settledRenewals'], 'interest-settled renewals');
        $this->assertGreaterThan(60, $coverage['schedules'], 'non-empty schedules checked');
        $this->assertGreaterThan(300, $coverage['prefixChecks'], 'as-of prefix checks');
    }

    /** The same account holding only the events dated on or before the statement's date. */
    private static function untilThen(MortgageAccount $account, Statement $s): MortgageAccount
    {
        $events = array_values(array_filter($account->events(), fn (MortgageEvent $e) => $e->date() <= $s->asOf));

        return new MortgageAccount($account->principal(), $account->startDate(), $account->initialMaturityDate(), $account->policy(), $events);
    }

    public function test_the_random_generator_itself_is_deterministic(): void
    {
        mt_srand(20261129);
        $a = array_map(fn () => self::randomAccount()->statement('2027-06-01')->toArray(), range(1, 5));
        mt_srand(20261129);
        $b = array_map(fn () => self::randomAccount()->statement('2027-06-01')->toArray(), range(1, 5));

        $this->assertSame($a, $b);
    }
}
