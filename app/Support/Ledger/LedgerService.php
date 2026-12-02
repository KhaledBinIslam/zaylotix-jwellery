<?php

namespace App\Support\Ledger;

use App\Models\Journal;
use App\Models\Shop;
use App\Support\Accounting\AccountRef;
use App\Support\Accounting\AccountType;
use App\Support\Accounting\BalanceSheet;
use App\Support\Accounting\Direction;
use App\Support\Accounting\GoldBalance;
use App\Support\Accounting\GoldLine;
use App\Support\Accounting\GoldStatement;
use App\Support\Accounting\GoldStatementRow;
use App\Support\Accounting\IncomeStatement;
use App\Support\Accounting\InvalidJournalException;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\LedgerIntegrityException;
use App\Support\Accounting\MoneyLine;
use App\Support\Accounting\MoneyStatement;
use App\Support\Accounting\MoneyStatementRow;
use App\Support\Accounting\PartyRef;
use App\Support\Accounting\PartyType;
use App\Support\Accounting\PostedJournal;
use App\Support\Accounting\Side;
use App\Support\Accounting\TrialBalance;
use App\Support\Accounting\TrialBalanceRow;
use App\Support\Accounting\Unit;
use App\Support\Activity;
use App\Support\Ledger\Exceptions\AccountMismatchException;
use App\Support\Ledger\Exceptions\AlreadyReversedException;
use App\Support\Ledger\Exceptions\CorruptLedgerException;
use App\Support\Ledger\Exceptions\IdempotencyConflictException;
use App\Support\Ledger\Exceptions\InactiveAccountException;
use App\Support\Ledger\Exceptions\InvalidBranchException;
use App\Support\Ledger\Exceptions\InvalidPartyException;
use App\Support\Ledger\Exceptions\JournalNotFoundException;
use App\Support\Ledger\Exceptions\LedgerLockedException;
use App\Support\Ledger\Exceptions\LedgerWriteFailedException;
use App\Support\Ledger\Exceptions\NoTenantException;
use App\Support\Ledger\Exceptions\UnknownAccountException;
use App\Support\Math\Decimal;
use App\Support\Tenancy;
use DateTimeImmutable;
use DateTimeZone;
use Generator;
use Illuminate\Database\QueryException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The persistent books of the CURRENT business (Tenancy): posts balanced money + fine-gold journals built with the
 * accounting library, reverses them, and reads journals, balances and statements back from the database.
 *
 * Tenancy: every row is stamped with the business ROOT id (shop_id); `branch_id` is the branch the draft names
 * (JournalDraft::withBranch — modules pass Tenancy::id()); null = not branch specific. Every read is limited to
 * the current business; ids of another business behave as if they did not exist.
 *
 * Guarantees of post() (one DB transaction):
 *   1. library validation (JournalDraft::finalize: balanced money, balanced fine gold, >= 2 lines per kind …)
 *   2. lock date: accounting_date <= setting `ledger.locked_through` is refused, with no bypass
 *   3. every account exists in THIS business, has the draft's type/unit, and is active (a reversal may post to an
 *      account deactivated since the original); the branch is the business root or one of its branches; a
 *      reversal's original is re-read from the database and the mirror is re-checked against it
 *   4. the journal number comes from journal_counters under FOR UPDATE: unique and gapless per business
 *   5. idempotency: a second post with the same key returns the stored journal if the content is identical and
 *      throws IdempotencyConflictException otherwise (also when two posts race; the UNIQUE index decides)
 *   6. a journal can be reversed once (UNIQUE reversal_of_id; AlreadyReversedException)
 *   7. one sensitive audit row (ledger.post / ledger.reverse) with number, totals and source — no line details
 *
 * Reports are computed with SQL aggregates (SUM … GROUP BY account / party / purity), never by loading every
 * journal, and returned as the accounting library's value objects. The test-suite proves they equal the
 * library run over the rehydrated journals.
 */
class LedgerService
{
    public const LOCK_SETTING = 'ledger.locked_through';

    private const CHUNK = 500;

    // ================================================================== posting

    /**
     * @throws InvalidJournalException|\App\Support\Accounting\UnbalancedJournalException library validation
     * @throws \App\Support\Ledger\Exceptions\LedgerException every persistence-level refusal
     */
    public function post(JournalDraft $draft, ?int $createdBy = null): PostedJournal
    {
        $root = $this->businessRoot();
        $rootId = (int) $root->id;

        $posted = $draft->finalize();

        $this->assertNotLocked($root, $posted->accountingDate());
        $branchId = $this->resolveBranch($rootId, $posted->branchId);
        $this->assertAccounts($rootId, $posted);
        $this->assertParties($posted);
        $this->assertSource($posted);
        $reversalOfId = $this->assertReversalLink($posted);

        if ($posted->idempotencyKey !== null) {
            $existing = $this->findIdByIdempotencyKey($rootId, $posted->idempotencyKey);
            if ($existing !== null) {
                return $this->replay($existing, $posted);
            }
        }

        try {
            $result = DB::transaction(function () use ($rootId, $posted, $branchId, $reversalOfId, $createdBy) {
                $last = $this->lockCounter($rootId);

                // re-checked under the business's counter lock: concurrent posts of one business are serialised here
                if ($posted->idempotencyKey !== null) {
                    $existing = $this->findIdByIdempotencyKey($rootId, $posted->idempotencyKey);
                    if ($existing !== null) {
                        return ['replay' => $existing];
                    }
                }
                if ($reversalOfId !== null && $this->isReversed($reversalOfId)) {
                    throw $this->alreadyReversed($reversalOfId);
                }

                $number = $last + 1;
                DB::table('journal_counters')->where('shop_id', $rootId)->update(['last_number' => $number]);

                $id = $this->insertJournal($rootId, $number, $posted, $branchId, $reversalOfId, $createdBy);
                $this->audit($id, $number, $posted, $reversalOfId);

                return ['id' => $id];
            });
        } catch (UniqueConstraintViolationException $e) {
            return $this->afterUniqueViolation($e, $rootId, $posted, $reversalOfId);
        } catch (QueryException $e) {
            throw new LedgerWriteFailedException(
                'The journal could not be stored: the database refused the write. Nothing was posted and no journal number was used.',
                0,
                $e,
            );
        }

        if (isset($result['replay'])) {
            return $this->replay($result['replay'], $posted);
        }

        return $posted->withId($result['id']);
    }

    /**
     * Post the mirror image of a stored journal (PostedJournal::reverse()). Dated on/after the original, same
     * branch, a reason is required. A journal can be reversed once; reversing a reversal is allowed.
     */
    public function reverse(PostedJournal|int $journal, DateTimeImmutable $date, string $memo, ?int $createdBy = null): PostedJournal
    {
        $id = $journal instanceof PostedJournal ? $journal->id : $journal;
        if ($id === null) {
            throw new InvalidArgumentException('Only a stored journal can be reversed; this PostedJournal has no id (post it first).');
        }

        $original = $this->find((int) $id);
        if ($original === null) {
            throw new JournalNotFoundException("Journal id {$id} does not exist in this business; nothing was reversed.");
        }
        if ($this->isReversed((int) $original->id)) {
            throw $this->alreadyReversed((int) $original->id);
        }

        return $this->post($original->reverse($date, $memo), $createdBy);
    }

    // ================================================================== reading journals

    /** The stored journal (lines, parties, branch, source, idempotency key, reversal link), or null. */
    public function find(int $id): ?PostedJournal
    {
        $rootId = (int) $this->businessRoot()->id;
        $row = DB::table('journals')->where('shop_id', $rootId)->where('id', $id)->first();

        if ($row === null) {
            return null;
        }

        return $this->hydrate([$row], $this->accountRefs($rootId), $rootId)[(int) $row->id];
    }

    /**
     * Stream the business's journals in posting order (journal number), a chunk at a time — never everything at
     * once. Selection has exactly the semantics of the library's JournalFilter::apply(): asOf and from are
     * inclusive calendar days, a branch id keeps only that branch's journals (journals without a branch belong to
     * no specific branch), null = no limit.
     *
     * @return Generator<int, PostedJournal>
     */
    public function journals(
        ?DateTimeImmutable $asOf = null,
        ?DateTimeImmutable $from = null,
        int|string|null $branchId = null,
        int $chunkSize = self::CHUNK,
    ): Generator {
        $rootId = (int) $this->businessRoot()->id;
        $this->assertPeriod($asOf, $from);
        $accounts = $this->accountRefs($rootId);
        $lastNumber = 0;

        while (true) {
            $query = DB::table('journals as j')->select('j.*')->where('j.number', '>', $lastNumber)->orderBy('j.number')->limit(max(1, $chunkSize));
            $this->filterJournals($query, $rootId, $asOf, $from, $branchId);
            $rows = $query->get()->all();

            if ($rows === []) {
                return;
            }

            foreach ($this->hydrate($rows, $accounts, $rootId) as $journal) {
                yield $journal;
            }

            $lastNumber = (int) end($rows)->number;
        }
    }

    // ================================================================== reports (SQL aggregates)

    /** Money trial balance (cumulative through $asOf, inclusive), optionally one branch. */
    public function trialBalance(DateTimeImmutable $asOf, int|string|null $branchId = null): TrialBalance
    {
        return $this->trialBalanceFor($asOf, null, $branchId);
    }

    /** Movement trial balance of a period (from and to inclusive). */
    public function periodTrialBalance(DateTimeImmutable $from, DateTimeImmutable $to, int|string|null $branchId = null): TrialBalance
    {
        return $this->trialBalanceFor($to, $from, $branchId);
    }

    public function incomeStatement(DateTimeImmutable $from, DateTimeImmutable $to, int|string|null $branchId = null): IncomeStatement
    {
        return IncomeStatement::from($this->trialBalanceFor($to, $from, $branchId), $from, $to);
    }

    public function balanceSheet(DateTimeImmutable $asOf, int|string|null $branchId = null): BalanceSheet
    {
        return BalanceSheet::from($this->trialBalanceFor($asOf, null, $branchId));
    }

    /**
     * Gold per account (net weight and net fine grams), as GoldBalances::byAccount().
     *
     * @return list<GoldBalance>
     */
    public function goldBalances(?DateTimeImmutable $asOf = null, ?DateTimeImmutable $from = null, int|string|null $branchId = null): array
    {
        return $this->goldAggregate('account', $asOf, $from, $branchId, null, null);
    }

    /** @return list<GoldBalance> as GoldBalances::byParty() */
    public function goldBalancesByParty(?DateTimeImmutable $asOf = null, ?DateTimeImmutable $from = null, int|string|null $branchId = null, ?AccountRef $account = null): array
    {
        return $this->goldAggregate('party', $asOf, $from, $branchId, $account, null);
    }

    /** @return list<GoldBalance> as GoldBalances::byPurity() */
    public function goldBalancesByPurity(?DateTimeImmutable $asOf = null, ?DateTimeImmutable $from = null, int|string|null $branchId = null, ?AccountRef $account = null, ?PartyRef $party = null): array
    {
        return $this->goldAggregate('purity', $asOf, $from, $branchId, $account, $party);
    }

    /** A party's money balance per account AND gold balance per (account, purity) — two separate results. */
    public function partyBalances(PartyRef $party, ?DateTimeImmutable $asOf = null, int|string|null $branchId = null): PartyBalances
    {
        $rootId = (int) $this->businessRoot()->id;
        $accounts = $this->accountRefs($rootId);
        $partyId = $this->partyIdForQuery($party);

        $money = DB::table('journal_money_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('l.shop_id', $rootId)->where('l.party_type', $party->type->value)->where('l.party_id', $partyId)
            ->groupBy('l.account_id')
            ->select('l.account_id')
            ->selectRaw(LedgerSql::sum("CASE WHEN l.side = 'D' THEN l.amount ELSE 0 END", LedgerSql::MONEY_SCALE).' as d')
            ->selectRaw(LedgerSql::sum("CASE WHEN l.side = 'C' THEN l.amount ELSE 0 END", LedgerSql::MONEY_SCALE).' as c');
        $this->filterJournals($money, $rootId, $asOf, null, $branchId);

        $moneyRows = [];
        foreach ($money->get() as $r) {
            $moneyRows[] = new TrialBalanceRow(
                $this->accountFrom($accounts, $r->account_id),
                LedgerSql::decimal($r->d, LedgerSql::MONEY_SCALE),
                LedgerSql::decimal($r->c, LedgerSql::MONEY_SCALE),
            );
        }
        usort($moneyRows, static fn (TrialBalanceRow $a, TrialBalanceRow $b): int => strnatcmp($a->account->code, $b->account->code) ?: strnatcmp($a->account->key(), $b->account->key()));

        $gold = $this->goldSums($rootId, $asOf, null, $branchId, ['l.account_id', 'l.purity'], null, $party);
        $goldRows = [];
        foreach ($gold as $g) {
            $account = $this->accountFrom($accounts, $g['cols']['account_id']);
            $goldRows[] = [
                'sort' => $account->code."\x1f".$g['cols']['purity'],
                'row' => new GoldBalance($account->key().'|'.$g['cols']['purity'], $account, $party, $g['cols']['purity'], ...$g['sums']),
            ];
        }
        usort($goldRows, static fn (array $a, array $b): int => strnatcmp($a['sort'], $b['sort']));

        return new PartyBalances($party, $asOf, $moneyRows, array_map(static fn (array $r): GoldBalance => $r['row'], $goldRows));
    }

    /**
     * partyBalances() for MANY parties of one type in two grouped queries (money by party+account, gold by
     * party+account+purity), for list screens. Same rows, same order, same exact figures as calling partyBalances() for
     * each party (proven in tests/Feature/LedgerScreens/LedgerIndexBatchTest.php).
     *
     * @param  list<PartyRef>  $parties  all of the same party type
     * @return array<int, PartyBalances> keyed by party id
     */
    public function partyBalancesMany(array $parties, ?DateTimeImmutable $asOf = null, int|string|null $branchId = null): array
    {
        if ($parties === []) {
            return [];
        }
        $type = $parties[0]->type;
        $ids = [];
        foreach ($parties as $p) {
            if ($p->type !== $type) {
                throw new InvalidArgumentException('partyBalancesMany() needs parties of one type.');
            }
            $ids[$this->partyIdForQuery($p)] = $p;
        }
        $rootId = (int) $this->businessRoot()->id;
        $accounts = $this->accountRefs($rootId);

        $money = DB::table('journal_money_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('l.shop_id', $rootId)->where('l.party_type', $type->value)->whereIn('l.party_id', array_keys($ids))
            ->groupBy('l.party_id', 'l.account_id')
            ->select('l.party_id', 'l.account_id')
            ->selectRaw(LedgerSql::sum("CASE WHEN l.side = 'D' THEN l.amount ELSE 0 END", LedgerSql::MONEY_SCALE).' as d')
            ->selectRaw(LedgerSql::sum("CASE WHEN l.side = 'C' THEN l.amount ELSE 0 END", LedgerSql::MONEY_SCALE).' as c');
        $this->filterJournals($money, $rootId, $asOf, null, $branchId);
        $moneyRows = [];
        foreach ($money->get() as $r) {
            $moneyRows[(int) $r->party_id][] = new TrialBalanceRow(
                $this->accountFrom($accounts, $r->account_id),
                LedgerSql::decimal($r->d, LedgerSql::MONEY_SCALE),
                LedgerSql::decimal($r->c, LedgerSql::MONEY_SCALE),
            );
        }

        $gold = DB::table('journal_gold_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('l.shop_id', $rootId)->where('l.party_type', $type->value)->whereIn('l.party_id', array_keys($ids))
            ->groupBy('l.party_id', 'l.account_id', 'l.purity')
            ->select('l.party_id', 'l.account_id', 'l.purity')
            ->selectRaw(LedgerSql::sum("CASE WHEN l.direction = 'in' THEN l.weight_grams ELSE 0 END", LedgerSql::GRAMS_SCALE).' as in_w')
            ->selectRaw(LedgerSql::sum("CASE WHEN l.direction = 'out' THEN l.weight_grams ELSE 0 END", LedgerSql::GRAMS_SCALE).' as out_w')
            ->selectRaw(LedgerSql::sum("CASE WHEN l.direction = 'in' THEN l.fine_grams ELSE 0 END", LedgerSql::GRAMS_SCALE).' as in_f')
            ->selectRaw(LedgerSql::sum("CASE WHEN l.direction = 'out' THEN l.fine_grams ELSE 0 END", LedgerSql::GRAMS_SCALE).' as out_f');
        $this->filterJournals($gold, $rootId, $asOf, null, $branchId);
        $goldRows = [];
        foreach ($gold->get() as $r) {
            $pid = (int) $r->party_id;
            $account = $this->accountFrom($accounts, $r->account_id);
            $goldRows[$pid][] = [
                'sort' => $account->code."\x1f".$r->purity,
                'row' => new GoldBalance($account->key().'|'.$r->purity, $account, $ids[$pid], $r->purity,
                    LedgerSql::decimal($r->in_w, LedgerSql::GRAMS_SCALE), LedgerSql::decimal($r->out_w, LedgerSql::GRAMS_SCALE),
                    LedgerSql::decimal($r->in_f, LedgerSql::GRAMS_SCALE), LedgerSql::decimal($r->out_f, LedgerSql::GRAMS_SCALE)),
            ];
        }

        $out = [];
        foreach ($ids as $pid => $ref) {
            $m = $moneyRows[$pid] ?? [];
            usort($m, static fn (TrialBalanceRow $a, TrialBalanceRow $b): int => strnatcmp($a->account->code, $b->account->code) ?: strnatcmp($a->account->key(), $b->account->key()));
            $g = $goldRows[$pid] ?? [];
            usort($g, static fn (array $a, array $b): int => strnatcmp($a['sort'], $b['sort']));
            $out[$pid] = new PartyBalances($ref, $asOf, $m, array_map(static fn (array $r): GoldBalance => $r['row'], $g));
        }

        return $out;
    }

    /** A party's chronological MONEY statement on one account, as PartyLedger::moneyStatement(). */
    public function moneyStatement(PartyRef $party, AccountRef $account, ?DateTimeImmutable $from = null, ?DateTimeImmutable $to = null, int|string|null $branchId = null): MoneyStatement
    {
        if ($account->unit !== Unit::Money) {
            throw new InvalidArgumentException("moneyStatement() needs a money account; {$account->label()} is a gold account (use goldStatement()).");
        }
        $this->assertPeriod($to, $from);
        $rootId = (int) $this->businessRoot()->id;
        $partyId = $this->partyIdForQuery($party);
        $debitNormal = $account->type->isDebitNormal();

        $base = fn () => DB::table('journal_money_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('l.shop_id', $rootId)->where('l.account_id', $account->id)
            ->where('l.party_type', $party->type->value)->where('l.party_id', $partyId);

        $opening = Decimal::zero();
        if ($from !== null) {
            $q = $base()->where('j.accounting_date', '<', $from->format('Y-m-d'))
                ->selectRaw(LedgerSql::sum("CASE WHEN l.side = 'D' THEN l.amount ELSE -l.amount END", LedgerSql::MONEY_SCALE).' as net');
            $this->filterJournals($q, $rootId, $to, null, $branchId);
            $net = LedgerSql::decimal($q->value('net'), LedgerSql::MONEY_SCALE);
            $opening = $debitNormal ? $net : $net->neg();
        }

        $q = $base()->select('j.id as journal_id', 'j.accounting_date', 'j.source_type', 'j.source_id', 'j.memo as journal_memo', 'l.side', 'l.memo')
            ->selectRaw(LedgerSql::value('l.amount', LedgerSql::MONEY_SCALE).' as amount')
            ->orderBy('j.accounting_date')->orderBy('j.number')->orderBy('l.id');
        $this->filterJournals($q, $rootId, $to, $from, $branchId);

        $balance = $opening;
        $rows = [];
        foreach ($q->cursor() as $r) {
            $amount = LedgerSql::decimal($r->amount, LedgerSql::MONEY_SCALE);
            $isDebit = $r->side === 'D';
            $towardsDebit = $isDebit ? $amount : $amount->neg();
            $balance = $balance->add($debitNormal ? $towardsDebit : $towardsDebit->neg());

            $rows[] = new MoneyStatementRow(
                $this->dateOf($r->accounting_date),
                (int) $r->journal_id,
                $r->source_type,
                $r->source_id,
                $r->memo ?? (string) $r->journal_memo,
                $isDebit ? $amount : Decimal::zero(),
                $isDebit ? Decimal::zero() : $amount,
                $balance,
            );
        }

        return new MoneyStatement($party, $account, $from, $to, $opening, $rows);
    }

    /** A party's chronological GOLD statement on one gold account (optionally one purity), as PartyLedger::goldStatement(). */
    public function goldStatement(PartyRef $party, AccountRef $account, ?DateTimeImmutable $from = null, ?DateTimeImmutable $to = null, ?string $purity = null, int|string|null $branchId = null): GoldStatement
    {
        if ($account->unit !== Unit::Gold) {
            throw new InvalidArgumentException("goldStatement() needs a gold account; {$account->label()} is a money account (use moneyStatement()).");
        }
        $this->assertPeriod($to, $from);
        $rootId = (int) $this->businessRoot()->id;
        $partyId = $this->partyIdForQuery($party);
        $debitNormal = $account->type->isDebitNormal();
        $purity = $purity === null ? null : strtoupper(trim($purity));

        $base = function () use ($rootId, $account, $party, $partyId, $purity) {
            $q = DB::table('journal_gold_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')
                ->where('l.shop_id', $rootId)->where('l.account_id', $account->id)
                ->where('l.party_type', $party->type->value)->where('l.party_id', $partyId);

            return $purity === null ? $q : $q->where('l.purity', $purity);
        };
        $orient = static function (Decimal $towardsIn) use ($debitNormal): Decimal {
            return $debitNormal ? $towardsIn : $towardsIn->neg();
        };

        $weight = Decimal::zero();
        $fine = Decimal::zero();
        if ($from !== null) {
            $q = $base()->where('j.accounting_date', '<', $from->format('Y-m-d'))
                ->selectRaw(LedgerSql::sum("CASE WHEN l.direction = 'in' THEN l.weight_grams ELSE -l.weight_grams END", LedgerSql::GRAMS_SCALE).' as w')
                ->selectRaw(LedgerSql::sum("CASE WHEN l.direction = 'in' THEN l.fine_grams ELSE -l.fine_grams END", LedgerSql::GRAMS_SCALE).' as f');
            $this->filterJournals($q, $rootId, $to, null, $branchId);
            $sums = $q->first();
            $weight = $orient(LedgerSql::decimal($sums->w, LedgerSql::GRAMS_SCALE));
            $fine = $orient(LedgerSql::decimal($sums->f, LedgerSql::GRAMS_SCALE));
        }
        $openingWeight = $weight;
        $openingFine = $fine;

        $q = $base()->select('j.id as journal_id', 'j.accounting_date', 'j.source_type', 'j.source_id', 'j.memo as journal_memo', 'l.direction', 'l.purity', 'l.memo')
            ->selectRaw(LedgerSql::value('l.weight_grams', LedgerSql::GRAMS_SCALE).' as w')
            ->selectRaw(LedgerSql::value('l.fine_grams', LedgerSql::GRAMS_SCALE).' as f')
            ->orderBy('j.accounting_date')->orderBy('j.number')->orderBy('l.id');
        $this->filterJournals($q, $rootId, $to, $from, $branchId);

        $rows = [];
        foreach ($q->cursor() as $r) {
            $w = LedgerSql::decimal($r->w, LedgerSql::GRAMS_SCALE);
            $f = LedgerSql::decimal($r->f, LedgerSql::GRAMS_SCALE);
            $in = $r->direction === 'in';
            $weight = $weight->add($orient($in ? $w : $w->neg()));
            $fine = $fine->add($orient($in ? $f : $f->neg()));

            $rows[] = new GoldStatementRow(
                $this->dateOf($r->accounting_date),
                (int) $r->journal_id,
                $r->source_type,
                $r->source_id,
                $r->memo ?? (string) $r->journal_memo,
                (string) $r->purity,
                $in ? $w : Decimal::zero(),
                $in ? Decimal::zero() : $w,
                $in ? $f : Decimal::zero(),
                $in ? Decimal::zero() : $f,
                $weight,
                $fine,
            );
        }

        return new GoldStatement($party, $account, $purity, $from, $to, $openingWeight, $openingFine, $rows);
    }

    // ================================================================== lock date

    /** The business's lock date ('Y-m-d') or null when nothing is locked. */
    public function lockedThrough(): ?string
    {
        return $this->readLockDate($this->businessRoot());
    }

    // ================================================================== overridable seam

    /**
     * Id of this business's journal with the given idempotency key, or null.
     * Protected so a test can simulate the window in which a concurrent request has not committed yet.
     */
    protected function findIdByIdempotencyKey(int $rootId, string $key): ?int
    {
        $id = DB::table('journals')->where('shop_id', $rootId)->where('idempotency_key', $key)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** Has this journal already been reversed? Protected for the same reason (a concurrent reversal not committed yet). */
    protected function isReversed(int $journalId): bool
    {
        return DB::table('journals')->where('reversal_of_id', $journalId)->exists();
    }

    // ================================================================== internals: posting

    private function businessRoot(): Shop
    {
        $shop = Tenancy::shop();
        if (! $shop) {
            throw new NoTenantException('The ledger needs a tenant: no shop is resolved for this request (use Tenancy::set() in console/queue contexts).');
        }

        // read fresh: the lock date must never come from a stale cached model
        $root = Shop::withoutGlobalScopes()->find($shop->businessRootId());
        if (! $root) {
            throw new NoTenantException("The business root shop {$shop->businessRootId()} does not exist.");
        }

        return $root;
    }

    private function readLockDate(Shop $root): ?string
    {
        $value = $root->setting(self::LOCK_SETTING);
        if ($value === null || $value === '') {
            return null;
        }

        $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new LedgerLockedException(sprintf(
                "The business's lock date setting %s is not a valid 'Y-m-d' date (%s); posting is refused until it is corrected.",
                self::LOCK_SETTING,
                is_scalar($value) ? (string) $value : get_debug_type($value),
            ));
        }

        return $value;
    }

    private function assertNotLocked(Shop $root, string $day): void
    {
        $locked = $this->readLockDate($root);
        if ($locked !== null && $day <= $locked) {
            throw new LedgerLockedException("The books are locked through {$locked}: a journal dated {$day} cannot be posted. Date it after {$locked}.");
        }
    }

    private function resolveBranch(int $rootId, int|string|null $branchId): ?int
    {
        if ($branchId === null) {
            return null;
        }

        $id = $this->positiveInt($branchId);
        $ok = $id !== null && DB::table('shops')->where('id', $id)
            ->where(fn ($q) => $q->where('id', $rootId)->orWhere('parent_shop_id', $rootId))->exists();

        if (! $ok) {
            throw new InvalidBranchException("Branch {$branchId} is not this business's main shop or one of its branches; nothing was posted.");
        }

        return $id;
    }

    private function assertAccounts(int $rootId, PostedJournal $posted): void
    {
        /** @var list<AccountRef> $refs */
        $refs = [];
        foreach ($posted->moneyLines as $line) {
            $refs[] = $line->account;
        }
        foreach ($posted->goldLines as $line) {
            $refs[] = $line->account;
        }

        $ids = [];
        foreach ($refs as $ref) {
            $id = $this->positiveInt($ref->id);
            if ($id !== null) {
                $ids[$id] = $id;
            }
        }

        $rows = $ids === [] ? collect() : DB::table('accounts')->where('shop_id', $rootId)->whereIn('id', array_values($ids))->get()->keyBy('id');

        foreach ($refs as $ref) {
            $id = $this->positiveInt($ref->id);
            $row = $id === null ? null : $rows->get($id);
            if ($row === null) {
                throw new UnknownAccountException("Account {$ref->label()} (id {$ref->id}) does not exist in this business; nothing was posted.");
            }

            $dbRef = $this->refFromRow($row);
            try {
                $dbRef->assertSameDefinition($ref);
            } catch (LedgerIntegrityException $e) {
                throw new AccountMismatchException(sprintf(
                    'Account %s is %s/%s in the database but the draft uses it as %s/%s; nothing was posted.',
                    $dbRef->label(),
                    $dbRef->type->value,
                    $dbRef->unit->value,
                    $ref->type->value,
                    $ref->unit->value,
                ), 0, $e);
            }

            if (! (bool) $row->is_active && $posted->reversalOf === null) {
                throw new InactiveAccountException("Account {$dbRef->label()} is deactivated; nothing was posted. Reactivate it or use another account.");
            }
        }
    }

    private function assertParties(PostedJournal $posted): void
    {
        foreach ([...$posted->moneyLines, ...$posted->goldLines] as $line) {
            if ($line->party !== null && $this->positiveInt($line->party->id) === null) {
                throw new InvalidPartyException("Party id '{$line->party->id}' ({$line->party->type->value}) cannot be stored: party ids are positive integers.");
            }
        }
    }

    private function assertSource(PostedJournal $posted): void
    {
        if ($posted->sourceId !== null && mb_strlen((string) $posted->sourceId) > 64) {
            throw new InvalidArgumentException('Source id must be at most 64 characters, got '.mb_strlen((string) $posted->sourceId).'.');
        }
    }

    /** For a reversal: the original must be stored in this business, and the draft must mirror the STORED version. */
    private function assertReversalLink(PostedJournal $posted): ?int
    {
        if ($posted->reversalOf === null) {
            return null;
        }

        $id = $posted->reversalOf->id === null ? null : $this->positiveInt($posted->reversalOf->id);
        if ($id === null) {
            throw new InvalidArgumentException('A reversal can only reverse a stored journal; its original has no id.');
        }

        $stored = $this->find($id);
        if ($stored === null) {
            throw new JournalNotFoundException("The journal being reversed (id {$id}) does not exist in this business; nothing was posted.");
        }

        // re-validate against what the database holds, not against what the caller claims the original was
        $draft = JournalDraft::on($posted->date, $posted->memo)->withReversalOf($stored)->withBranch($posted->branchId);
        foreach ($posted->moneyLines as $line) {
            $draft = $draft->moneyLine($line);
        }
        foreach ($posted->goldLines as $line) {
            $draft = $draft->goldLine($line);
        }
        $draft->validate();

        return $id;
    }

    private function lockCounter(int $rootId): int
    {
        DB::table('journal_counters')->insertOrIgnore(['shop_id' => $rootId, 'last_number' => 0]);

        return (int) DB::table('journal_counters')->where('shop_id', $rootId)->lockForUpdate()->value('last_number');
    }

    private function insertJournal(int $rootId, int $number, PostedJournal $posted, ?int $branchId, ?int $reversalOfId, ?int $createdBy): int
    {
        $request = app()->bound('request') ? request() : null;

        $id = (int) DB::table('journals')->insertGetId([
            'shop_id' => $rootId,
            'branch_id' => $branchId,
            'number' => $number,
            'accounting_date' => $posted->accountingDate(),
            'posted_at' => now()->format('Y-m-d H:i:s.u'),
            'memo' => $posted->memo,
            'source_type' => $posted->sourceType,
            'source_id' => $posted->sourceId === null ? null : (string) $posted->sourceId,
            'idempotency_key' => $posted->idempotencyKey,
            'reversal_of_id' => $reversalOfId,
            'created_by' => $createdBy,
            'impersonator_admin_id' => $request && $request->hasSession() ? $request->session()->get('impersonating_admin_id') : null,
        ]);

        $money = [];
        foreach ($posted->moneyLines as $line) {
            $money[] = [
                'journal_id' => $id,
                'shop_id' => $rootId,
                'account_id' => (int) $line->account->id,
                'side' => $line->side === Side::Debit ? 'D' : 'C',
                'amount' => $line->amount->toScale(MoneyLine::SCALE),
                'party_type' => $line->party?->type->value,
                'party_id' => $line->party === null ? null : (int) $line->party->id,
                'memo' => $line->memo === null ? null : mb_substr($line->memo, 0, 255),
            ];
        }
        if ($money !== []) {
            DB::table('journal_money_lines')->insert($money);
        }

        $gold = [];
        foreach ($posted->goldLines as $line) {
            $gold[] = [
                'journal_id' => $id,
                'shop_id' => $rootId,
                'account_id' => (int) $line->account->id,
                'direction' => $line->direction->value,
                'purity' => $line->purity,
                'weight_grams' => $line->weightGrams->toScale(GoldLine::SCALE),
                'fine_grams' => $line->fineGrams->toScale(GoldLine::SCALE),
                'party_type' => $line->party?->type->value,
                'party_id' => $line->party === null ? null : (int) $line->party->id,
                'memo' => $line->memo === null ? null : mb_substr($line->memo, 0, 255),
            ];
        }
        if ($gold !== []) {
            DB::table('journal_gold_lines')->insert($gold);
        }

        return $id;
    }

    private function audit(int $id, int $number, PostedJournal $posted, ?int $reversalOfId): void
    {
        $reversedNumber = $reversalOfId === null ? null : (int) DB::table('journals')->where('id', $reversalOfId)->value('number');

        Activity::log(
            $reversalOfId === null ? 'ledger.post' : 'ledger.reverse',
            $reversalOfId === null ? "Journal #{$number} posted" : "Journal #{$number} posted, reversing journal #{$reversedNumber}",
            Journal::withoutGlobalScopes()->find($id),
            [
                'journal_id' => $id,
                'number' => $number,
                'accounting_date' => $posted->accountingDate(),
                'money_total' => $posted->hasMoney() ? $posted->totalDebit()->toScale(MoneyLine::SCALE) : null,
                'fine_grams_total' => $posted->hasGold() ? $posted->totalFineIn()->toScale(GoldLine::SCALE) : null,
                'money_lines' => count($posted->moneyLines),
                'gold_lines' => count($posted->goldLines),
                'source_type' => $posted->sourceType,
                'source_id' => $posted->sourceId === null ? null : (string) $posted->sourceId,
                'branch_id' => $posted->branchId === null ? null : (string) $posted->branchId,
                'reversal_of_number' => $reversedNumber,
            ],
            sensitive: true,
        );
    }

    private function afterUniqueViolation(UniqueConstraintViolationException $e, int $rootId, PostedJournal $posted, ?int $reversalOfId): PostedJournal
    {
        $message = $e->getMessage();

        if ($posted->idempotencyKey !== null && str_contains($message, 'idempotency_key')) {
            // a concurrent post with the same key committed first: return it (or refuse if it differs)
            $id = DB::table('journals')->where('shop_id', $rootId)->where('idempotency_key', $posted->idempotencyKey)->value('id');
            if ($id !== null) {
                return $this->replay((int) $id, $posted);
            }
        }

        if ($reversalOfId !== null && str_contains($message, 'reversal_of_id')) {
            throw $this->alreadyReversed($reversalOfId, $e);
        }

        throw new LedgerWriteFailedException(
            'The journal could not be stored because it collided with another posting (unique constraint). Nothing was posted; retry the operation.',
            0,
            $e,
        );
    }

    private function alreadyReversed(int $originalId, ?\Throwable $previous = null): AlreadyReversedException
    {
        $original = DB::table('journals')->where('id', $originalId)->first(['number']);
        $by = DB::table('journals')->where('reversal_of_id', $originalId)->first(['number']);

        return new AlreadyReversedException(sprintf(
            'Journal #%s has already been reversed%s; a journal can be reversed only once. To restore its effect, reverse the reversal.',
            $original?->number ?? "id {$originalId}",
            $by ? " by journal #{$by->number}" : '',
        ), 0, $previous);
    }

    /** Idempotent re-post: return the stored journal when the content is identical, refuse otherwise. */
    private function replay(int $existingId, PostedJournal $posted): PostedJournal
    {
        $existing = $this->find($existingId);
        if ($existing === null) {
            throw new CorruptLedgerException("Journal id {$existingId} holds idempotency key '{$posted->idempotencyKey}' but cannot be read back.");
        }

        $a = self::fingerprint($existing);
        $b = self::fingerprint($posted);
        $different = array_keys(array_filter($a, static fn ($value, $field) => $value !== $b[$field], ARRAY_FILTER_USE_BOTH));

        if ($different !== []) {
            throw new IdempotencyConflictException(sprintf(
                "Idempotency key '%s' was already used by journal id %d with different content (%s differ); nothing was posted. Use a new key for a different posting.",
                $posted->idempotencyKey,
                $existingId,
                implode(', ', $different),
            ));
        }

        return $existing;
    }

    /** @return array<string, mixed> everything that defines a journal's effect, in canonical form */
    private static function fingerprint(PostedJournal $j): array
    {
        $money = array_map(static fn (MoneyLine $l): string => $l->signature(), $j->moneyLines);
        $gold = array_map(static fn (GoldLine $l): string => $l->signature(), $j->goldLines);
        sort($money);
        sort($gold);

        return [
            'accounting date' => $j->accountingDate(),
            'memo' => $j->memo,
            'source' => $j->sourceType === null ? null : $j->sourceType.':'.$j->sourceId,
            'branch' => $j->branchId === null ? null : (string) $j->branchId,
            'reversed journal' => $j->reversalOf?->id === null ? null : (string) $j->reversalOf->id,
            'money lines' => $money,
            'gold lines' => $gold,
        ];
    }

    // ================================================================== internals: reading

    /** @return array<int, AccountRef> every account of the business, by id */
    private function accountRefs(int $rootId): array
    {
        $refs = [];
        foreach (DB::table('accounts')->where('shop_id', $rootId)->get() as $row) {
            $refs[(int) $row->id] = $this->refFromRow($row);
        }

        return $refs;
    }

    private function refFromRow(object $row): AccountRef
    {
        $type = AccountType::tryFrom((string) $row->type);
        $unit = Unit::tryFrom((string) $row->unit);
        if ($type === null || $unit === null) {
            throw new CorruptLedgerException("Account id {$row->id} has an invalid type/unit ({$row->type}/{$row->unit}).");
        }

        return new AccountRef((int) $row->id, (string) $row->code, (string) $row->name_en, $type, $unit);
    }

    /** @param array<int, AccountRef> $accounts */
    private function accountFrom(array $accounts, mixed $id): AccountRef
    {
        $ref = $accounts[(int) $id] ?? null;
        if ($ref === null) {
            throw new CorruptLedgerException("A journal line of this business points at account id {$id}, which is not one of its accounts.");
        }

        return $ref;
    }

    /**
     * Rebuild PostedJournals from stored rows, going through the library's own validation (finalize()), so a
     * tampered journal can never be returned as if it were valid.
     *
     * @param  list<object>  $rows  journal rows of ONE business
     * @param  array<int, AccountRef>  $accounts
     * @return array<int, PostedJournal> by id, in input order
     */
    private function hydrate(array $rows, array $accounts, int $rootId): array
    {
        $ids = array_map(static fn (object $r): int => (int) $r->id, $rows);

        $money = [];
        $moneyQuery = DB::table('journal_money_lines')->whereIn('journal_id', $ids)->orderBy('id')
            ->select('id', 'journal_id', 'account_id', 'side', 'party_type', 'party_id', 'memo')
            ->selectRaw(LedgerSql::value('amount', LedgerSql::MONEY_SCALE).' as amount');
        foreach ($moneyQuery->get() as $l) {
            $money[(int) $l->journal_id][] = $l;
        }

        $gold = [];
        $goldQuery = DB::table('journal_gold_lines')->whereIn('journal_id', $ids)->orderBy('id')
            ->select('id', 'journal_id', 'account_id', 'direction', 'purity', 'party_type', 'party_id', 'memo')
            ->selectRaw(LedgerSql::value('weight_grams', LedgerSql::GRAMS_SCALE).' as weight')
            ->selectRaw(LedgerSql::value('fine_grams', LedgerSql::GRAMS_SCALE).' as fine');
        foreach ($goldQuery->get() as $l) {
            $gold[(int) $l->journal_id][] = $l;
        }

        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            try {
                $draft = JournalDraft::on($this->dateOf($row->accounting_date), (string) $row->memo);
                if ($row->source_type !== null && $row->source_id !== null) {
                    $draft = $draft->withSource($row->source_type, $row->source_id);
                }
                $draft = $draft->withIdempotencyKey($row->idempotency_key)
                    ->withBranch($row->branch_id === null ? null : (int) $row->branch_id);

                if ($row->reversal_of_id !== null) {
                    $original = $out[(int) $row->reversal_of_id] ?? $this->findInBusiness((int) $row->reversal_of_id, $accounts, $rootId);
                    $draft = $draft->withReversalOf($original);
                }

                foreach ($money[$id] ?? [] as $l) {
                    $draft = $draft->moneyLine(new MoneyLine(
                        $this->accountFrom($accounts, $l->account_id),
                        $l->side === 'D' ? Side::Debit : ($l->side === 'C' ? Side::Credit : throw new CorruptLedgerException("Money line {$l->id} has side '{$l->side}'.")),
                        LedgerSql::decimal($l->amount, LedgerSql::MONEY_SCALE),
                        $this->partyFrom($l),
                        $l->memo,
                    ));
                }
                foreach ($gold[$id] ?? [] as $l) {
                    $draft = $draft->goldLine(new GoldLine(
                        $this->accountFrom($accounts, $l->account_id),
                        Direction::tryFrom((string) $l->direction) ?? throw new CorruptLedgerException("Gold line {$l->id} has direction '{$l->direction}'."),
                        (string) $l->purity,
                        LedgerSql::decimal($l->weight, LedgerSql::GRAMS_SCALE),
                        LedgerSql::decimal($l->fine, LedgerSql::GRAMS_SCALE),
                        $this->partyFrom($l),
                        $l->memo,
                    ));
                }

                $out[$id] = $draft->finalize()->withId($id);
            } catch (InvalidJournalException|InvalidArgumentException|LedgerIntegrityException $e) {
                throw new CorruptLedgerException(
                    "Stored journal #{$row->number} (id {$id}) no longer forms a valid journal: {$e->getMessage()} Run php artisan zaylotix:ledger:verify.",
                    0,
                    $e,
                );
            }
        }

        return $out;
    }

    /** @param array<int, AccountRef> $accounts */
    private function findInBusiness(int $id, array $accounts, int $rootId): PostedJournal
    {
        $row = DB::table('journals')->where('shop_id', $rootId)->where('id', $id)->first();
        if ($row === null) {
            throw new CorruptLedgerException("A journal reverses journal id {$id}, which is not part of this business.");
        }

        return $this->hydrate([$row], $accounts, $rootId)[$id];
    }

    private function partyFrom(object $line): ?PartyRef
    {
        if ($line->party_type === null && $line->party_id === null) {
            return null;
        }

        $type = PartyType::tryFrom((string) $line->party_type);
        if ($type === null || $line->party_id === null) {
            throw new CorruptLedgerException("Line {$line->id} has an incomplete or unknown party ({$line->party_type}:{$line->party_id}).");
        }

        return new PartyRef($type, (int) $line->party_id);
    }

    private function dateOf(mixed $stored): DateTimeImmutable
    {
        return new DateTimeImmutable(substr((string) $stored, 0, 10).' 00:00:00', new DateTimeZone((string) config('app.timezone')));
    }

    /** Apply the JournalFilter semantics (by calendar day, branch) to a query aliasing journals as `j`. */
    private function filterJournals(Builder $query, int $rootId, ?DateTimeImmutable $asOf, ?DateTimeImmutable $from, int|string|null $branchId): void
    {
        $query->where('j.shop_id', $rootId);
        if ($asOf !== null) {
            $query->where('j.accounting_date', '<=', $asOf->format('Y-m-d'));
        }
        if ($from !== null) {
            $query->where('j.accounting_date', '>=', $from->format('Y-m-d'));
        }
        if ($branchId !== null) {
            $id = $this->positiveInt($branchId);
            $id === null ? $query->whereRaw('1 = 0') : $query->where('j.branch_id', $id);
        }
    }

    private function assertPeriod(?DateTimeImmutable $asOf, ?DateTimeImmutable $from): void
    {
        if ($asOf !== null && $from !== null && $from->format('Y-m-d') > $asOf->format('Y-m-d')) {
            throw new InvalidArgumentException("The period start ({$from->format('Y-m-d')}) is after its end ({$asOf->format('Y-m-d')}).");
        }
    }

    private function trialBalanceFor(?DateTimeImmutable $asOf, ?DateTimeImmutable $from, int|string|null $branchId): TrialBalance
    {
        $this->assertPeriod($asOf, $from);
        $rootId = (int) $this->businessRoot()->id;
        $accounts = $this->accountRefs($rootId);

        $q = DB::table('journal_money_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('l.shop_id', $rootId)
            ->groupBy('l.account_id')
            ->select('l.account_id')
            ->selectRaw(LedgerSql::sum("CASE WHEN l.side = 'D' THEN l.amount ELSE 0 END", LedgerSql::MONEY_SCALE).' as d')
            ->selectRaw(LedgerSql::sum("CASE WHEN l.side = 'C' THEN l.amount ELSE 0 END", LedgerSql::MONEY_SCALE).' as c');
        $this->filterJournals($q, $rootId, $asOf, $from, $branchId);

        $totals = [];
        foreach ($q->get() as $r) {
            $totals[] = [
                'account' => $this->accountFrom($accounts, $r->account_id),
                'debit' => LedgerSql::decimal($r->d, LedgerSql::MONEY_SCALE),
                'credit' => LedgerSql::decimal($r->c, LedgerSql::MONEY_SCALE),
            ];
        }

        return TrialBalance::fromTotals($totals, $asOf, $from);
    }

    /**
     * SUM of in/out weight and fine grams grouped by the given columns.
     *
     * @param  list<string>  $groupBy  qualified columns of `l`
     * @return list<array{cols: array<string, mixed>, sums: array{0: Decimal, 1: Decimal, 2: Decimal, 3: Decimal}}> sums = inW, outW, inF, outF
     */
    private function goldSums(int $rootId, ?DateTimeImmutable $asOf, ?DateTimeImmutable $from, int|string|null $branchId, array $groupBy, ?AccountRef $account, ?PartyRef $party, bool $partyRequired = false): array
    {
        $this->assertPeriod($asOf, $from);
        $q = DB::table('journal_gold_lines as l')->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('l.shop_id', $rootId)
            ->groupBy($groupBy)
            ->select($groupBy)
            ->selectRaw(LedgerSql::sum("CASE WHEN l.direction = 'in' THEN l.weight_grams ELSE 0 END", LedgerSql::GRAMS_SCALE).' as in_w')
            ->selectRaw(LedgerSql::sum("CASE WHEN l.direction = 'out' THEN l.weight_grams ELSE 0 END", LedgerSql::GRAMS_SCALE).' as out_w')
            ->selectRaw(LedgerSql::sum("CASE WHEN l.direction = 'in' THEN l.fine_grams ELSE 0 END", LedgerSql::GRAMS_SCALE).' as in_f')
            ->selectRaw(LedgerSql::sum("CASE WHEN l.direction = 'out' THEN l.fine_grams ELSE 0 END", LedgerSql::GRAMS_SCALE).' as out_f');
        $this->filterJournals($q, $rootId, $asOf, $from, $branchId);

        if ($account !== null) {
            $id = $this->positiveInt($account->id);
            $id === null ? $q->whereRaw('1 = 0') : $q->where('l.account_id', $id);
        }
        if ($party !== null) {
            $q->where('l.party_type', $party->type->value)->where('l.party_id', $this->partyIdForQuery($party));
        } elseif ($partyRequired) {
            $q->whereNotNull('l.party_type')->whereNotNull('l.party_id');
        }

        $out = [];
        foreach ($q->get() as $r) {
            $cols = [];
            foreach ($groupBy as $column) {
                $name = substr($column, strpos($column, '.') + 1);
                $cols[$name] = $r->{$name};
            }
            $out[] = ['cols' => $cols, 'sums' => [
                LedgerSql::decimal($r->in_w, LedgerSql::GRAMS_SCALE),
                LedgerSql::decimal($r->out_w, LedgerSql::GRAMS_SCALE),
                LedgerSql::decimal($r->in_f, LedgerSql::GRAMS_SCALE),
                LedgerSql::decimal($r->out_f, LedgerSql::GRAMS_SCALE),
            ]];
        }

        return $out;
    }

    /** @return list<GoldBalance> */
    private function goldAggregate(string $by, ?DateTimeImmutable $asOf, ?DateTimeImmutable $from, int|string|null $branchId, ?AccountRef $account, ?PartyRef $party): array
    {
        $rootId = (int) $this->businessRoot()->id;
        $accounts = $this->accountRefs($rootId);

        $groupBy = match ($by) {
            'account' => ['l.account_id'],
            'party' => ['l.party_type', 'l.party_id'],
            'purity' => ['l.purity'],
        };

        $rows = [];
        foreach ($this->goldSums($rootId, $asOf, $from, $branchId, $groupBy, $account, $party, $by === 'party') as $g) {
            [$key, $sort, $acc, $pty, $purity] = match ($by) {
                'account' => (function () use ($accounts, $g) {
                    $ref = $this->accountFrom($accounts, $g['cols']['account_id']);

                    return [$ref->key(), $ref->code, $ref, null, null];
                })(),
                'party' => (function () use ($g) {
                    $ref = $this->partyFrom((object) ['id' => '-', 'party_type' => $g['cols']['party_type'], 'party_id' => $g['cols']['party_id']]);

                    return [$ref->key(), $ref->key(), null, $ref, null];
                })(),
                'purity' => [(string) $g['cols']['purity'], (string) $g['cols']['purity'], null, null, (string) $g['cols']['purity']],
            };
            $rows[] = ['sort' => $sort, 'key' => $key, 'row' => new GoldBalance($key, $acc, $pty, $purity, ...$g['sums'])];
        }
        usort($rows, static fn (array $a, array $b): int => strnatcmp($a['sort'], $b['sort']) ?: strnatcmp($a['key'], $b['key']));

        return array_map(static fn (array $r): GoldBalance => $r['row'], $rows);
    }

    private function partyIdForQuery(PartyRef $party): int
    {
        $id = $this->positiveInt($party->id);
        if ($id === null) {
            throw new InvalidPartyException("Party id '{$party->id}' ({$party->type->value}) is not a stored party id: party ids are positive integers.");
        }

        return $id;
    }

    private function positiveInt(int|string $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        return preg_match('/^[1-9][0-9]{0,18}$/', $value) === 1 ? (int) $value : null;
    }
}
