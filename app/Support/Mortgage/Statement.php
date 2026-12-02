<?php

namespace App\Support\Mortgage;

use App\Support\Math\Decimal;
use DateTimeImmutable;

/**
 * The state of a mortgage account on one date. Immutable; produced by MortgageAccount::statement().
 *
 * Money identities (all exact, no tolerance):
 *   principalOutstanding   = originalPrincipal + principalIncreases + interestCapitalised − principalPaid
 *   interestDue            = max(0, interestAccrued − interestPaid − interestCapitalised)
 *   totalPayableToRedeem   = principalOutstanding + interestDue
 *   interestAccrued        = Σ segments.interest + minimumChargeAdjustment
 *
 * interestAccrued is GROSS: everything charged since the start, whether since paid,
 * capitalised, or still due. interestCapitalised is zero unless the policy says monthly.
 */
final readonly class Statement
{
    /**
     * @param  DateTimeImmutable  $maturityDate  the maturity in force on $asOf (after renewals / extensions)
     * @param  DateTimeImmutable  $termStartDate  the start date, or the latest renewal date
     * @param  int  $daysElapsed  whole days from the start to $asOf — frozen at the redemption date once redeemed
     * @param  int  $daysToMaturity  signed whole days from $asOf to maturity (negative once past it)
     * @param  Decimal  $minimumChargeAdjustment  part of interestAccrued that is only there because of policy minimumChargeDays
     * @param  list<AccrualSegment>  $segments  accrual segments up to $asOf (the last one ends on $asOf when the account is still accruing)
     * @param  list<LedgerEntry>  $entries  every event applied up to and including $asOf, in order
     * @param  int  $scale  decimal places of money (the policy's roundingScale)
     */
    public function __construct(
        public DateTimeImmutable $asOf,
        public DateTimeImmutable $startDate,
        public DateTimeImmutable $maturityDate,
        public DateTimeImmutable $termStartDate,
        public int $renewalCount,
        public Decimal $originalPrincipal,
        public Decimal $principalIncreases,
        public Decimal $interestCapitalised,
        public Decimal $principalPaid,
        public Decimal $principalOutstanding,
        public Decimal $interestAccrued,
        public Decimal $minimumChargeAdjustment,
        public Decimal $interestPaid,
        public Decimal $interestDue,
        public Decimal $totalPayableToRedeem,
        public int $daysElapsed,
        public int $daysToMaturity,
        public MortgageStatus $status,
        public ?DateTimeImmutable $redeemedOn,
        public array $segments,
        public array $entries,
        public int $scale,
    ) {
    }

    public function isRedeemed(): bool
    {
        return $this->status === MortgageStatus::Redeemed;
    }

    /** JSON/DB-friendly: money as fixed-scale strings, dates as YYYY-MM-DD. @return array<string, mixed> */
    public function toArray(): array
    {
        $money = fn (Decimal $d): string => $d->toScale($this->scale);

        return [
            'as_of' => Dates::format($this->asOf),
            'start_date' => Dates::format($this->startDate),
            'maturity_date' => Dates::format($this->maturityDate),
            'term_start_date' => Dates::format($this->termStartDate),
            'renewal_count' => $this->renewalCount,
            'original_principal' => $money($this->originalPrincipal),
            'principal_increases' => $money($this->principalIncreases),
            'interest_capitalised' => $money($this->interestCapitalised),
            'principal_paid' => $money($this->principalPaid),
            'principal_outstanding' => $money($this->principalOutstanding),
            'interest_accrued' => $money($this->interestAccrued),
            'minimum_charge_adjustment' => $money($this->minimumChargeAdjustment),
            'interest_paid' => $money($this->interestPaid),
            'interest_due' => $money($this->interestDue),
            'total_payable_to_redeem' => $money($this->totalPayableToRedeem),
            'days_elapsed' => $this->daysElapsed,
            'days_to_maturity' => $this->daysToMaturity,
            'status' => $this->status->value,
            'redeemed_on' => $this->redeemedOn === null ? null : Dates::format($this->redeemedOn),
            'segments' => array_map(fn (AccrualSegment $s): array => $s->toArray($this->scale), $this->segments),
            'entries' => array_map(fn (LedgerEntry $e): array => $e->toArray($this->scale), $this->entries),
        ];
    }
}
