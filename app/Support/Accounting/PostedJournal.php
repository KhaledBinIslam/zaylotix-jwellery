<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;
use DateTimeImmutable;
use JsonSerializable;
use LogicException;

/**
 * A finalised journal: part of the books. Immutable, with NO mutators - it
 * can only be created through JournalDraft::finalize() (which validates it) and
 * is never edited or deleted. A mistake is corrected by posting its reversal:
 *
 *     $reversal = $posted->reverse($date, 'Invoice #123 cancelled')->finalize();
 *
 * Every PostedJournal satisfies, for ever:
 *   - money lines (if any): total debits == total credits, exactly
 *   - gold lines (if any):  total fine grams in == total fine grams out, exactly
 *   - at least one kind of lines, every amount > 0
 *
 * ids: a journal that has not been persisted has no id (null). The persistence
 * layer attaches one with withId(), which returns a NEW instance; it can be
 * assigned only once.
 *
 * Dates: date is the instant given at posting; accountingDate() is its calendar
 * day in its own timezone - the unit every filter and report works in.
 */
final readonly class PostedJournal implements JsonSerializable
{
    /**
     * @param  list<MoneyLine>  $moneyLines
     * @param  list<GoldLine>  $goldLines
     */
    private function __construct(
        public int|string|null $id,
        public DateTimeImmutable $date,
        public string $memo,
        public ?string $sourceType,
        public int|string|null $sourceId,
        public ?string $idempotencyKey,
        public int|string|null $branchId,
        public ?self $reversalOf,
        public array $moneyLines,
        public array $goldLines,
    ) {
    }

    /**
     * The ONLY way to obtain a PostedJournal; validates the draft first.
     *
     * @throws InvalidJournalException
     */
    public static function fromDraft(JournalDraft $draft): self
    {
        $draft->validate();

        return new self(
            null,
            $draft->date,
            $draft->memo,
            $draft->sourceType,
            $draft->sourceId,
            $draft->idempotencyKey,
            $draft->branchId,
            $draft->reversalOf,
            $draft->moneyLines,
            $draft->goldLines,
        );
    }

    /** Attach the persisted id. Returns a new instance; re-assigning a DIFFERENT id is refused. */
    public function withId(int|string $id): self
    {
        $id = Guard::identifier($id, 'Journal id');

        if ($this->id !== null) {
            if (Guard::sameId($this->id, $id)) {
                return $this;
            }

            throw new LogicException("Journal already has id {$this->id}; it cannot be given id {$id}.");
        }

        return new self(
            $id, $this->date, $this->memo, $this->sourceType, $this->sourceId, $this->idempotencyKey,
            $this->branchId, $this->reversalOf, $this->moneyLines, $this->goldLines,
        );
    }

    /**
     * The correcting entry: a draft with every money line on the opposite side and
     * every gold line in the opposite direction, linked back through reversalOf.
     * Original + reversal net to exactly zero on every account.
     *
     * The draft keeps the original's source and branch (a correction belongs to the
     * same business event and the same branch books), gets NO idempotency key
     * (set one with withIdempotencyKey()), and is dated $date, which must not be
     * earlier than the original's day. A reason is required.
     *
     * Reversing a reversal is allowed: it re-creates the original effect.
     * Whether a journal may be reversed more than once is state the persistence
     * layer must enforce (e.g. a UNIQUE index on reversal_of_id).
     *
     * @throws InvalidJournalException
     */
    public function reverse(DateTimeImmutable $date, string $memo): JournalDraft
    {
        if (trim($memo) === '') {
            throw InvalidJournalException::because('A reversal needs a memo stating the reason.');
        }
        if (Guard::day($date) < $this->accountingDate()) {
            throw InvalidJournalException::because(sprintf(
                'A reversal dated %s cannot precede the journal it reverses (dated %s).',
                Guard::day($date),
                $this->accountingDate(),
            ));
        }

        $draft = JournalDraft::on($date, $memo)->withReversalOf($this);

        if ($this->sourceType !== null && $this->sourceId !== null) {
            $draft = $draft->withSource($this->sourceType, $this->sourceId);
        }
        if ($this->branchId !== null) {
            $draft = $draft->withBranch($this->branchId);
        }
        foreach ($this->moneyLines as $line) {
            $draft = $draft->moneyLine($line->mirrored());
        }
        foreach ($this->goldLines as $line) {
            $draft = $draft->goldLine($line->mirrored());
        }

        return $draft;
    }

    /** Calendar day "Y-m-d" of the journal date (in the date's own timezone). */
    public function accountingDate(): string
    {
        return Guard::day($this->date);
    }

    public function hasMoney(): bool
    {
        return $this->moneyLines !== [];
    }

    public function hasGold(): bool
    {
        return $this->goldLines !== [];
    }

    public function isReversal(): bool
    {
        return $this->reversalOf !== null;
    }

    /** Id of the journal this one reverses (null if it is not a reversal or the original is not persisted yet). */
    public function reversalOfId(): int|string|null
    {
        return $this->reversalOf?->id;
    }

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

    /**
     * A plain, persistence-friendly snapshot: money fixed at 2 decimals, grams at 5
     * (exact - the scales are enforced on the lines, nothing is rounded here).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'date' => $this->accountingDate(),
            'datetime' => $this->date->format(DATE_ATOM),
            'memo' => $this->memo,
            'source_type' => $this->sourceType,
            'source_id' => $this->sourceId,
            'idempotency_key' => $this->idempotencyKey,
            'branch_id' => $this->branchId,
            'reversal_of_id' => $this->reversalOf?->id,
            'is_reversal' => $this->reversalOf !== null,
            'money_lines' => array_map(static fn (MoneyLine $line): array => [
                'account_id' => $line->account->id,
                'account_code' => $line->account->code,
                'side' => $line->side->value,
                'amount' => $line->amount->toScale(MoneyLine::SCALE),
                'party_type' => $line->party?->type->value,
                'party_id' => $line->party?->id,
                'memo' => $line->memo,
            ], $this->moneyLines),
            'gold_lines' => array_map(static fn (GoldLine $line): array => [
                'account_id' => $line->account->id,
                'account_code' => $line->account->code,
                'direction' => $line->direction->value,
                'purity' => $line->purity,
                'weight_grams' => $line->weightGrams->toScale(GoldLine::SCALE),
                'fine_grams' => $line->fineGrams->toScale(GoldLine::SCALE),
                'party_type' => $line->party?->type->value,
                'party_id' => $line->party?->id,
                'memo' => $line->memo,
            ], $this->goldLines),
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
