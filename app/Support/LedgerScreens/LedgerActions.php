<?php

namespace App\Support\LedgerScreens;

use App\Models\Account;
use App\Models\Party;
use App\Models\Purity;
use App\Models\User;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\InvalidJournalException;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\PartyRef;
use App\Support\Accounting\PostedJournal;
use App\Support\Activity;
use App\Support\Inventory\ItemWeights;
use App\Support\Ledger\Exceptions\IdempotencyConflictException;
use App\Support\Ledger\Exceptions\LedgerException;
use App\Support\Ledger\LedgerService;
use App\Support\Math\Decimal;
use App\Support\Tenancy;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The controlled writes of the ledger screens (docs/jewellery/06_LEDGER_SCREENS.md). Every one of them:
 *   - builds ONE balanced journal (money and fine gold balance separately) and posts it through LedgerService::post
 *     (lock date, account/branch checks, gapless number, audit row ledger.post are the ledger's);
 *   - is idempotent: the client sends a uuid, the journal's idempotency key is derived from it, a repeat returns
 *     the stored journal and posts nothing;
 *   - runs in one DB transaction together with its own (sensitive where noted) audit row;
 *   - checks its permission HERE as well as on the route.
 * A refusal from the ledger becomes a validation error with the ledger's own explanation; nothing is half-written.
 */
class LedgerActions
{
    public const METHODS = ['cash' => T::CASH_IN_HAND, 'bank' => T::BANK, 'bkash' => T::BKASH, 'nagad' => T::NAGAD];

    /** Collect gold kinds: customer deposits gold / customer returns gold it owed / shop gives deposited gold back. */
    public const GOLD_KINDS = ['deposit', 'settle_due', 'withdraw'];

    public const EXPENSES = ['rent' => T::RENT_EXPENSE, 'salary' => T::SALARY_EXPENSE, 'utilities' => T::UTILITIES_EXPENSE, 'other' => T::OTHER_EXPENSE];

    /** Quick income in the khata: service / repair / making work. The chart has no "other income" account (see doc). */
    public const INCOME_ACCOUNT = T::OTHER_INCOME;

    public function __construct(private LedgerService $ledger)
    {
    }

    public static function today(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Dhaka')))->format('Y-m-d');
    }

    public static function day(string $ymd): DateTimeImmutable
    {
        return new DateTimeImmutable($ymd.' 00:00:00', new DateTimeZone('Asia/Dhaka'));
    }

    public static function acc(string $key): \App\Support\Accounting\AccountRef
    {
        return Account::bySystemKey($key)->toRef();
    }

    // ================================================================== collect (ledger.collect)

    /**
     * Customer pays money against the due and/or a gold movement.
     * $in: client_uuid, date, memo?, amount?, method?, reference?, gold?: list<{kind, purity_id, weight}>
     */
    public function collect(Party $party, array $in, User $by): PostedJournal
    {
        $this->need($by, 'ledger.collect');
        $ref = PartyRef::customer($party->id);
        $date = self::day($in['date']);
        $memo = trim((string) ($in['memo'] ?? '')) ?: __('ledger.memo.collect', ['name' => $party->name]);
        $draft = JournalDraft::on($date, $memo)->withSource('party', $party->id)
            ->withIdempotencyKey('ledger:collect:'.$in['client_uuid'])->withBranch(Tenancy::id());

        $balances = $this->ledger->partyBalances($ref);
        $amount = $this->money($in['amount'] ?? null, 'amount', allowEmpty: true);
        if ($amount !== null) {
            $due = $balances->moneyBalance(self::acc(T::ACCOUNTS_RECEIVABLE));
            if ($amount->gt($due) && ! $this->replaying($draft)) {
                throw ValidationException::withMessages(['amount' => __('ledger.err.over_due', ['due' => $due->toScale(2)])]);
            }
            $method = self::METHODS[$in['method'] ?? 'cash'] ?? null;
            if ($method === null) {
                throw ValidationException::withMessages(['method' => __('ledger.err.method')]);
            }
            $draft = $draft->debit(self::acc($method), $amount->toScale(2), null, $in['reference'] ?? null)
                ->credit(self::acc(T::ACCOUNTS_RECEIVABLE), $amount->toScale(2), $ref);
        }

        foreach (array_values($in['gold'] ?? []) as $i => $g) {
            [$purity, $weight, $fine] = $this->gold($g, "gold.{$i}");
            $kind = $g['kind'] ?? '';
            $stock = self::acc(T::GOLD_STOCK);
            if ($kind === 'deposit') {
                $draft = $draft->goldIn($stock, $purity, $weight, $fine)->goldOut(self::acc(T::CUSTOMER_GOLD_DEPOSITS), $purity, $weight, $fine, $ref);
            } elseif ($kind === 'settle_due') {
                $owed = $balances->goldFine(self::acc(T::CUSTOMER_GOLD_DUE), $purity);
                if (Decimal::of($fine)->gt($owed) && ! $this->replaying($draft)) {
                    throw ValidationException::withMessages(["gold.{$i}.weight" => __('ledger.err.over_gold_due', ['fine' => $owed->toScale(5), 'purity' => $purity])]);
                }
                $draft = $draft->goldIn($stock, $purity, $weight, $fine)->goldOut(self::acc(T::CUSTOMER_GOLD_DUE), $purity, $weight, $fine, $ref);
            } elseif ($kind === 'withdraw') {
                $held = $balances->goldFine(self::acc(T::CUSTOMER_GOLD_DEPOSITS), $purity);
                if (Decimal::of($fine)->gt($held) && ! $this->replaying($draft)) {
                    throw ValidationException::withMessages(["gold.{$i}.weight" => __('ledger.err.over_deposit', ['fine' => $held->toScale(5), 'purity' => $purity])]);
                }
                $draft = $draft->goldOut($stock, $purity, $weight, $fine)->goldIn(self::acc(T::CUSTOMER_GOLD_DEPOSITS), $purity, $weight, $fine, $ref);
            } else {
                throw ValidationException::withMessages(["gold.{$i}.kind" => __('ledger.err.gold_kind')]);
            }
        }

        if ($draft->moneyLines === [] && $draft->goldLines === []) {
            throw ValidationException::withMessages(['amount' => __('ledger.err.nothing')]);
        }

        return $this->post($draft, $by, 'ledger.collect', __('ledger.audit.collect', ['name' => $party->name]), $party, false);
    }

    // ================================================================== adjust (ledger.adjust, sensitive)

    /**
     * A correction of what the customer stands at, with a reason (sensitive audit).
     *   money: receivable up/down against DISCOUNTS_GIVEN (a written-off or re-charged due)
     *   gold:  gold due (customer owes) or gold deposit (shop owes) up/down against GOLD_GAIN_LOSS
     * $in: client_uuid, date, reason, target (receivable|gold_due|gold_deposit), direction (increase|decrease), amount | purity_id+weight
     */
    public function adjust(Party $party, array $in, User $by): PostedJournal
    {
        $this->need($by, 'ledger.adjust');
        $reason = trim((string) ($in['reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('ledger.err.reason')]);
        }
        $ref = PartyRef::customer($party->id);
        $up = ($in['direction'] ?? '') === 'increase';
        $draft = JournalDraft::on(self::day($in['date']), __('ledger.memo.adjust', ['name' => $party->name, 'reason' => $reason]))
            ->withSource('party', $party->id)->withIdempotencyKey('ledger:adjust:'.$in['client_uuid'])->withBranch(Tenancy::id());

        $target = $in['target'] ?? '';
        if ($target === 'receivable') {
            $a = $this->money($in['amount'] ?? null, 'amount')->toScale(2);
            $ar = self::acc(T::ACCOUNTS_RECEIVABLE);
            $other = self::acc(T::DISCOUNTS_GIVEN);
            $draft = $up ? $draft->debit($ar, $a, $ref)->credit($other, $a) : $draft->debit($other, $a)->credit($ar, $a, $ref);
        } elseif ($target === 'gold_due' || $target === 'gold_deposit') {
            [$purity, $w, $f] = $this->gold($in, '');
            $acct = self::acc($target === 'gold_due' ? T::CUSTOMER_GOLD_DUE : T::CUSTOMER_GOLD_DEPOSITS);
            $gl = self::acc(T::GOLD_GAIN_LOSS);
            // gold_due is an asset (In raises it); gold_deposit a liability (Out raises it)
            $raiseIn = $target === 'gold_due';
            $partyIn = $up === $raiseIn;
            $draft = $partyIn ? $draft->goldIn($acct, $purity, $w, $f, $ref)->goldOut($gl, $purity, $w, $f)
                : $draft->goldOut($acct, $purity, $w, $f, $ref)->goldIn($gl, $purity, $w, $f);
        } else {
            throw ValidationException::withMessages(['target' => __('ledger.err.target')]);
        }

        return $this->post($draft, $by, 'ledger.adjust', __('ledger.audit.adjust', ['name' => $party->name, 'reason' => $reason]), $party, true);
    }

    // ================================================================== opening balance (ledger.adjust, sensitive)

    /**
     * The party's balance brought forward from before the system. ONE opening per party per kind (money / gold purity):
     * the idempotency key is fixed, so a second, different opening is refused — reverse the first in Accounts instead.
     *   money: owes_shop  Dr ACCOUNTS_RECEIVABLE[party] / Cr OPENING_BALANCE_EQUITY
     *          shop_owes  Dr OPENING_BALANCE_EQUITY      / Cr CUSTOMER_ADVANCES[party]
     *   gold:  owes_shop  In CUSTOMER_GOLD_DUE[party]       / Out GOLD_CAPITAL
     *          shop_owes  Out CUSTOMER_GOLD_DEPOSITS[party] / In GOLD_CAPITAL
     */
    public function opening(Party $party, array $in, User $by): PostedJournal
    {
        $this->need($by, 'ledger.adjust');
        $ref = PartyRef::customer($party->id);
        $owes = ($in['side'] ?? '') === 'owes_shop';
        if (! in_array($in['side'] ?? '', ['owes_shop', 'shop_owes'], true)) {
            throw ValidationException::withMessages(['side' => __('ledger.err.side')]);
        }
        $memo = __('ledger.memo.opening', ['name' => $party->name]);
        $date = self::day($in['date']);

        if (($in['kind'] ?? '') === 'gold') {
            [$purity, $w, $f] = $this->gold($in, '');
            $draft = JournalDraft::on($date, $memo)->withSource('party', $party->id)
                ->withIdempotencyKey("party:{$party->id}:opening:gold:{$purity}")->withBranch(null);
            $cap = self::acc(T::GOLD_CAPITAL);
            $draft = $owes ? $draft->goldIn(self::acc(T::CUSTOMER_GOLD_DUE), $purity, $w, $f, $ref)->goldOut($cap, $purity, $w, $f)
                : $draft->goldOut(self::acc(T::CUSTOMER_GOLD_DEPOSITS), $purity, $w, $f, $ref)->goldIn($cap, $purity, $w, $f);
        } else {
            $a = $this->money($in['amount'] ?? null, 'amount')->toScale(2);
            $draft = JournalDraft::on($date, $memo)->withSource('party', $party->id)
                ->withIdempotencyKey("party:{$party->id}:opening:money")->withBranch(null);
            $obe = self::acc(T::OPENING_BALANCE_EQUITY);
            $draft = $owes ? $draft->debit(self::acc(T::ACCOUNTS_RECEIVABLE), $a, $ref)->credit($obe, $a)
                : $draft->debit($obe, $a)->credit(self::acc(T::CUSTOMER_ADVANCES), $a, $ref);
        }

        return $this->post($draft, $by, 'ledger.opening', __('ledger.audit.opening', ['name' => $party->name]), $party, true);
    }

    // ================================================================== manual journal (accounts.journal, sensitive)

    /**
     * $in: client_uuid, date, reason, branch_id?, money: list<{account_id, debit?, credit?, party_id?}>,
     *      gold: list<{account_id, direction, purity_id, weight, fine, party_id?}>
     */
    public function manual(array $in, User $by): PostedJournal
    {
        $this->need($by, 'accounts.journal');
        $reason = trim((string) ($in['reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('ledger.err.reason')]);
        }
        $draft = JournalDraft::on(self::day($in['date']), $reason)->withSource('manual', $by->id)
            ->withIdempotencyKey('manual:'.$in['client_uuid'])->withBranch(Tenancy::id());

        foreach (array_values($in['money'] ?? []) as $i => $l) {
            $acct = $this->account($l['account_id'] ?? null, 'money', "money.{$i}.account_id");
            $party = $this->partyFor($acct, $l['party_id'] ?? null, "money.{$i}.party_id");
            $d = $this->money($l['debit'] ?? null, "money.{$i}.debit", allowEmpty: true);
            $c = $this->money($l['credit'] ?? null, "money.{$i}.credit", allowEmpty: true);
            if (($d === null) === ($c === null)) {
                throw ValidationException::withMessages(["money.{$i}.debit" => __('ledger.err.one_side')]);
            }
            $draft = $d ? $draft->debit($acct->toRef(), $d->toScale(2), $party) : $draft->credit($acct->toRef(), $c->toScale(2), $party);
        }
        foreach (array_values($in['gold'] ?? []) as $i => $l) {
            $acct = $this->account($l['account_id'] ?? null, 'gold', "gold.{$i}.account_id");
            $party = $this->partyFor($acct, $l['party_id'] ?? null, "gold.{$i}.party_id");
            $purity = $this->purity($l['purity_id'] ?? null, "gold.{$i}.purity_id");
            $w = $this->grams($l['weight'] ?? null, "gold.{$i}.weight");
            $f = $this->grams($l['fine'] ?? null, "gold.{$i}.fine");
            $draft = ($l['direction'] ?? '') === 'in' ? $draft->goldIn($acct->toRef(), $purity->code, $w, $f, $party)
                : (($l['direction'] ?? '') === 'out' ? $draft->goldOut($acct->toRef(), $purity->code, $w, $f, $party)
                    : throw ValidationException::withMessages(["gold.{$i}.direction" => __('ledger.err.direction')]));
        }
        if ($draft->moneyLines === [] && $draft->goldLines === []) {
            throw ValidationException::withMessages(['money' => __('ledger.err.nothing')]);
        }

        return $this->post($draft, $by, 'accounts.manual_journal', __('ledger.audit.manual', ['reason' => $reason]), null, true);
    }

    // ================================================================== reverse (accounts.correct, sensitive)

    public function reverse(int $journalId, string $date, string $reason, User $by): PostedJournal
    {
        $this->need($by, 'accounts.correct');
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('ledger.err.reason')]);
        }

        return $this->guard(fn () => DB::transaction(function () use ($journalId, $date, $reason, $by) {
            $posted = $this->ledger->reverse($journalId, self::day($date), $reason, $by->id);
            Activity::log('accounts.reverse', __('ledger.audit.reverse', ['id' => $journalId, 'reason' => $reason]), null,
                ['journal_id' => $journalId, 'reversal_id' => $posted->id, 'reason' => $reason], true);

            return $posted;
        }));
    }

    // ================================================================== khata (khata.manage)

    /** $in: client_uuid, date, type (income|expense), category (EXPENSES key, expense only), method, amount, memo */
    public function khataEntry(array $in, User $by): PostedJournal
    {
        $this->need($by, 'khata.manage');
        $amount = $this->money($in['amount'] ?? null, 'amount')->toScale(2);
        $method = self::METHODS[$in['method'] ?? ''] ?? throw ValidationException::withMessages(['method' => __('ledger.err.method')]);
        $memo = trim((string) ($in['memo'] ?? ''));
        $draft = JournalDraft::on(self::day($in['date']), $memo === '' ? __('ledger.memo.khata_'.($in['type'] ?? '')) : $memo)
            ->withSource('khata', Tenancy::id())->withIdempotencyKey('khata:entry:'.$in['client_uuid'])->withBranch(Tenancy::id());

        if (($in['type'] ?? '') === 'expense') {
            $exp = self::EXPENSES[$in['category'] ?? ''] ?? throw ValidationException::withMessages(['category' => __('ledger.err.category')]);
            $draft = $draft->debit(self::acc($exp), $amount)->credit(self::acc($method), $amount);
        } elseif (($in['type'] ?? '') === 'income') {
            $draft = $draft->debit(self::acc($method), $amount)->credit(self::acc(self::INCOME_ACCOUNT), $amount);
        } else {
            throw ValidationException::withMessages(['type' => __('ledger.err.type')]);
        }

        return $this->post($draft, $by, 'khata.entry', $draft->memo, null, false);
    }

    /**
     * Day closing: counted cash vs the book's closing cash of the acting branch. A difference is posted to ROUNDING
     * (shortage: Dr ROUNDING / Cr CASH; surplus: Dr CASH / Cr ROUNDING) with a reason. One closing journal per
     * branch per day (fixed key). Returns [book, counted, difference, journal|null].
     */
    public function closeDay(string $date, string $counted, ?string $reason, User $by): array
    {
        $this->need($by, 'khata.manage');
        $countedD = $this->money($counted, 'counted', allowZero: true);
        $book = (new KhataBook($this->ledger))->day($date, false)['closing'];
        $diff = $countedD->sub(Decimal::of($book));
        $result = ['book' => $book, 'counted' => $countedD->toScale(2), 'difference' => $diff->toScale(2), 'journal' => null];

        if ($diff->isZero()) {
            Activity::log('khata.close', __('ledger.audit.close_ok', ['date' => $date]), null, ['date' => $date, 'branch_id' => Tenancy::id(), 'counted' => $result['counted']]);

            return $result;
        }
        $reason = trim((string) $reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('ledger.err.reason_diff')]);
        }
        $abs = $diff->abs()->toScale(2);
        $cash = self::acc(T::CASH_IN_HAND);
        $round = self::acc(T::ROUNDING);
        $draft = JournalDraft::on(self::day($date), __('ledger.memo.close', ['date' => $date, 'reason' => $reason]))
            ->withSource('khata_close', Tenancy::id())->withIdempotencyKey('khata:'.Tenancy::id().':'.$date.':close')->withBranch(Tenancy::id());
        $draft = $diff->isNegative() ? $draft->debit($round, $abs)->credit($cash, $abs) : $draft->debit($cash, $abs)->credit($round, $abs);
        $result['journal'] = $this->post($draft, $by, 'khata.close', __('ledger.audit.close_diff', ['date' => $date, 'diff' => $result['difference'], 'reason' => $reason]), null, true);

        return $result;
    }

    // ================================================================== helpers

    private function post(JournalDraft $draft, User $by, string $action, string $description, ?Party $subject, bool $sensitive): PostedJournal
    {
        $replay = $this->replaying($draft);

        return $this->guard(fn () => DB::transaction(function () use ($draft, $by, $action, $description, $subject, $sensitive, $replay) {
            $posted = $this->ledger->post($draft, $by->id);
            if (! $replay) {
                Activity::log($action, $description, $subject, ['journal_id' => $posted->id, 'key' => $draft->idempotencyKey], $sensitive);
            }

            return $posted;
        }));
    }

    /** Is a journal with this draft's idempotency key already stored? (then the post is a replay: no new checks, no audit) */
    private function replaying(JournalDraft $draft): bool
    {
        return $draft->idempotencyKey !== null && DB::table('journals')
            ->where('shop_id', Tenancy::shop()->businessRootId())->where('idempotency_key', $draft->idempotencyKey)->exists();
    }

    /** @template R @param callable(): R $fn @return R */
    private function guard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (IdempotencyConflictException) {
            throw ValidationException::withMessages(['client_uuid' => __('ledger.err.conflict')]);
        } catch (LedgerException|InvalidJournalException|InvalidArgumentException $e) {
            throw ValidationException::withMessages(['ledger' => $e->getMessage()]);
        }
    }

    private function need(User $by, string $perm): void
    {
        if (! $by->hasPermission($perm)) {
            abort(403);
        }
    }

    private function money(mixed $raw, string $field, bool $allowEmpty = false, bool $allowZero = false): ?Decimal
    {
        $raw = is_string($raw) ? trim($raw) : $raw;
        if ($raw === null || $raw === '') {
            if ($allowEmpty) {
                return null;
            }
            throw ValidationException::withMessages([$field => __('ledger.err.amount')]);
        }
        if (! is_string($raw) && ! is_int($raw) || ! preg_match('/^\d{1,12}(\.\d{1,2})?$/', (string) $raw)) {
            throw ValidationException::withMessages([$field => __('ledger.err.amount')]);
        }
        $d = Decimal::of((string) $raw);
        if ($d->isZero() && ! $allowZero) {
            if ($allowEmpty) {
                return null;
            }
            throw ValidationException::withMessages([$field => __('ledger.err.amount')]);
        }

        return $d;
    }

    private function grams(mixed $raw, string $field): string
    {
        $raw = is_string($raw) ? trim($raw) : $raw;
        if ((! is_string($raw) && ! is_int($raw)) || ! preg_match('/^\d{1,9}(\.\d{1,5})?$/', (string) $raw) || Decimal::of((string) $raw)->isZero()) {
            throw ValidationException::withMessages([$field => __('ledger.err.grams')]);
        }

        return Decimal::of((string) $raw)->toScale(5);
    }

    private function purity(mixed $id, string $field): Purity
    {
        $p = is_numeric($id) ? Purity::query()->find((int) $id) : null;
        if (! $p) {
            throw ValidationException::withMessages([$field => __('ledger.err.purity')]);
        }

        return $p;
    }

    /** @return array{0: string, 1: string, 2: string} purity code, net weight, fine (weight × fineness, 5 dp) */
    private function gold(array $g, string $prefix): array
    {
        $p = $prefix === '' ? '' : $prefix.'.';
        $purity = $this->purity($g['purity_id'] ?? null, $p.'purity_id');
        if (! $purity->isConfigured()) {
            throw ValidationException::withMessages([$p.'purity_id' => __('ledger.err.purity_unconfigured', ['purity' => $purity->code])]);
        }
        $w = $this->grams($g['weight'] ?? null, $p.'weight');
        $fine = ItemWeights::fine(Decimal::of($w), $purity->fineness)->toScale(5);
        if (Decimal::of($fine)->isZero()) {
            throw ValidationException::withMessages([$p.'weight' => __('ledger.err.grams')]);
        }

        return [$purity->code, $w, $fine];
    }

    private function account(mixed $id, string $unit, string $field): Account
    {
        $a = is_numeric($id) ? Account::query()->find((int) $id) : null;
        if (! $a || $a->unit !== $unit || ! $a->is_active || $a->is_memo) {
            throw ValidationException::withMessages([$field => __('ledger.err.account')]);
        }

        return $a;
    }

    private function partyFor(Account $acct, mixed $partyId, string $field): ?PartyRef
    {
        if (! $acct->party_type) {
            if ($partyId !== null && $partyId !== '') {
                throw ValidationException::withMessages([$field => __('ledger.err.no_party_here')]);
            }

            return null;
        }
        $party = is_numeric($partyId) ? Party::query()->find((int) $partyId) : null;
        if (! $party || ! in_array($acct->party_type, Party::LEDGER_TYPES, true) || ! $party->{'is_'.$acct->party_type}) {
            throw ValidationException::withMessages([$field => __('ledger.err.party')]);
        }

        return new PartyRef(\App\Support\Accounting\PartyType::from($acct->party_type), $party->id);
    }
}
