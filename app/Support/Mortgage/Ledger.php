<?php

namespace App\Support\Mortgage;

use App\Support\Math\Decimal;
use DateTimeImmutable;

/**
 * The replay engine behind MortgageAccount. INTERNAL: it keeps mutable running state, but that
 * state lives only inside one replay() call and never escapes — MortgageAccount hands out
 * immutable Statements and ScheduleRows built from it.
 *
 * It walks the account's history in date order, one event at a time, keeping:
 *
 *   principal            outstanding principal
 *   flatBase             "original" principal for flat_on_original (opening + top-ups + capitalised,
 *                        re-based to the outstanding principal on renewal, zero when principal is zero)
 *   closedInterest       sum of the already-rounded, already-closed accrual segments
 *   segmentStart         where the OPEN segment began; the open segment's interest is computed on
 *                        demand for any date, so a statement for any day is just "closed + open"
 *
 * The three rules that make the numbers hold together:
 *
 *  1. A segment is closed (and rounded) ONLY when the accrual base changes (see rebase()).
 *  2. Interest never goes backwards: accrued(d) is non-decreasing in d, events do not move it
 *     (closing a segment at an event date books exactly the interest the open segment had
 *     already shown for that date). So "interest paid" can never overtake "interest accrued".
 *  3. Money moves only in payments, top-ups and capitalisation; every other event changes
 *     dates/terms and leaves every balance untouched.
 *
 * @internal
 */
final class Ledger
{
    private Decimal $principal;

    private Decimal $flatBase;

    private Decimal $closedInterest;

    private Decimal $interestPaid;

    private Decimal $interestCapitalised;

    private Decimal $principalPaid;

    private Decimal $principalIncreases;

    private DateTimeImmutable $segmentStart;

    private DateTimeImmutable $maturity;

    private DateTimeImmutable $termStart;

    /** Index (from termStart) of the next monthly anniversary not yet processed. */
    private int $cycle = 1;

    private int $renewals = 0;

    private ?DateTimeImmutable $closedOn = null;

    /** Minimum-charge shortfall, fixed once the minimum window has been passed. */
    private ?Decimal $frozenMinimum = null;

    /** @var list<AccrualSegment> */
    private array $segments = [];

    /** @var list<LedgerEntry> */
    private array $entries = [];

    /** First day NOT covered by the minimum charge: start + minimumChargeDays. */
    private readonly DateTimeImmutable $minimumWindowEnd;

    /** Interest on the OPENING base for minimumChargeDays — the floor for the first window. */
    private readonly Decimal $minimumInterest;

    private function __construct(
        private readonly InterestPolicy $policy,
        private readonly Decimal $originalPrincipal,
        private readonly DateTimeImmutable $start,
        DateTimeImmutable $maturity,
    ) {
        $zero = Decimal::zero();

        $this->principal = $originalPrincipal;
        $this->flatBase = $originalPrincipal;
        $this->closedInterest = $zero;
        $this->interestPaid = $zero;
        $this->interestCapitalised = $zero;
        $this->principalPaid = $zero;
        $this->principalIncreases = $zero;

        $this->segmentStart = $start;
        $this->termStart = $start;
        $this->maturity = $maturity;

        $this->minimumWindowEnd = Dates::addDays($start, $policy->minimumChargeDays);
        $this->minimumInterest = $policy->interestFor(
            $policy->accrualBase($originalPrincipal, $originalPrincipal),
            $policy->minimumChargeDays,
        );
    }

    /**
     * Apply every event dated on or before $asOf, then bring the account up to $asOf.
     *
     * @param  list<MortgageEvent>  $events  already checked to be in date order and not before $start
     *
     * @throws MortgageException when an event cannot be applied (overpayment, event after redemption, ...)
     */
    public static function replay(
        InterestPolicy $policy,
        Decimal $principal,
        DateTimeImmutable $start,
        DateTimeImmutable $maturity,
        array $events,
        DateTimeImmutable $asOf,
    ): self {
        $ledger = new self($policy, $principal, $start, $maturity);

        foreach ($events as $event) {
            if ($event->date() > $asOf) {
                break;
            }

            // Capitalisation anniversaries strictly BEFORE the event date come first; one that falls
            // ON the event date waits until after the day's events, so paying interest on the due
            // date still prevents it being capitalised.
            $ledger->advanceTo($event->date(), false);
            $ledger->apply($event);
        }

        $ledger->advanceTo($asOf, true);
        $ledger->settleMinimum($asOf);

        return $ledger;
    }

    // ------------------------------------------------------------------ results

    public function statement(DateTimeImmutable $asOf, int $dueSoonDays): Statement
    {
        $accrued = $this->accruedAt($asOf);
        $minimum = $this->minimumTopUpAt($asOf);
        $due = $this->interestDueAt($asOf);
        $base = $this->accrualBase();

        $segments = $this->segments;
        $openDays = Dates::daysBetween($this->segmentStart, $asOf);
        if ($openDays > 0 && $base->isPositive()) {
            $segments[] = new AccrualSegment($this->segmentStart, $asOf, $openDays, $base, $this->openInterest($asOf));
        }

        return new Statement(
            asOf: $asOf,
            startDate: $this->start,
            maturityDate: $this->maturity,
            termStartDate: $this->termStart,
            renewalCount: $this->renewals,
            originalPrincipal: $this->originalPrincipal,
            principalIncreases: $this->principalIncreases,
            interestCapitalised: $this->interestCapitalised,
            principalPaid: $this->principalPaid,
            principalOutstanding: $this->principal,
            interestAccrued: $accrued,
            minimumChargeAdjustment: $minimum,
            interestPaid: $this->interestPaid,
            interestDue: $due,
            totalPayableToRedeem: $this->principal->add($due),
            daysElapsed: Dates::daysBetween($this->start, $this->closedOn ?? $asOf),
            daysToMaturity: Dates::daysBetween($asOf, $this->maturity),
            status: $this->statusAt($asOf, $dueSoonDays),
            redeemedOn: $this->closedOn,
            segments: $segments,
            entries: $this->entries,
            scale: $this->policy->roundingScale,
        );
    }

    /**
     * Expected interest per due date from $asOf (the ledger must already be replayed to $asOf)
     * to maturity, assuming no further events. Mutates this working copy as it advances.
     *
     * @return list<ScheduleRow>
     */
    public function project(DateTimeImmutable $asOf): array
    {
        if ($this->closedOn !== null || ! $this->principal->isPositive() || $asOf >= $this->maturity) {
            return [];
        }

        // Due dates: every monthly anniversary of the term start after $asOf up to maturity,
        // plus maturity itself when it is not an anniversary.
        $k = $this->cycle;
        while (Dates::addMonthsClamped($this->termStart, $k) <= $asOf) {
            $k++;
        }
        $dueDates = [];
        while (($due = Dates::addMonthsClamped($this->termStart, $k)) <= $this->maturity) {
            $dueDates[] = $due;
            $k++;
        }
        if ($dueDates === [] || end($dueDates) != $this->maturity) {
            $dueDates[] = $this->maturity;
        }

        $rows = [];
        $periodStart = $asOf;
        $baselineRaw = $this->rawAt($asOf);
        $previousRaw = $baselineRaw;

        foreach ($dueDates as $dueDate) {
            $capitalisedBefore = $this->interestCapitalised;
            $this->advanceTo($dueDate, true);
            $raw = $this->rawAt($dueDate);

            $rows[] = new ScheduleRow(
                dueDate: $dueDate,
                periodStart: $periodStart,
                days: Dates::daysBetween($periodStart, $dueDate),
                expectedInterest: $raw->sub($previousRaw),
                cumulativeInterest: $raw->sub($baselineRaw),
                capitalised: $this->interestCapitalised->sub($capitalisedBefore),
                principalOutstanding: $this->principal,
                isMaturity: $dueDate == $this->maturity,
            );

            $periodStart = $dueDate;
            $previousRaw = $raw;
        }

        return $rows;
    }

    // ------------------------------------------------------------------ event handling

    private function apply(MortgageEvent $event): void
    {
        if ($this->closedOn !== null) {
            throw new InvalidEventException(sprintf(
                'Cannot apply a %s dated %s: the account was already redeemed on %s.',
                $event->type()->value,
                Dates::format($event->date()),
                Dates::format($this->closedOn),
            ));
        }

        $this->settleMinimum($event->date());

        match (true) {
            $event instanceof PaymentEvent => $this->applyPayment($event),
            $event instanceof PrincipalIncreaseEvent => $this->applyPrincipalIncrease($event),
            $event instanceof RenewalEvent => $this->applyRenewal($event),
            $event instanceof ExtensionEvent => $this->applyExtension($event),
            default => throw new InvalidEventException('Unsupported mortgage event of type '.get_debug_type($event).'.'),
        };
    }

    private function applyPayment(PaymentEvent $payment): void
    {
        $at = $payment->date();
        $amount = $this->assertMoney($payment->amount(), 'Payment');

        $due = $this->interestDueAt($at);
        $payable = $this->principal->add($due);
        if ($amount->gt($payable)) {
            throw new OverpaymentException($amount, $payable, $at);
        }

        $order = $payment->allocation() ?? $this->policy->allocation;
        if ($order === AllocationOrder::InterestFirst) {
            $interestPart = $amount->min($due);
            $principalPart = $amount->sub($interestPart);
        } else {
            $principalPart = $amount->min($this->principal);
            $interestPart = $amount->sub($principalPart);
        }

        $this->rebase($at, function () use ($principalPart): void {
            $this->principal = $this->principal->sub($principalPart);
            if ($this->principal->isZero()) {
                $this->flatBase = Decimal::zero();
            }
        });
        $this->principalPaid = $this->principalPaid->add($principalPart);
        $this->interestPaid = $this->interestPaid->add($interestPart);

        $dueAfter = $this->interestDueAt($at);
        if ($this->principal->isZero() && $dueAfter->isZero()) {
            $this->closedOn = $at;
        }

        $this->entries[] = new LedgerEntry(
            type: EventType::Payment,
            date: $at,
            amount: $amount,
            interestPaid: $interestPart,
            principalPaid: $principalPart,
            unallocated: $amount->sub($interestPart)->sub($principalPart),
            principalAfter: $this->principal,
            interestDueAfter: $dueAfter,
            maturityAfter: $this->maturity,
            allocation: $order,
        );
    }

    private function applyPrincipalIncrease(PrincipalIncreaseEvent $increase): void
    {
        $at = $increase->date();
        $amount = $this->assertMoney($increase->amount(), 'Principal increase');

        $this->rebase($at, function () use ($amount): void {
            $this->principal = $this->principal->add($amount);
            $this->flatBase = $this->flatBase->add($amount);
        });
        $this->principalIncreases = $this->principalIncreases->add($amount);

        $this->entries[] = new LedgerEntry(
            type: EventType::PrincipalIncrease,
            date: $at,
            amount: $amount,
            interestPaid: Decimal::zero(),
            principalPaid: Decimal::zero(),
            unallocated: Decimal::zero(),
            principalAfter: $this->principal,
            interestDueAfter: $this->interestDueAt($at),
            maturityAfter: $this->maturity,
        );
    }

    private function applyRenewal(RenewalEvent $renewal): void
    {
        $at = $renewal->date();

        if ($renewal->interestSettled() && $this->interestDueAt($at)->isPositive()) {
            throw new InvalidEventException(sprintf(
                'Renewal on %s is marked interest-settled but %s of interest is still due.',
                Dates::format($at),
                $this->interestDueAt($at)->toString(),
            ));
        }

        // A new term starts: flat accounts are re-based to what is still owed as principal.
        $this->rebase($at, function (): void {
            $this->flatBase = $this->principal;
        });

        $this->maturity = $renewal->newMaturity();
        $this->termStart = $at;
        $this->cycle = 1;
        $this->renewals++;

        $this->entries[] = new LedgerEntry(
            type: EventType::Renewal,
            date: $at,
            amount: Decimal::zero(),
            interestPaid: Decimal::zero(),
            principalPaid: Decimal::zero(),
            unallocated: Decimal::zero(),
            principalAfter: $this->principal,
            interestDueAfter: $this->interestDueAt($at),
            maturityAfter: $this->maturity,
        );
    }

    private function applyExtension(ExtensionEvent $extension): void
    {
        $at = $extension->date();

        if ($extension->newMaturity() <= $this->maturity) {
            throw new InvalidEventException(sprintf(
                'Extension on %s must move maturity later than %s, got %s.',
                Dates::format($at),
                Dates::format($this->maturity),
                Dates::format($extension->newMaturity()),
            ));
        }

        $this->maturity = $extension->newMaturity();

        $this->entries[] = new LedgerEntry(
            type: EventType::Extension,
            date: $at,
            amount: Decimal::zero(),
            interestPaid: Decimal::zero(),
            principalPaid: Decimal::zero(),
            unallocated: Decimal::zero(),
            principalAfter: $this->principal,
            interestDueAfter: $this->interestDueAt($at),
            maturityAfter: $this->maturity,
        );
    }

    /**
     * Monthly capitalisation (policy only): process every anniversary of the term start that
     * is before $date (or on it when $inclusive). Does nothing for capitalization = none.
     */
    private function advanceTo(DateTimeImmutable $date, bool $inclusive): void
    {
        if ($this->policy->capitalization !== Capitalization::Monthly) {
            return;
        }

        while ($this->closedOn === null) {
            $anniversary = Dates::addMonthsClamped($this->termStart, $this->cycle);
            if ($inclusive ? $anniversary > $date : $anniversary >= $date) {
                break;
            }

            $this->settleMinimum($anniversary);
            $this->capitalise($anniversary);
            $this->cycle++;
        }
    }

    /**
     * Fold the interest still unpaid on $on into the principal. Only RAW accrued interest is
     * capitalised (never a minimum-charge shortfall that has not been earned), and only while
     * principal is outstanding. LEGALLY SENSITIVE — see Capitalization.
     */
    private function capitalise(DateTimeImmutable $on): void
    {
        $due = $this->rawAt($on)->sub($this->interestPaid)->sub($this->interestCapitalised)->max(0);
        if (! $this->principal->isPositive() || ! $due->isPositive()) {
            return;
        }

        $this->rebase($on, function () use ($due): void {
            $this->principal = $this->principal->add($due);
            $this->flatBase = $this->flatBase->add($due);
        });
        $this->interestCapitalised = $this->interestCapitalised->add($due);

        $this->entries[] = new LedgerEntry(
            type: EventType::Capitalization,
            date: $on,
            amount: $due,
            interestPaid: Decimal::zero(),
            principalPaid: Decimal::zero(),
            unallocated: Decimal::zero(),
            principalAfter: $this->principal,
            interestDueAfter: $this->interestDueAt($on),
            maturityAfter: $this->maturity,
        );
    }

    // ------------------------------------------------------------------ accrual

    private function accrualBase(): Decimal
    {
        return $this->policy->accrualBase($this->principal, $this->flatBase);
    }

    /**
     * Run $mutate (which changes principal / flatBase) at date $at. If that changed the accrual
     * base, the segment that ran at the OLD base is closed and rounded at $at and a new one
     * starts; if not (extension, interest-only payment, a payment under flat/fixed, ...) the
     * open segment simply carries on, so the interest is unaffected.
     */
    private function rebase(DateTimeImmutable $at, callable $mutate): void
    {
        $from = $this->segmentStart;
        $before = $this->accrualBase();

        $mutate();

        if (! $this->accrualBase()->eq($before)) {
            $this->bookSegment($from, $at, $before);
            $this->segmentStart = $at;
        }
    }

    private function bookSegment(DateTimeImmutable $from, DateTimeImmutable $to, Decimal $base): void
    {
        $days = Dates::daysBetween($from, $to);
        if ($days <= 0 || $base->isZero()) {
            return; // a zero-day (or zero-base) segment earns nothing and is not recorded
        }

        $interest = $this->policy->interestFor($base, $days);
        $this->closedInterest = $this->closedInterest->add($interest);
        $this->segments[] = new AccrualSegment($from, $to, $days, $base, $interest);
    }

    /** Interest of the open segment up to (excluding) $date. */
    private function openInterest(DateTimeImmutable $date): Decimal
    {
        return $this->policy->interestFor($this->accrualBase(), Dates::daysBetween($this->segmentStart, $date));
    }

    /** Raw interest accrued from the start up to (excluding) $date: closed segments + the open one. */
    private function rawAt(DateTimeImmutable $date): Decimal
    {
        return $this->closedInterest->add($this->openInterest($date));
    }

    // ------------------------------------------------------------------ minimum charge

    /**
     * The minimum-charge shortfall on $date:
     *
     *     inside the window  (date <= start + minimumChargeDays):  max(0, minimumInterest − raw(date))
     *     after the window:                                        max(0, minimumInterest − raw(windowEnd)), fixed
     *
     * so accrued = raw + shortfall = max(raw, minimumInterest) inside the window, and afterwards
     * interest keeps accruing day by day on top of a one-off, unchanging shortfall.
     */
    private function minimumTopUpAt(DateTimeImmutable $date): Decimal
    {
        if ($this->policy->minimumChargeDays === 0) {
            return Decimal::zero();
        }

        if ($date <= $this->minimumWindowEnd) {
            return $this->minimumInterest->sub($this->rawAt($date))->max(0);
        }

        return $this->frozenMinimum ?? Decimal::zero();
    }

    /**
     * Must be called before any boundary (event, anniversary, final date) later than the end of
     * the minimum window is processed, while the open segment still started inside the window:
     * it fixes the shortfall from the raw interest at the window's end.
     */
    private function settleMinimum(DateTimeImmutable $upTo): void
    {
        if ($this->policy->minimumChargeDays === 0 || $this->frozenMinimum !== null || $upTo <= $this->minimumWindowEnd) {
            return;
        }

        $this->frozenMinimum = $this->minimumInterest->sub($this->rawAt($this->minimumWindowEnd))->max(0);
    }

    // ------------------------------------------------------------------ balances

    private function accruedAt(DateTimeImmutable $date): Decimal
    {
        return $this->rawAt($date)->add($this->minimumTopUpAt($date));
    }

    private function interestDueAt(DateTimeImmutable $date): Decimal
    {
        return $this->accruedAt($date)->sub($this->interestPaid)->sub($this->interestCapitalised)->max(0);
    }

    private function statusAt(DateTimeImmutable $asOf, int $dueSoonDays): MortgageStatus
    {
        if ($this->closedOn !== null) {
            return MortgageStatus::Redeemed;
        }
        if ($asOf > Dates::addDays($this->maturity, $this->policy->graceDays)) {
            return MortgageStatus::Overdue;
        }
        if ($asOf >= $this->maturity) {
            return MortgageStatus::Matured;
        }
        if ($dueSoonDays > 0 && Dates::daysBetween($asOf, $this->maturity) <= $dueSoonDays) {
            return MortgageStatus::DueSoon;
        }

        return MortgageStatus::Active;
    }

    /** Money must be positive and carry no more decimals than the policy's rounding scale. */
    private function assertMoney(Decimal $amount, string $what): Decimal
    {
        if ($amount->scale() > $this->policy->roundingScale) {
            throw new InvalidEventException(sprintf(
                '%s of %s has more than %d decimal places.',
                $what,
                $amount->toString(),
                $this->policy->roundingScale,
            ));
        }

        return $amount;
    }
}
