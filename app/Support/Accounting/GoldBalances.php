<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;
use DateTimeImmutable;

/**
 * The GOLD ledger summarised per account, per party or per purity: net weight
 * and net FINE weight, exact to 0.00001 g. It never mixes with the money
 * ledger (see TrialBalance for that).
 *
 * Every method takes the same period / branch arguments as TrialBalance::from()
 * (asOf inclusive, from inclusive, branch filter - see JournalFilter).
 *
 * Orientation: each row reports in, out and net = IN - OUT (see GoldBalance).
 * Example, hand-checked in the tests: a customer is lent 2 bhori (23.328 g of
 * 22K) and returns 1 bhori (11.664 g). Posted as In to "Customer gold due" /
 * Out of "Gold stock", then Out of "Customer gold due" / In to "Gold stock":
 *
 *   byAccount: Customer gold due  net +11.664 g   (1 bhori still due from the customer)
 *              Gold stock         net -11.664 g   (1 bhori of stock is out with the customer)
 *   byParty:   customer:7         net +11.664 g
 *   byPurity:  22K                net +11.664 g on the receivable account
 *
 * Because every journal conserves fine weight, the net FINE weights of all
 * accounts always add up to exactly zero.
 */
final class GoldBalances
{
    /**
     * One row per gold account that has activity, ordered by account code.
     *
     * @param  array<array-key, PostedJournal>  $journals
     * @return list<GoldBalance>
     *
     * @throws LedgerIntegrityException when one account id is used with two different types/units
     */
    public static function byAccount(
        array $journals,
        ?DateTimeImmutable $asOf = null,
        ?DateTimeImmutable $from = null,
        int|string|null $branchId = null,
    ): array {
        return self::aggregate(
            $journals,
            $asOf,
            $from,
            $branchId,
            static fn (GoldLine $line): array => [$line->account->key(), $line->account->code, $line->account, null, null],
        );
    }

    /**
     * One row per party over all the lines tagged with that party (optionally only
     * one account's lines). Lines without a party are ignored.
     *
     * Tag a party only on the party's OWN account lines (the receivable/payable side of
     * the transfer), otherwise the two sides of a transfer would cancel in this view.
     *
     * @param  array<array-key, PostedJournal>  $journals
     * @return list<GoldBalance>
     */
    public static function byParty(
        array $journals,
        ?DateTimeImmutable $asOf = null,
        ?DateTimeImmutable $from = null,
        int|string|null $branchId = null,
        ?AccountRef $account = null,
    ): array {
        return self::aggregate(
            $journals,
            $asOf,
            $from,
            $branchId,
            static function (GoldLine $line) use ($account): ?array {
                if ($line->party === null || ($account !== null && ! $line->account->equals($account))) {
                    return null;
                }

                return [$line->party->key(), $line->party->key(), null, $line->party, null];
            },
        );
    }

    /**
     * One row per purity code, optionally restricted to one account and/or one party.
     *
     * @param  array<array-key, PostedJournal>  $journals
     * @return list<GoldBalance>
     */
    public static function byPurity(
        array $journals,
        ?DateTimeImmutable $asOf = null,
        ?DateTimeImmutable $from = null,
        int|string|null $branchId = null,
        ?AccountRef $account = null,
        ?PartyRef $party = null,
    ): array {
        return self::aggregate(
            $journals,
            $asOf,
            $from,
            $branchId,
            static function (GoldLine $line) use ($account, $party): ?array {
                if ($account !== null && ! $line->account->equals($account)) {
                    return null;
                }
                if ($party !== null && ($line->party === null || ! $line->party->equals($party))) {
                    return null;
                }

                return [$line->purity, $line->purity, null, null, $line->purity];
            },
        );
    }

    /**
     * @param  array<array-key, PostedJournal>  $journals
     * @param  callable(GoldLine): (array{0: string, 1: string, 2: ?AccountRef, 3: ?PartyRef, 4: ?string}|null)  $classify
     *                                                                                                                      returns [group key, sort key, account, party, purity] or null to skip the line
     * @return list<GoldBalance>
     */
    private static function aggregate(array $journals, ?DateTimeImmutable $asOf, ?DateTimeImmutable $from, int|string|null $branchId, callable $classify): array
    {
        /** @var array<string, array{sort: string, account: ?AccountRef, party: ?PartyRef, purity: ?string, w: array{0: Decimal, 1: Decimal}, f: array{0: Decimal, 1: Decimal}}> $groups */
        $groups = [];

        foreach (JournalFilter::apply($journals, $asOf, $from, $branchId) as $journal) {
            foreach ($journal->goldLines as $line) {
                $descriptor = $classify($line);
                if ($descriptor === null) {
                    continue;
                }
                [$key, $sort, $account, $party, $purity] = $descriptor;

                if (! isset($groups[$key])) {
                    $groups[$key] = [
                        'sort' => $sort, 'account' => $account, 'party' => $party, 'purity' => $purity,
                        'w' => [Decimal::zero(), Decimal::zero()], 'f' => [Decimal::zero(), Decimal::zero()],
                    ];
                } else {
                    $groups[$key]['account']?->assertSameDefinition($line->account);
                }

                $i = $line->direction === Direction::In ? 0 : 1;
                $groups[$key]['w'][$i] = $groups[$key]['w'][$i]->add($line->weightGrams);
                $groups[$key]['f'][$i] = $groups[$key]['f'][$i]->add($line->fineGrams);
            }
        }

        $rows = [];
        foreach ($groups as $key => $g) {
            $rows[] = ['sort' => $g['sort'], 'key' => (string) $key, 'row' => new GoldBalance(
                (string) $key, $g['account'], $g['party'], $g['purity'], $g['w'][0], $g['w'][1], $g['f'][0], $g['f'][1],
            )];
        }
        usort($rows, static fn (array $a, array $b): int => strnatcmp($a['sort'], $b['sort']) ?: strnatcmp($a['key'], $b['key']));

        return array_map(static fn (array $r): GoldBalance => $r['row'], $rows);
    }
}
