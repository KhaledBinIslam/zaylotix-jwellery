<?php

namespace App\Support\Mortgage;

use App\Support\Math\Decimal;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * A gold-mortgage ("bondhok") loan and its interest/repayment ledger. PURE PHP: no database,
 * no clock, no config. Immutable: every "change" (withEvent) returns a new account, and every
 * answer is a deterministic function of the arguments — there is no hidden "today", the caller
 * always passes $asOf.
 *
 * =====================================================================================
 *  CONVENTIONS — read before trusting a number
 * =====================================================================================
 *
 * DAYS            Start day inclusive, end day exclusive: 1 Jan -> 1 Feb = 31 days (see Dates).
 *                 An event dated D takes effect at the START of D. A statement "as of D"
 *                 therefore includes events dated D and accrues interest for the days before D.
 *
 * INTEREST        Per accrual SEGMENT, rounded once:  round( base × rate × days ),
 *                 daily rate = monthly%/30 (thirty_day_month) or monthly% × 12/365 (actual_365).
 *                 Exact formulas: InterestPolicy. A new segment starts only when the accrual
 *                 base changes, so payments that do not change it never disturb the rounding.
 *                 Interest keeps accruing after maturity, at the same rate, until redeemed
 *                 (no penalty rate, no cap, no forfeiture — the shop owner must confirm that).
 *                 No principal outstanding => no interest accrues (all methods).
 *
 * SEPARATE BOOKS  Principal and interest are tracked separately and are never merged, EXCEPT
 *                 when the policy says capitalization = monthly (see below).
 *
 * PAYMENTS        Split by the policy's allocation order (interest_first | principal_first),
 *                 or by the order given on the payment. A payment larger than
 *                 principal outstanding + interest due on its date throws OverpaymentException —
 *                 nothing is ever silently kept as credit. A payment that leaves no principal and
 *                 no interest closes (redeems) the account; nothing may be recorded after that.
 *
 * EVENT ORDER     Dates must not go backwards and must not precede the start. Events on the
 *                 same day are applied in list order. The whole history is validated when the
 *                 account is built, so an inconsistent account can never exist.
 *
 * MINIMUM CHARGE  minimumChargeDays = N: measured from the loan START (first term only). Interest
 *                 accrued is never less than the interest on the OPENING principal for N days,
 *                 for as long as the account is within its first N days; the shortfall is shown
 *                 as Statement::$minimumChargeAdjustment, is part of interest due (so it is paid
 *                 by interest_first payments and by redemption), and once day N has passed it
 *                 stays fixed while normal daily accrual continues on top of it.
 *
 * RENEWAL         New term on the renewal date: new maturity, monthly cycle restarts, flat base
 *                 re-bases to the principal then outstanding. No money moves; unpaid interest is
 *                 carried forward as interest due (never added to principal). With
 *                 interestSettled = true the renewal is rejected unless no interest is due.
 * EXTENSION       Maturity moves later. Nothing else changes.
 * TOP-UP          Principal rises; the extra amount is charged interest from its date.
 *
 * CAPITALISATION  (policy capitalization = monthly — OFF by default, LEGALLY SENSITIVE)
 *                 On each monthly anniversary of the term start (31 Jan -> 28/29 Feb -> 31 Mar ...),
 *                 after that day's events, the raw interest still unpaid is moved from "interest
 *                 due" into the principal (and into the flat base). It never happens while the
 *                 policy says none, and only while principal is outstanding.
 *
 * STATUS          redeemed > overdue (after maturity + graceDays) > matured (on/after maturity)
 *                 > due_soon (maturity within dueSoonDays, not reached) > active.
 *
 * Amounts must have at most roundingScale decimals (2 by default); floats are rejected by Decimal.
 */
final class MortgageAccount
{
    private readonly Decimal $principal;

    private readonly DateTimeImmutable $startDate;

    private readonly DateTimeImmutable $maturityDate;

    /** @var list<MortgageEvent> */
    private readonly array $events;

    /**
     * @param  mixed  $principal  string|int|Decimal, > 0, at most roundingScale decimals
     * @param  list<MortgageEvent>  $events  chronologically ordered
     *
     * @throws InvalidArgumentException for malformed input
     * @throws MortgageException when the history is inconsistent (out of order, overpayment, ...)
     */
    public function __construct(
        mixed $principal,
        DateTimeInterface|string $startDate,
        DateTimeInterface|string $maturityDate,
        private readonly InterestPolicy $policy,
        array $events = [],
    ) {
        $principal = Decimal::of($principal);
        if (! $principal->isPositive()) {
            throw new InvalidArgumentException('The principal must be greater than zero.');
        }
        if ($principal->scale() > $policy->roundingScale) {
            throw new InvalidArgumentException("The principal {$principal} has more than {$policy->roundingScale} decimal places.");
        }

        $start = Dates::from($startDate);
        $maturity = Dates::from($maturityDate);
        if ($maturity <= $start) {
            throw new InvalidArgumentException('The maturity date must be after the start date.');
        }

        $previous = null;
        foreach (array_values($events) as $i => $event) {
            if (! $event instanceof MortgageEvent) {
                throw new InvalidArgumentException("Event #{$i} is not a MortgageEvent.");
            }
            if ($event->date() < $start) {
                throw new InvalidEventException(sprintf(
                    'Event #%d (%s dated %s) is before the loan start %s.',
                    $i,
                    $event->type()->value,
                    Dates::format($event->date()),
                    Dates::format($start),
                ));
            }
            if ($previous !== null && $event->date() < $previous) {
                throw new InvalidEventException(sprintf(
                    'Event #%d (%s dated %s) is out of chronological order: the previous event is dated %s.',
                    $i,
                    $event->type()->value,
                    Dates::format($event->date()),
                    Dates::format($previous),
                ));
            }
            $previous = $event->date();
        }

        $this->principal = $principal;
        $this->startDate = $start;
        $this->maturityDate = $maturity;
        $this->events = array_values($events);

        // Replay the whole history once so that an invalid account (overpayment, event after
        // redemption, ...) is rejected at construction rather than at some later statement.
        Ledger::replay($policy, $principal, $start, $maturity, $this->events, $previous ?? $start);
    }

    // ------------------------------------------------------------------ definition

    /** The opening principal. */
    public function principal(): Decimal
    {
        return $this->principal;
    }

    public function startDate(): DateTimeImmutable
    {
        return $this->startDate;
    }

    /** The maturity agreed at the start; renewals/extensions are reflected in Statement::$maturityDate. */
    public function initialMaturityDate(): DateTimeImmutable
    {
        return $this->maturityDate;
    }

    public function policy(): InterestPolicy
    {
        return $this->policy;
    }

    /** @return list<MortgageEvent> */
    public function events(): array
    {
        return $this->events;
    }

    /** A new account with $event appended (must not precede the last event; may be rejected like any event). */
    public function withEvent(MortgageEvent $event): self
    {
        return new self($this->principal, $this->startDate, $this->maturityDate, $this->policy, [...$this->events, $event]);
    }

    // ------------------------------------------------------------------ answers

    /**
     * The full statement on $asOf: balances, status, accrual segments and the ledger of events
     * dated on or before $asOf. Events after $asOf are ignored (it is an as-of view).
     *
     * @param  int  $dueSoonDays  an open account whose maturity is 1..$dueSoonDays days away is "due_soon"; 0 disables that status
     *
     * @throws InvalidArgumentException when $asOf is before the loan start or $dueSoonDays is negative
     */
    public function statement(DateTimeInterface|string $asOf, int $dueSoonDays = 0): Statement
    {
        if ($dueSoonDays < 0) {
            throw new InvalidArgumentException('dueSoonDays must not be negative.');
        }

        $asOf = $this->asOfDate($asOf);

        return $this->replayTo($asOf)->statement($asOf, $dueSoonDays);
    }

    /**
     * What the customer must pay on $asOf to take the jewellery back: principal outstanding +
     * interest due (zero once redeemed). Includes events dated on $asOf. To record the redemption,
     * append a PaymentEvent for exactly this amount.
     */
    public function redemptionAmount(DateTimeInterface|string $asOf): Decimal
    {
        return $this->statement($asOf)->totalPayableToRedeem;
    }

    /**
     * Expected interest per due date from $asOf to maturity under the principal outstanding on
     * $asOf, assuming nothing else happens: one row per monthly anniversary of the current term
     * start that falls after $asOf up to maturity, plus a final row at maturity when it is not an
     * anniversary. With $asOf = null (or the start date) it is the schedule of the whole loan.
     * Empty once the account is redeemed, has no principal, or $asOf is on/after maturity.
     *
     * @return list<ScheduleRow>
     */
    public function schedule(DateTimeInterface|string|null $asOf = null): array
    {
        $asOf = $asOf === null ? $this->startDate : $this->asOfDate($asOf);

        return $this->replayTo($asOf)->project($asOf);
    }

    // ------------------------------------------------------------------ internals

    private function asOfDate(DateTimeInterface|string $asOf): DateTimeImmutable
    {
        $date = Dates::from($asOf);
        if ($date < $this->startDate) {
            throw new InvalidArgumentException(sprintf(
                'asOf %s is before the loan start %s.',
                Dates::format($date),
                Dates::format($this->startDate),
            ));
        }

        return $date;
    }

    private function replayTo(DateTimeImmutable $asOf): Ledger
    {
        return Ledger::replay($this->policy, $this->principal, $this->startDate, $this->maturityDate, $this->events, $asOf);
    }
}
