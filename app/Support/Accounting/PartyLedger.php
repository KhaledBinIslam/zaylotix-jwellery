<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Party sub-ledgers: the chronological statement of one party on one account,
 * with a running balance. MONEY and GOLD are two separate statements
 * (moneyStatement / goldStatement); they are never combined.
 *
 * Which lines count: only lines of the given ACCOUNT that are tagged with the
 * given PARTY (and, for gold, optionally one purity). Order: by journal date
 * (instant), ties in input order.
 *
 * Opening balance, two ways that add up:
 *   - lines in journals dated BEFORE the `from` day are folded into the opening balance
 *   - `openingBalance` (money) / `openingWeight` + `openingFine` (gold) is a carried-in
 *     figure from outside the journals (e.g. a balance migrated from a paper ledger),
 *     expressed on the account's normal side (see MoneyStatement / GoldStatement)
 * `from` and `to` are both inclusive days; journals after `to` are ignored.
 */
final class PartyLedger
{
    /**
     * @param  array<array-key, PostedJournal>  $journals
     * @param  string|int|Decimal  $openingBalance  floats are rejected
     *
     * @throws InvalidArgumentException when $account is not a money account or `from` is after `to`
     */
    public static function moneyStatement(
        array $journals,
        PartyRef $party,
        AccountRef $account,
        ?DateTimeImmutable $from = null,
        ?DateTimeImmutable $to = null,
        mixed $openingBalance = 0,
        int|string|null $branchId = null,
    ): MoneyStatement {
        if ($account->unit !== Unit::Money) {
            throw new InvalidArgumentException("moneyStatement() needs a money account; {$account->label()} is a gold account (use goldStatement()).");
        }
        $fromDay = self::periodStartDay($from, $to);

        $debitNormal = $account->type->isDebitNormal();
        $opening = self::carriedIn($openingBalance, MoneyLine::SCALE, 'Opening balance');

        /** @var list<array{ts: int, seq: int, journal: PostedJournal, line: MoneyLine}> $entries */
        $entries = [];
        $seq = 0;
        foreach (JournalFilter::apply($journals, $to, null, $branchId) as $journal) {
            foreach ($journal->moneyLines as $line) {
                if (! self::belongsTo($line->account, $line->party, $account, $party)) {
                    continue;
                }

                $delta = $debitNormal ? $line->debitMinusCredit() : $line->debitMinusCredit()->neg();
                if ($fromDay !== null && $journal->accountingDate() < $fromDay) {
                    $opening = $opening->add($delta);

                    continue;
                }

                $entries[] = ['ts' => $journal->date->getTimestamp(), 'seq' => $seq++, 'journal' => $journal, 'line' => $line];
            }
        }
        usort($entries, static fn (array $a, array $b): int => [$a['ts'], $a['seq']] <=> [$b['ts'], $b['seq']]);

        $balance = $opening;
        $rows = [];
        foreach ($entries as $entry) {
            $journal = $entry['journal'];
            $line = $entry['line'];
            $balance = $balance->add($debitNormal ? $line->debitMinusCredit() : $line->debitMinusCredit()->neg());
            $isDebit = $line->side === Side::Debit;

            $rows[] = new MoneyStatementRow(
                $journal->date,
                $journal->id,
                $journal->sourceType,
                $journal->sourceId,
                $line->memo ?? $journal->memo,
                $isDebit ? $line->amount : Decimal::zero(),
                $isDebit ? Decimal::zero() : $line->amount,
                $balance,
            );
        }

        return new MoneyStatement($party, $account, $from, $to, $opening, $rows);
    }

    /**
     * @param  array<array-key, PostedJournal>  $journals
     * @param  string|int|Decimal  $openingWeight  floats are rejected
     * @param  string|int|Decimal  $openingFine  floats are rejected
     * @param  string|null  $purity  restrict the statement (and the opening roll-up) to one purity code, e.g. "22K"
     *
     * @throws InvalidArgumentException when $account is not a gold account or `from` is after `to`
     */
    public static function goldStatement(
        array $journals,
        PartyRef $party,
        AccountRef $account,
        ?DateTimeImmutable $from = null,
        ?DateTimeImmutable $to = null,
        mixed $openingWeight = 0,
        mixed $openingFine = 0,
        ?string $purity = null,
        int|string|null $branchId = null,
    ): GoldStatement {
        if ($account->unit !== Unit::Gold) {
            throw new InvalidArgumentException("goldStatement() needs a gold account; {$account->label()} is a money account (use moneyStatement()).");
        }
        $fromDay = self::periodStartDay($from, $to);

        $debitNormal = $account->type->isDebitNormal();
        $purity = $purity === null ? null : strtoupper(trim($purity));
        $weight = self::carriedIn($openingWeight, GoldLine::SCALE, 'Opening weight');
        $fine = self::carriedIn($openingFine, GoldLine::SCALE, 'Opening fine weight');

        /** @var list<array{ts: int, seq: int, journal: PostedJournal, line: GoldLine}> $entries */
        $entries = [];
        $seq = 0;
        foreach (JournalFilter::apply($journals, $to, null, $branchId) as $journal) {
            foreach ($journal->goldLines as $line) {
                if (! self::belongsTo($line->account, $line->party, $account, $party)) {
                    continue;
                }
                if ($purity !== null && $line->purity !== $purity) {
                    continue;
                }

                if ($fromDay !== null && $journal->accountingDate() < $fromDay) {
                    $weight = $weight->add(self::oriented($line->weightGrams, $line->direction, $debitNormal));
                    $fine = $fine->add(self::oriented($line->fineGrams, $line->direction, $debitNormal));

                    continue;
                }

                $entries[] = ['ts' => $journal->date->getTimestamp(), 'seq' => $seq++, 'journal' => $journal, 'line' => $line];
            }
        }
        usort($entries, static fn (array $a, array $b): int => [$a['ts'], $a['seq']] <=> [$b['ts'], $b['seq']]);

        $openingWeightResult = $weight;
        $openingFineResult = $fine;
        $rows = [];
        foreach ($entries as $entry) {
            $journal = $entry['journal'];
            $line = $entry['line'];
            $weight = $weight->add(self::oriented($line->weightGrams, $line->direction, $debitNormal));
            $fine = $fine->add(self::oriented($line->fineGrams, $line->direction, $debitNormal));
            $in = $line->direction === Direction::In;

            $rows[] = new GoldStatementRow(
                $journal->date,
                $journal->id,
                $journal->sourceType,
                $journal->sourceId,
                $line->memo ?? $journal->memo,
                $line->purity,
                $in ? $line->weightGrams : Decimal::zero(),
                $in ? Decimal::zero() : $line->weightGrams,
                $in ? $line->fineGrams : Decimal::zero(),
                $in ? Decimal::zero() : $line->fineGrams,
                $weight,
                $fine,
            );
        }

        return new GoldStatement($party, $account, $purity, $from, $to, $openingWeightResult, $openingFineResult, $rows);
    }

    /**
     * A figure carried in from outside the journals. It may be negative (the party is on the other
     * side), but it must have the same precision as posted lines so a statement never shows a
     * balance that no journal could have produced.
     */
    private static function carriedIn(mixed $value, int $maxScale, string $what): Decimal
    {
        $amount = Decimal::of($value);
        if ($amount->scale() > $maxScale) {
            throw new InvalidArgumentException("{$what} has {$amount->scale()} decimal places ({$amount}); at most {$maxScale} are allowed.");
        }

        return $amount;
    }

    /** Is this line posted to the statement's account AND tagged with the statement's party? */
    private static function belongsTo(AccountRef $lineAccount, ?PartyRef $lineParty, AccountRef $account, PartyRef $party): bool
    {
        return $lineAccount->equals($account) && $lineParty !== null && $lineParty->equals($party);
    }

    /** Signed grams on the account's normal side: asset-like accounts grow with In, the others with Out. */
    private static function oriented(Decimal $grams, Direction $direction, bool $debitNormal): Decimal
    {
        $towardsDebit = $direction === Direction::In ? $grams : $grams->neg();

        return $debitNormal ? $towardsDebit : $towardsDebit->neg();
    }

    /** The `from` day, after checking it is not later than `to`. */
    private static function periodStartDay(?DateTimeImmutable $from, ?DateTimeImmutable $to): ?string
    {
        if ($from === null) {
            return null;
        }

        $fromDay = Guard::day($from);
        if ($to !== null && $fromDay > Guard::day($to)) {
            throw new InvalidArgumentException("The period start ({$fromDay}) is after its end (".Guard::day($to).').');
        }

        return $fromDay;
    }
}
