<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;
use DateTimeImmutable;

/**
 * A journal being composed, not yet part of the books.
 *
 * IMMUTABLE like everything else in this library: every method that "adds" or
 * "sets" something returns a NEW draft and leaves the receiver untouched, so
 * assign the result:
 *
 *     $draft = JournalDraft::on($date, 'Cash sale #123')
 *         ->withSource('invoice', 123)
 *         ->withIdempotencyKey('invoice:123:post')
 *         ->debit($cash, '11250.50')
 *         ->credit($sales, '10000.00')
 *         ->credit($vat, '1250.50');
 *     $posted = $draft->finalize();
 *
 * A draft holds up to TWO independent kinds of lines - money (BDT) and gold
 * (weight/purity) - and each kind must balance on its own:
 *
 *   money: total debits == total credits                    (to the paisa)
 *   gold:  total FINE grams in == total FINE grams out      (to 0.00001 g)
 *
 * Both checks are exact (Decimal); there is no tolerance. finalize() validates
 * everything and returns the immutable PostedJournal, or throws
 * UnbalancedJournalException / InvalidJournalException with the exact reason.
 *
 * Rules enforced by validate():
 *  - at least one kind of lines; each kind present has >= 2 lines
 *  - each kind balances exactly (see above)
 *  - the lines of a kind must not cancel out completely. The SAME account may
 *    appear on both sides (e.g. moving a balance from customer A to customer B
 *    is Dr AR[party B] / Cr AR[party A]) but a journal whose lines net to zero on
 *    every (account, party) records nothing and is almost always a mapping bug
 *    (debit and credit resolved to the same account), so it is rejected.
 *  - a draft created by PostedJournal::reverse() must still mirror the original
 *    exactly, be dated on/after it and stay in the same branch.
 *
 * The idempotency key (optional) travels with the draft into the PostedJournal;
 * making it UNIQUE is the persistence layer's job.
 */
final readonly class JournalDraft
{
    /** Fits an indexed utf8mb4 VARCHAR(191) on any MySQL/MariaDB version. */
    public const IDEMPOTENCY_KEY_MAX = 191;

    public const SOURCE_TYPE_MAX = 64;

    /**
     * @param  list<MoneyLine>  $moneyLines
     * @param  list<GoldLine>  $goldLines
     */
    private function __construct(
        public DateTimeImmutable $date,
        public string $memo,
        public ?string $sourceType,
        public int|string|null $sourceId,
        public ?string $idempotencyKey,
        public int|string|null $branchId,
        public ?PostedJournal $reversalOf,
        public array $moneyLines,
        public array $goldLines,
    ) {
    }

    /** Start an empty draft dated $date (the accounting date, in the business timezone). */
    public static function on(DateTimeImmutable $date, string $memo = ''): self
    {
        return new self($date, trim($memo), null, null, null, null, null, [], []);
    }

    // ------------------------------------------------------------------ metadata

    public function withDate(DateTimeImmutable $date): self
    {
        return $this->with(['date' => $date]);
    }

    public function withMemo(string $memo): self
    {
        return $this->with(['memo' => trim($memo)]);
    }

    /** What business event produced this journal, e.g. ('invoice', 123). Both parts are required. */
    public function withSource(string $type, int|string $id): self
    {
        return $this->with([
            'sourceType' => Guard::text($type, 'Source type', self::SOURCE_TYPE_MAX),
            'sourceId' => Guard::identifier($id, 'Source id'),
        ]);
    }

    /** Optional. A blank string is rejected (use null to clear it). */
    public function withIdempotencyKey(?string $key): self
    {
        return $this->with([
            'idempotencyKey' => $key === null ? null : Guard::text($key, 'Idempotency key', self::IDEMPOTENCY_KEY_MAX),
        ]);
    }

    /** The branch whose books this journal belongs to (null = not branch-specific). */
    public function withBranch(int|string|null $branchId): self
    {
        return $this->with([
            'branchId' => $branchId === null ? null : Guard::identifier($branchId, 'Branch id'),
        ]);
    }

    /**
     * Declare that this draft reverses $original. validate() then insists that the
     * lines are the exact mirror image. Normally set for you by PostedJournal::reverse().
     */
    public function withReversalOf(PostedJournal $original): self
    {
        return $this->with(['reversalOf' => $original]);
    }

    // ------------------------------------------------------------------ money lines

    /** @param string|int|Decimal $amount floats are rejected */
    public function debit(AccountRef $account, mixed $amount, ?PartyRef $party = null, ?string $memo = null): self
    {
        return $this->moneyLine(MoneyLine::debit($account, $amount, $party, $memo));
    }

    /** @param string|int|Decimal $amount floats are rejected */
    public function credit(AccountRef $account, mixed $amount, ?PartyRef $party = null, ?string $memo = null): self
    {
        return $this->moneyLine(MoneyLine::credit($account, $amount, $party, $memo));
    }

    /** A two-column ledger row (debit | credit); exactly one column may be non-zero. */
    public function row(AccountRef $account, mixed $debit, mixed $credit, ?PartyRef $party = null, ?string $memo = null): self
    {
        return $this->moneyLine(MoneyLine::fromColumns($account, $debit, $credit, $party, $memo));
    }

    public function moneyLine(MoneyLine $line): self
    {
        return $this->with(['moneyLines' => [...$this->moneyLines, $line]]);
    }

    // ------------------------------------------------------------------ gold lines

    /** Gold flows INTO $account. @param string|int|Decimal $weightGrams floats are rejected */
    public function goldIn(AccountRef $account, string $purity, mixed $weightGrams, mixed $fineGrams, ?PartyRef $party = null, ?string $memo = null): self
    {
        return $this->goldLine(GoldLine::in($account, $purity, $weightGrams, $fineGrams, $party, $memo));
    }

    /** Gold flows OUT OF $account. @param string|int|Decimal $weightGrams floats are rejected */
    public function goldOut(AccountRef $account, string $purity, mixed $weightGrams, mixed $fineGrams, ?PartyRef $party = null, ?string $memo = null): self
    {
        return $this->goldLine(GoldLine::out($account, $purity, $weightGrams, $fineGrams, $party, $memo));
    }

    public function goldLine(GoldLine $line): self
    {
        return $this->with(['goldLines' => [...$this->goldLines, $line]]);
    }

    // ------------------------------------------------------------------ totals (so far)

    public function totalDebit(): Decimal
    {
        return Totals::debits($this->moneyLines);
    }

    public function totalCredit(): Decimal
    {
        return Totals::credits($this->moneyLines);
    }

    public function totalFineIn(): Decimal
    {
        return Totals::fineIn($this->goldLines);
    }

    public function totalFineOut(): Decimal
    {
        return Totals::fineOut($this->goldLines);
    }

    // ------------------------------------------------------------------ validation

    /**
     * Throws if this draft could not be posted. Pure; call it as often as you like.
     *
     * @throws UnbalancedJournalException when the money or the gold side does not balance (exact difference in the message)
     * @throws InvalidJournalException for every other rule
     */
    public function validate(): void
    {
        $hasMoney = $this->moneyLines !== [];
        $hasGold = $this->goldLines !== [];

        if (! $hasMoney && ! $hasGold) {
            throw InvalidJournalException::empty();
        }

        if ($hasMoney && count($this->moneyLines) < 2) {
            throw InvalidJournalException::tooFewLines(Unit::Money, count($this->moneyLines));
        }
        if ($hasGold && count($this->goldLines) < 2) {
            throw InvalidJournalException::tooFewLines(Unit::Gold, count($this->goldLines));
        }

        if ($hasMoney) {
            $debits = $this->totalDebit();
            $credits = $this->totalCredit();
            if (! $debits->eq($credits)) {
                throw UnbalancedJournalException::money($debits, $credits);
            }
        }

        if ($hasGold) {
            $in = $this->totalFineIn();
            $out = $this->totalFineOut();
            if (! $in->eq($out)) {
                throw UnbalancedJournalException::gold($in, $out);
            }
        }

        if ($hasMoney && $this->moneyNetsToNothing()) {
            throw InvalidJournalException::noNetEffect(Unit::Money);
        }
        if ($hasGold && $this->goldNetsToNothing()) {
            throw InvalidJournalException::noNetEffect(Unit::Gold);
        }

        if ($this->reversalOf !== null) {
            $this->assertReverses($this->reversalOf);
        }
    }

    /** Validate and freeze: returns the immutable record. Does not touch this draft. */
    public function finalize(): PostedJournal
    {
        return PostedJournal::fromDraft($this);
    }

    private function moneyNetsToNothing(): bool
    {
        /** @var array<string, Decimal> $net */
        $net = [];
        foreach ($this->moneyLines as $line) {
            $key = $line->account->key().'|'.($line->party?->key() ?? '');
            $net[$key] = ($net[$key] ?? Decimal::zero())->add($line->debitMinusCredit());
        }

        foreach ($net as $amount) {
            if (! $amount->isZero()) {
                return false;
            }
        }

        return true;
    }

    private function goldNetsToNothing(): bool
    {
        /** @var array<string, array{0: Decimal, 1: Decimal}> $net weight, fine */
        $net = [];
        foreach ($this->goldLines as $line) {
            $key = $line->account->key().'|'.($line->party?->key() ?? '').'|'.$line->purity;
            [$weight, $fine] = $net[$key] ?? [Decimal::zero(), Decimal::zero()];
            $net[$key] = $line->direction === Direction::In
                ? [$weight->add($line->weightGrams), $fine->add($line->fineGrams)]
                : [$weight->sub($line->weightGrams), $fine->sub($line->fineGrams)];
        }

        foreach ($net as [$weight, $fine]) {
            if (! $weight->isZero() || ! $fine->isZero()) {
                return false;
            }
        }

        return true;
    }

    private function assertReverses(PostedJournal $original): void
    {
        $day = Guard::day($this->date);
        if ($day < $original->accountingDate()) {
            throw InvalidJournalException::because(sprintf(
                'A reversal dated %s cannot precede the journal it reverses (dated %s).',
                $day,
                $original->accountingDate(),
            ));
        }

        if (! Guard::sameId($this->branchId, $original->branchId)) {
            throw InvalidJournalException::because(sprintf(
                'A reversal must be posted to the same branch as the journal it reverses (original: %s, reversal: %s).',
                $original->branchId ?? 'none',
                $this->branchId ?? 'none',
            ));
        }

        $expected = [];
        foreach ($original->moneyLines as $line) {
            $expected[] = 'money:'.$line->mirrored()->signature();
        }
        foreach ($original->goldLines as $line) {
            $expected[] = 'gold:'.$line->mirrored()->signature();
        }

        $actual = [];
        foreach ($this->moneyLines as $line) {
            $actual[] = 'money:'.$line->signature();
        }
        foreach ($this->goldLines as $line) {
            $actual[] = 'gold:'.$line->signature();
        }

        sort($expected);
        sort($actual);
        if ($expected !== $actual) {
            throw InvalidJournalException::because(
                'A reversal must mirror the journal it reverses exactly (same accounts, parties, amounts and weights on the opposite side); '
                .'lines were added, removed or changed. Post a separate journal for any other correction.'
            );
        }
    }

    /** @param array<string, mixed> $changes property name => new value */
    private function with(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }
}
