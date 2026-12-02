<?php

namespace App\Support\Mortgage;

use App\Models\Account;
use App\Models\Mortgage;
use App\Models\MortgageEvent as Stored;
use App\Models\MortgageItem;
use App\Models\Party;
use App\Models\Purity as PurityModel;
use App\Models\Shop;
use App\Models\User;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\PartyRef;
use App\Support\Activity;
use App\Support\Inventory\InvalidWeightException;
use App\Support\Inventory\ItemInput;
use App\Support\Inventory\ItemWeights;
use App\Support\Ledger\LedgerService;
use App\Support\Math\Decimal;
use App\Support\Math\RoundingMode;
use App\Support\Tenancy;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;

/**
 * Gold mortgage ("bondhok") persistence. The ONLY writer of mortgages / mortgage_items / mortgage_events.
 *
 * Every number comes from the PURE library (MortgageAccount fed with the stored events); this class never computes
 * interest, allocation or payoff itself. Posting map and rules: docs/jewellery/07_MORTGAGE.md.
 *
 *   open              Dr mortgage_loans_receivable[customer] / Cr cash-bank ; gold memo In pledged_items_held / Out pledged_items_obligation
 *   accrue(D)         Dr mortgage_interest_receivable[customer] / Cr mortgage_interest_income, amount = library interestAccrued(D) - already booked
 *   pay               (accrue first) Dr cash-bank / Cr interest receivable (library interest part) / Cr loans receivable (library principal part)
 *   increasePrincipal (accrue first) Dr loans receivable / Cr cash-bank
 *   renew / extend    (accrue first) no journal
 *   redeem            payoff must equal the library's totalPayableToRedeem exactly; as pay + memo gold released
 *   forfeit           Dr inventory_valuation / Cr loans + interest receivable ; memo released ; In old_gold_stock / Out gold_purchased
 *   cancel            only before any money event: every journal reversed
 *
 * Dates: every operation is dated (Y-m-d), never in the future, never before the latest stored event.
 */
final class MortgageService
{
    public const SETTING = 'mortgage';

    public const DEFAULT_PREFIX = 'BND';

    public const METHODS = ['cash' => T::CASH_IN_HAND, 'bank' => T::BANK, 'bkash' => T::BKASH, 'nagad' => T::NAGAD];

    private const MONEY = '/^\d{1,14}(\.\d{1,2})?$/';

    private const RATE = '/^\d{1,3}(\.\d{1,4})?$/';

    private const MAX_ITEMS = 50;

    /** Library event types that are replayed (redemption is replayed as a payment). */
    private const LIBRARY_TYPES = [Stored::PAYMENT, Stored::REDEMPTION, Stored::INCREASE, Stored::RENEWAL, Stored::EXTENSION];

    private static int $writing = 0;

    /** Test hook: thrown after the main journal of an operation is posted, to prove atomicity. */
    public static ?\Closure $afterJournal = null;

    public static function writing(): bool
    {
        return self::$writing > 0;
    }

    // ================================================================== reading (library)

    public static function policyOf(Mortgage $m): InterestPolicy
    {
        return InterestPolicy::fromArray([
            'method' => $m->interest_method,
            'monthly_rate_percent' => $m->monthly_rate_percent === null ? null : Decimal::of((string) $m->monthly_rate_percent)->toString(),
            'fixed_monthly_amount' => $m->fixed_monthly_amount === null ? null : (string) $m->fixed_monthly_amount,
            'day_count' => $m->day_count,
            'allocation' => $m->allocation,
            'minimum_charge_days' => (int) $m->minimum_charge_days,
            'grace_days' => (int) $m->grace_days,
            'capitalization' => $m->capitalization,
            'rounding_scale' => (int) $m->rounding_scale,
            'rounding_mode' => $m->rounding_mode,
        ]);
    }

    /** The stored events as library events, in application order. @return list<MortgageEvent> */
    public static function libraryEvents(Mortgage $m): array
    {
        $rows = Stored::withoutGlobalScopes()->where('mortgage_id', $m->id)->whereIn('type', self::LIBRARY_TYPES)->orderBy('seq')->get();

        return $rows->map(fn (Stored $e) => MortgageEventFactory::fromArray(match ($e->type) {
            Stored::PAYMENT, Stored::REDEMPTION => ['type' => 'payment', 'date' => $e->event_date->format('Y-m-d'), 'amount' => (string) $e->amount, 'allocation' => $e->allocation],
            Stored::INCREASE => ['type' => 'principal_increase', 'date' => $e->event_date->format('Y-m-d'), 'amount' => (string) $e->amount],
            Stored::RENEWAL => ['type' => 'renewal', 'date' => $e->event_date->format('Y-m-d'), 'new_maturity' => $e->new_maturity->format('Y-m-d'), 'interest_settled' => (bool) $e->interest_settled],
            Stored::EXTENSION => ['type' => 'extension', 'date' => $e->event_date->format('Y-m-d'), 'new_maturity' => $e->new_maturity->format('Y-m-d')],
        }))->values()->all();
    }

    /** The library account rebuilt from the stored snapshot + events. */
    public static function account(Mortgage $m): MortgageAccount
    {
        return new MortgageAccount((string) $m->principal, $m->start_date->format('Y-m-d'), $m->maturity_date->format('Y-m-d'), self::policyOf($m), self::libraryEvents($m));
    }

    /** Statement as of $asOf (a closed loan is frozen at its closing date). */
    public static function statement(Mortgage $m, ?string $asOf = null, int $dueSoonDays = 0): Statement
    {
        $asOf ??= self::today();
        if ($asOf < $m->start_date->format('Y-m-d')) {
            $asOf = $m->start_date->format('Y-m-d');
        }

        return self::account($m)->statement($asOf, $dueSoonDays);
    }

    /** Interest booked to the ledger so far (sum of stored accruals). */
    public static function bookedInterest(Mortgage $m): Decimal
    {
        $sum = Decimal::zero();
        foreach (Stored::withoutGlobalScopes()->where('mortgage_id', $m->id)->where('type', Stored::ACCRUAL)->pluck('interest_part') as $v) {
            $sum = $sum->add((string) $v);
        }

        return $sum;
    }

    public static function dueSoonDays(Shop $shop): int
    {
        $v = $shop->setting(self::SETTING.'.due_soon_days');

        return is_int($v) || (is_string($v) && ctype_digit($v)) ? (int) $v : 7;
    }

    /** Shop defaults for the create form (null where the shop has not chosen; nothing is invented). */
    public static function defaults(Shop $shop): array
    {
        $d = (array) $shop->setting(self::SETTING.'.default_policy', []);

        return [
            'interest_method' => $d['method'] ?? null,
            'monthly_rate_percent' => isset($d['monthly_rate_percent']) ? (string) $d['monthly_rate_percent'] : null,
            'fixed_monthly_amount' => isset($d['fixed_monthly_amount']) ? (string) $d['fixed_monthly_amount'] : null,
            'day_count' => $d['day_count'] ?? null,
            'allocation' => $d['allocation'] ?? null,
            'minimum_charge_days' => isset($d['minimum_charge_days']) ? (string) $d['minimum_charge_days'] : '0',
            'grace_days' => isset($d['grace_days']) ? (string) $d['grace_days'] : '0',
            // rounding of interest amounts: the saved policy, else the engine's own default (2 decimals, half-up)
            'rounding_scale' => isset($d['rounding_scale']) && preg_match('/^[0-8]$/', (string) $d['rounding_scale']) ? (string) $d['rounding_scale'] : '2',
            'rounding_mode' => isset($d['rounding_mode']) && RoundingMode::tryFrom((string) $d['rounding_mode']) ? (string) $d['rounding_mode'] : RoundingMode::HalfUp->value,
        ];
    }

    // ================================================================== open

    /**
     * @param  array<string, mixed>  $input  client_uuid, party_id, start_date, maturity_date, principal, disbursed_via,
     *                                       interest_method, monthly_rate_percent|fixed_monthly_amount, day_count, allocation,
     *                                       minimum_charge_days?, grace_days?, notes?, items: list<{description, purity_id, gross, stone?, appraised_value?, photo?}>
     */
    public static function open(array $input, User $by): Mortgage
    {
        $shop = self::shop();
        $root = $shop->businessRootId();
        $uuid = self::uuid($input['client_uuid'] ?? null);
        if ($existing = Mortgage::where('business_id', $root)->where('client_uuid', $uuid)->first()) {
            return $existing;
        }
        self::can($by, 'mortgage.manage');

        $policy = self::policyFromInput($input);
        $start = self::date($input['start_date'] ?? null, 'start_date');
        $maturity = self::date($input['maturity_date'] ?? null, 'maturity_date');
        if ($start > self::today()) {
            self::fail('start_date', 'date_future');
        }
        if ($maturity <= $start) {
            self::fail('maturity_date', 'maturity_before_start');
        }
        $principal = self::money($input['principal'] ?? null, 'principal');
        if (! Decimal::of($principal)->isPositive()) {
            self::fail('principal', 'money_invalid');
        }
        $via = (string) ($input['disbursed_via'] ?? '');
        if (! isset(self::METHODS[$via])) {
            self::fail('disbursed_via', 'method_invalid');
        }
        try {
            new MortgageAccount($principal, $start, $maturity, $policy);
        } catch (InvalidArgumentException|MortgageException $e) {
            self::fail('principal', 'terms_invalid', ['reason' => $e->getMessage()]);
        }

        $party = Party::find((int) ($input['party_id'] ?? 0));
        if (! $party || ! $party->is_customer || ! $party->is_active) {
            self::fail('party_id', 'party_invalid');
        }
        $items = self::items($input['items'] ?? null);

        $stored = [];
        try {
            foreach ($items as $i => $it) {
                if ($it['photo'] instanceof UploadedFile) {
                    $stored[$i] = $it['photo']->store("mortgages/{$root}", 'local');
                }
            }

            self::$writing++;
            try {
                return DB::transaction(function () use ($shop, $root, $uuid, $party, $start, $maturity, $principal, $via, $policy, $items, $stored, $input, $by) {
                    $p = $policy->toArray();
                    $m = Mortgage::create([
                        'shop_id' => $shop->id, 'business_id' => $root, 'number' => self::nextNumber($shop, $root), 'client_uuid' => $uuid,
                        'party_id' => $party->id, 'start_date' => $start, 'maturity_date' => $maturity, 'principal' => $principal,
                        'interest_method' => $p['method'], 'monthly_rate_percent' => $p['monthly_rate_percent'], 'fixed_monthly_amount' => $p['fixed_monthly_amount'],
                        'day_count' => $p['day_count'], 'allocation' => $p['allocation'], 'capitalization' => $p['capitalization'],
                        'minimum_charge_days' => $p['minimum_charge_days'], 'grace_days' => $p['grace_days'],
                        'rounding_scale' => $p['rounding_scale'], 'rounding_mode' => $p['rounding_mode'], 'disbursed_via' => $via,
                        'agreement_text' => self::text($shop->setting(self::SETTING.'.agreement_text')),
                        'receipt_text' => self::text($shop->setting(self::SETTING.'.receipt_text')),
                        'notes' => self::optionalText($input['notes'] ?? null, 500), 'status' => Mortgage::ACTIVE, 'created_by' => $by->id,
                    ]);
                    foreach ($items as $i => $it) {
                        MortgageItem::create($it['row'] + ['mortgage_id' => $m->id, 'shop_id' => $shop->id, 'photo_path' => $stored[$i] ?? null]);
                    }

                    $customer = PartyRef::customer($party->id);
                    $draft = self::draft($m, $start, "Mortgage {$m->number} opened", "mortgage:{$m->id}:open")
                        ->debit(self::acc(T::MORTGAGE_LOANS_RECEIVABLE), $principal, $customer)
                        ->credit(self::acc(self::METHODS[$via]), $principal, null, $via);
                    $draft = self::pledge($draft, $m, $customer, true);
                    $journal = (new LedgerService)->post($draft, $by->id);
                    $m->journal_id = (int) $journal->id;
                    $m->save();
                    self::hook($m);

                    Activity::log('mortgage.open', "বন্ধক খোলা: {$m->number}", $m, [
                        'number' => $m->number, 'party_id' => $party->id, 'principal' => $principal, 'items' => count($items), 'journal_id' => $m->journal_id,
                    ], sensitive: true);

                    return $m;
                });
            } catch (UniqueConstraintViolationException $e) {
                if ($existing = Mortgage::where('business_id', $root)->where('client_uuid', $uuid)->first()) {
                    return $existing;
                }
                throw $e;
            } finally {
                self::$writing--;
            }
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }
    }

    // ================================================================== accrual

    /** Book interest through $date (the library's "as of $date"). Idempotent per mortgage + date. */
    public static function accrue(Mortgage $m, string $date, User $by): ?Stored
    {
        self::can($by, 'mortgage.manage');

        return self::locked($m, fn (Mortgage $l) => self::accrueLocked($l, self::opDate($l, $date), $by));
    }

    private static function accrueLocked(Mortgage $m, string $date, User $by): ?Stored
    {
        $key = "{$m->id}:{$date}";
        if ($existing = Stored::withoutGlobalScopes()->where('accrual_key', $key)->first()) {
            return $existing;
        }
        $accrued = self::account($m)->statement($date)->interestAccrued;
        $delta = $accrued->sub(self::bookedInterest($m));
        if ($delta->isNegative()) {
            throw new LogicException("Mortgage {$m->number}: the library's accrued interest on {$date} is below what is already booked.");
        }
        if ($delta->isZero()) {
            return null;
        }
        $amount = $delta->toScale(2);
        $draft = self::draft($m, $date, "Mortgage {$m->number} interest through {$date}", "mortgage:{$m->id}:accrual:{$date}")
            ->debit(self::acc(T::MORTGAGE_INTEREST_RECEIVABLE), $amount, PartyRef::customer($m->party_id))
            ->credit(self::acc(T::MORTGAGE_INTEREST_INCOME), $amount);
        $journal = (new LedgerService)->post($draft, $by->id);

        return self::record($m, Stored::ACCRUAL, $date, $by, [
            'amount' => $amount, 'interest_part' => $amount, 'accrual_key' => $key, 'journal_id' => (int) $journal->id,
        ]);
    }

    // ================================================================== payments

    /** A part payment (interest and/or principal, split by the library). A payment that would settle everything must use redeem(). */
    public static function pay(Mortgage $m, array $input, User $by): Stored
    {
        self::can($by, 'mortgage.manage');

        return self::idempotent($m, $input, fn (Mortgage $l, string $uuid) => self::payLocked($l, $input, $by, $uuid, false));
    }

    /** Redemption: the amount must equal the library's payoff on that date exactly; the pledged gold is released. */
    public static function redeem(Mortgage $m, array $input, User $by): Stored
    {
        self::can($by, 'mortgage.redeem');

        return self::idempotent($m, $input, fn (Mortgage $l, string $uuid) => self::payLocked($l, $input, $by, $uuid, true));
    }

    private static function payLocked(Mortgage $m, array $input, User $by, string $uuid, bool $redeem): Stored
    {
        $date = self::opDate($m, $input['date'] ?? null);
        $amount = self::money($input['amount'] ?? null, 'amount');
        if (! Decimal::of($amount)->isPositive()) {
            self::fail('amount', 'money_invalid');
        }
        $method = (string) ($input['method'] ?? '');
        if (! isset(self::METHODS[$method])) {
            self::fail('method', 'method_invalid');
        }
        $allocation = null;
        if (! $redeem && ! empty($input['allocation'])) {
            $allocation = AllocationOrder::tryFrom((string) $input['allocation']) ?? self::fail('allocation', 'allocation_invalid');
        }

        self::accrueLocked($m, $date, $by);
        $before = self::account($m);
        $stBefore = $before->statement($date);
        if ($redeem && ! Decimal::of($amount)->eq($stBefore->totalPayableToRedeem)) {
            self::fail('amount', 'payoff_mismatch', ['expected' => $stBefore->totalPayableToRedeem->toScale(2)]);
        }
        try {
            $after = $before->withEvent(PaymentEvent::on($date, $amount, $allocation));
        } catch (OverpaymentException) {
            self::fail('amount', 'overpaid', ['max' => $stBefore->totalPayableToRedeem->toScale(2)]);
        } catch (MortgageException|InvalidArgumentException $e) {
            self::fail('amount', 'event_refused', ['reason' => $e->getMessage()]);
        }
        $st = $after->statement($date);
        if (! $redeem && $st->isRedeemed()) {
            self::fail('amount', 'use_redeem');
        }
        if (! $st->interestAccrued->eq($stBefore->interestAccrued)) {
            throw new LogicException('A payment changed the interest accrued before its own date.');
        }
        $entry = $st->entries[count($st->entries) - 1];
        $interest = $entry->interestPaid->toScale(2);
        $principal = $entry->principalPaid->toScale(2);

        $customer = PartyRef::customer($m->party_id);
        $draft = self::draft($m, $date, sprintf($redeem ? 'Mortgage %s redeemed' : 'Mortgage %s payment', $m->number), "mortgage:{$m->id}:".($redeem ? 'redeem' : 'pay').":{$uuid}")
            ->debit(self::acc(self::METHODS[$method]), $amount, null, $method);
        if ($entry->interestPaid->isPositive()) {
            $draft = $draft->credit(self::acc(T::MORTGAGE_INTEREST_RECEIVABLE), $interest, $customer, 'interest');
        }
        if ($entry->principalPaid->isPositive()) {
            $draft = $draft->credit(self::acc(T::MORTGAGE_LOANS_RECEIVABLE), $principal, $customer, 'principal');
        }
        if ($redeem) {
            $draft = self::pledge($draft, $m, $customer, false);
        }
        $journal = (new LedgerService)->post($draft, $by->id);

        $event = self::record($m, $redeem ? Stored::REDEMPTION : Stored::PAYMENT, $date, $by, [
            'amount' => $amount, 'interest_part' => $interest, 'principal_part' => $principal, 'allocation' => $allocation?->value,
            'method' => $method, 'reference' => self::optionalText($input['reference'] ?? null, 120), 'client_uuid' => $uuid,
            'journal_id' => (int) $journal->id,
        ]);
        self::hook($m);
        if ($redeem) {
            self::close($m, Mortgage::REDEEMED, $date, $by, null);
        }
        Activity::log($redeem ? 'mortgage.redeem' : 'mortgage.pay', ($redeem ? 'বন্ধক ছাড়ানো: ' : 'বন্ধকে জমা: ').$m->number, $m, [
            'number' => $m->number, 'amount' => $amount, 'interest' => $interest, 'principal' => $principal, 'journal_id' => (int) $journal->id,
        ], sensitive: true);

        return $event;
    }

    // ================================================================== term events

    /** Lend more against the same pledge. */
    public static function increasePrincipal(Mortgage $m, array $input, User $by): Stored
    {
        self::can($by, 'mortgage.manage');

        return self::idempotent($m, $input, function (Mortgage $l, string $uuid) use ($input, $by) {
            $date = self::opDate($l, $input['date'] ?? null);
            $amount = self::money($input['amount'] ?? null, 'amount');
            if (! Decimal::of($amount)->isPositive()) {
                self::fail('amount', 'money_invalid');
            }
            $method = (string) ($input['method'] ?? '');
            if (! isset(self::METHODS[$method])) {
                self::fail('method', 'method_invalid');
            }
            self::accrueLocked($l, $date, $by);
            self::apply($l, PrincipalIncreaseEvent::on($date, $amount));

            $draft = self::draft($l, $date, "Mortgage {$l->number} principal increase", "mortgage:{$l->id}:increase:{$uuid}")
                ->debit(self::acc(T::MORTGAGE_LOANS_RECEIVABLE), $amount, PartyRef::customer($l->party_id))
                ->credit(self::acc(self::METHODS[$method]), $amount, null, $method);
            $journal = (new LedgerService)->post($draft, $by->id);
            $event = self::record($l, Stored::INCREASE, $date, $by, [
                'amount' => $amount, 'principal_part' => $amount, 'method' => $method, 'client_uuid' => $uuid,
                'reference' => self::optionalText($input['reference'] ?? null, 120), 'journal_id' => (int) $journal->id,
            ]);
            Activity::log('mortgage.increase', "বন্ধকে আসল বৃদ্ধি: {$l->number}", $l, ['amount' => $amount, 'journal_id' => (int) $journal->id], sensitive: true);

            return $event;
        });
    }

    /** kind = renewal (new term, library rules) | extension (maturity later). No money moves; no journal. */
    public static function renew(Mortgage $m, array $input, User $by): Stored
    {
        self::can($by, 'mortgage.redeem');

        return self::idempotent($m, $input, function (Mortgage $l, string $uuid) use ($input, $by) {
            $date = self::opDate($l, $input['date'] ?? null);
            $kind = ($input['kind'] ?? '') === 'extension' ? Stored::EXTENSION : (($input['kind'] ?? '') === 'renewal' ? Stored::RENEWAL : self::fail('kind', 'kind_invalid'));
            $new = self::date($input['new_maturity'] ?? null, 'new_maturity');
            $settled = filter_var($input['interest_settled'] ?? false, FILTER_VALIDATE_BOOLEAN);
            self::accrueLocked($l, $date, $by);
            self::apply($l, $kind === Stored::RENEWAL ? RenewalEvent::on($date, $new, $settled) : ExtensionEvent::on($date, $new), 'new_maturity');

            $event = self::record($l, $kind, $date, $by, [
                'new_maturity' => $new, 'interest_settled' => $kind === Stored::RENEWAL && $settled, 'client_uuid' => $uuid,
                'note' => self::optionalText($input['note'] ?? null, 500),
            ]);
            Activity::log('mortgage.'.$kind, "বন্ধকের মেয়াদ: {$l->number}", $l, ['new_maturity' => $new], sensitive: true);

            return $event;
        });
    }

    // ================================================================== forfeit / cancel

    /**
     * The shop keeps the pledge for the debt. ONLY the bookkeeping is implemented: no notice period, auction,
     * valuation or surplus refund rule (docs/jewellery/07_MORTGAGE.md lists the open legal questions).
     */
    public static function forfeit(Mortgage $m, array $input, User $by): Stored
    {
        self::can($by, 'mortgage.manage');

        return self::idempotent($m, $input, function (Mortgage $l, string $uuid) use ($input, $by) {
            $date = self::opDate($l, $input['date'] ?? null);
            $reason = self::reason($input['reason'] ?? null);
            self::accrueLocked($l, $date, $by);
            $st = self::account($l)->statement($date);
            if ($st->daysToMaturity > 0) {
                self::fail('date', 'not_matured', ['maturity' => Dates::format($st->maturityDate)]);
            }
            $p = $st->principalOutstanding->toScale(2);
            $i = $st->interestDue->toScale(2);
            $total = $st->totalPayableToRedeem->toScale(2);
            if (! Decimal::of($i)->eq(self::bookedInterest($l)->sub(self::interestPaid($l)))) {
                throw new LogicException('Booked interest receivable differs from the library interest due.');
            }

            $customer = PartyRef::customer($l->party_id);
            $draft = self::draft($l, $date, "Mortgage {$l->number} forfeited", "mortgage:{$l->id}:forfeit")
                ->debit(self::acc(T::INVENTORY_VALUATION), $total, null, 'forfeited pledge')
                ->credit(self::acc(T::MORTGAGE_LOANS_RECEIVABLE), $p, $customer, 'principal');
            if (Decimal::of($i)->isPositive()) {
                $draft = $draft->credit(self::acc(T::MORTGAGE_INTEREST_RECEIVABLE), $i, $customer, 'interest');
            }
            $draft = self::pledge($draft, $l, $customer, false);
            foreach ($l->items()->get() as $it) {
                $draft = $draft->goldIn(self::acc(T::OLD_GOLD_STOCK), $it->purity_code, (string) $it->net_weight, (string) $it->fine_weight, null, 'forfeited')
                    ->goldOut(self::acc(T::GOLD_PURCHASED), $it->purity_code, (string) $it->net_weight, (string) $it->fine_weight, null, 'forfeited');
            }
            $journal = (new LedgerService)->post($draft, $by->id);
            $event = self::record($l, Stored::FORFEITURE, $date, $by, [
                'amount' => $total, 'principal_part' => $p, 'interest_part' => $i, 'note' => $reason, 'client_uuid' => $uuid, 'journal_id' => (int) $journal->id,
            ]);
            self::close($l, Mortgage::FORFEITED, $date, $by, $reason);
            Activity::log('mortgage.forfeit', "বন্ধক বাজেয়াপ্ত: {$l->number}", $l, ['principal' => $p, 'interest' => $i, 'reason' => $reason, 'journal_id' => (int) $journal->id], sensitive: true);

            return $event;
        });
    }

    /** Cancel a mortgage opened by mistake: allowed only while nothing but accruals happened; every journal is reversed. */
    public static function cancel(Mortgage $m, string $reason, User $by): Mortgage
    {
        self::can($by, 'mortgage.edit');
        $reason = self::reason($reason);

        return self::locked($m, function (Mortgage $l) use ($reason, $by) {
            if (Stored::withoutGlobalScopes()->where('mortgage_id', $l->id)->where('type', '<>', Stored::ACCRUAL)->exists()) {
                self::fail('reason', 'cancel_has_events');
            }
            $today = self::today();
            $when = new DateTimeImmutable($today.' 12:00:00', new DateTimeZone('Asia/Dhaka'));
            $ledger = new LedgerService;
            foreach (Stored::withoutGlobalScopes()->where('mortgage_id', $l->id)->where('type', Stored::ACCRUAL)->orderByDesc('seq')->get() as $acc) {
                $ledger->reverse((int) $acc->journal_id, $when, "Cancel mortgage {$l->number}: {$reason}", $by->id);
            }
            $rev = $ledger->reverse((int) $l->journal_id, $when, "Cancel mortgage {$l->number}: {$reason}", $by->id);
            self::record($l, Stored::CANCELLATION, $today, $by, ['note' => $reason, 'journal_id' => (int) $rev->id]);
            self::close($l, Mortgage::CANCELLED, $today, $by, $reason);
            Activity::log('mortgage.cancel', "বন্ধক বাতিল: {$l->number}", $l, ['reason' => $reason], sensitive: true);

            return $l;
        });
    }

    // ================================================================== internals

    private static function interestPaid(Mortgage $m): Decimal
    {
        $sum = Decimal::zero();
        foreach (Stored::withoutGlobalScopes()->where('mortgage_id', $m->id)->whereIn('type', [Stored::PAYMENT, Stored::REDEMPTION])->pluck('interest_part') as $v) {
            $sum = $sum->add((string) $v);
        }

        return $sum;
    }

    /** Validate an event against the library (throws a validation error naming $field). */
    private static function apply(Mortgage $m, MortgageEvent $event, string $field = 'amount'): MortgageAccount
    {
        try {
            return self::account($m)->withEvent($event);
        } catch (MortgageException|InvalidArgumentException $e) {
            self::fail($field, 'event_refused', ['reason' => $e->getMessage()]);
        }
    }

    /** Memo pair per pledged item: pledge (In held / Out obligation) or release (the opposite). */
    private static function pledge(JournalDraft $d, Mortgage $m, PartyRef $customer, bool $in): JournalDraft
    {
        foreach ($m->items()->get() as $it) {
            $args = [$it->purity_code, (string) $it->net_weight, (string) $it->fine_weight, $customer, mb_substr($it->description, 0, 100)];
            $d = $in
                ? $d->goldIn(self::acc(T::PLEDGED_ITEMS_HELD), ...$args)->goldOut(self::acc(T::PLEDGED_ITEMS_OBLIGATION), ...$args)
                : $d->goldOut(self::acc(T::PLEDGED_ITEMS_HELD), ...$args)->goldIn(self::acc(T::PLEDGED_ITEMS_OBLIGATION), ...$args);
        }

        return $d;
    }

    private static function draft(Mortgage $m, string $date, string $memo, string $key): JournalDraft
    {
        return JournalDraft::on(new DateTimeImmutable($date.' 12:00:00', new DateTimeZone('Asia/Dhaka')), $memo)
            ->withIdempotencyKey($key)
            ->withSource('mortgage', $m->id)
            ->withBranch($m->shop_id);
    }

    private static function record(Mortgage $m, string $type, string $date, User $by, array $attrs): Stored
    {
        $seq = (int) Stored::withoutGlobalScopes()->where('mortgage_id', $m->id)->max('seq') + 1;

        return Stored::create($attrs + [
            'mortgage_id' => $m->id, 'shop_id' => self::shop()->id, 'business_id' => $m->business_id, 'seq' => $seq,
            'type' => $type, 'event_date' => $date, 'created_by' => $by->id,
        ]);
    }

    private static function close(Mortgage $m, string $status, string $date, User $by, ?string $reason): void
    {
        $m->forceFill(['status' => $status, 'closed_on' => $date, 'closed_by' => $by->id, 'close_reason' => $reason])->save();
    }

    /** Lock the mortgage row, check it is open and acted on by its own branch, run $fn in one transaction. */
    private static function locked(Mortgage $m, \Closure $fn): mixed
    {
        self::$writing++;
        try {
            return DB::transaction(function () use ($m, $fn) {
                $l = Mortgage::whereKey($m->id)->lockForUpdate()->first() ?? self::fail('mortgage', 'not_found');
                if (! $l->isActive()) {
                    self::fail('mortgage', 'not_active');
                }
                if ((int) $l->shop_id !== (int) self::shop()->id) {
                    self::fail('mortgage', 'wrong_branch');
                }

                return $fn($l);
            });
        } finally {
            self::$writing--;
        }
    }

    /** client_uuid replay: the same submit returns the stored event and posts nothing. */
    private static function idempotent(Mortgage $m, array $input, \Closure $fn): Stored
    {
        $uuid = self::uuid($input['client_uuid'] ?? null);
        $find = fn () => Stored::withoutGlobalScopes()->where('business_id', $m->business_id)->where('client_uuid', $uuid)->first();
        if ($e = $find()) {
            return (int) $e->mortgage_id === (int) $m->id ? $e : self::fail('client_uuid', 'uuid_invalid');
        }
        try {
            return self::locked($m, fn (Mortgage $l) => $fn($l, $uuid));
        } catch (UniqueConstraintViolationException $ex) {
            if ($e = $find()) {
                return $e;
            }
            throw $ex;
        }
    }

    private static function hook(Mortgage $m): void
    {
        if (self::$afterJournal) {
            (self::$afterJournal)($m);
        }
    }

    private static function policyFromInput(array $input): InterestPolicy
    {
        $method = InterestMethod::tryFrom((string) ($input['interest_method'] ?? '')) ?? self::fail('interest_method', 'policy_required');
        $day = DayCount::tryFrom((string) ($input['day_count'] ?? '')) ?? self::fail('day_count', 'policy_required');
        $alloc = AllocationOrder::tryFrom((string) ($input['allocation'] ?? '')) ?? self::fail('allocation', 'policy_required');
        if (($input['capitalization'] ?? 'none') !== 'none') {
            self::fail('capitalization', 'capitalisation_refused');
        }
        $rate = null;
        $fixed = null;
        if ($method === InterestMethod::FixedPerMonth) {
            $fixed = self::money($input['fixed_monthly_amount'] ?? null, 'fixed_monthly_amount');
        } else {
            $raw = trim((string) ($input['monthly_rate_percent'] ?? ''));
            if (! is_string($input['monthly_rate_percent'] ?? null) && ! is_int($input['monthly_rate_percent'] ?? null) || ! preg_match(self::RATE, $raw)) {
                self::fail('monthly_rate_percent', 'rate_invalid');
            }
            $rate = $raw;
        }
        $int = function (string $k) use ($input): int {
            $v = $input[$k] ?? '0';
            if ($v === '' || $v === null) {
                return 0;
            }
            if (! (is_int($v) || (is_string($v) && preg_match('/^\d{1,4}$/', $v)))) {
                self::fail($k, 'days_invalid');
            }

            return (int) $v;
        };
        $scaleRaw = $input['rounding_scale'] ?? null;
        $scale = 2;
        if ($scaleRaw !== null && $scaleRaw !== '') {
            if (! ((is_int($scaleRaw) || is_string($scaleRaw)) && preg_match('/^[0-8]$/', (string) $scaleRaw))) {
                self::fail('rounding_scale', 'terms_invalid', ['reason' => 'rounding scale must be 0–8']);
            }
            $scale = (int) $scaleRaw;
        }
        $modeRaw = $input['rounding_mode'] ?? null;
        $mode = RoundingMode::HalfUp;
        if ($modeRaw !== null && $modeRaw !== '') {
            $mode = RoundingMode::tryFrom((string) $modeRaw) ?? self::fail('rounding_mode', 'terms_invalid', ['reason' => 'unknown rounding mode']);
        }
        try {
            return new InterestPolicy($method, $day, $alloc, $rate, $fixed, $int('minimum_charge_days'), $int('grace_days'), roundingScale: $scale, roundingMode: $mode);
        } catch (InvalidArgumentException $e) {
            self::fail('interest_method', 'terms_invalid', ['reason' => $e->getMessage()]);
        }
    }

    /** @return list<array{row: array, photo: mixed}> */
    private static function items(mixed $rows): array
    {
        if (! is_array($rows) || $rows === []) {
            self::fail('items', 'items_required');
        }
        if (count($rows) > self::MAX_ITEMS) {
            self::fail('items', 'items_too_many');
        }
        $out = [];
        foreach (array_values($rows) as $i => $r) {
            $r = is_array($r) ? $r : [];
            $desc = trim((string) ($r['description'] ?? ''));
            if ($desc === '' || mb_strlen($desc) > 255) {
                self::fail("items.{$i}.description", 'description_required');
            }
            $purity = PurityModel::find((int) ($r['purity_id'] ?? 0));
            if (! $purity || ! $purity->isConfigured()) {
                self::fail("items.{$i}.purity_id", 'purity_invalid');
            }
            $gross = is_array($r['gross'] ?? null) ? ItemInput::grams($r['gross'], "items.{$i}.gross") : ($r['gross'] ?? null);
            $stone = is_array($r['stone'] ?? null) ? ItemInput::grams($r['stone'], "items.{$i}.stone") : ($r['stone'] ?? '0');
            try {
                $w = ItemWeights::compute($gross, $stone, (string) $purity->fineness);
            } catch (InvalidWeightException $e) {
                self::fail("items.{$i}.gross", 'weight_invalid');
            }
            $appraised = self::optionalMoney($r['appraised_value'] ?? null, "items.{$i}.appraised_value");
            $photo = $r['photo'] ?? null;
            if ($photo !== null && ! ($photo instanceof UploadedFile && $photo->isValid() && str_starts_with((string) $photo->getMimeType(), 'image/') && $photo->getSize() <= 4 * 1024 * 1024)) {
                self::fail("items.{$i}.photo", 'photo_invalid');
            }
            $out[] = ['row' => [
                'description' => $desc, 'purity_id' => $purity->id, 'purity_code' => $purity->code,
                'fineness' => Decimal::of((string) $purity->fineness)->toString(),
                'gross_weight' => $w['gross'], 'stone_weight' => $w['stone'], 'net_weight' => $w['net'], 'fine_weight' => $w['fine'],
                'appraised_value' => $appraised,
            ], 'photo' => $photo];
        }

        return $out;
    }

    /** A Y-m-d operation date: valid, not in the future, not before the start or the latest stored event. */
    private static function opDate(Mortgage $m, mixed $raw): string
    {
        $d = self::date($raw, 'date');
        if ($d > self::today()) {
            self::fail('date', 'date_future');
        }
        $last = Stored::withoutGlobalScopes()->where('mortgage_id', $m->id)->max('event_date');
        $floor = max($m->start_date->format('Y-m-d'), $last === null ? '' : substr((string) $last, 0, 10));
        if ($d < $floor) {
            self::fail('date', 'date_before_last', ['date' => $floor]);
        }

        return $d;
    }

    private static function date(mixed $raw, string $field): string
    {
        $s = is_string($raw) ? trim($raw) : '';
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
        if ($d === false || $d->format('Y-m-d') !== $s) {
            self::fail($field, 'date_invalid');
        }

        return $s;
    }

    public static function today(): string
    {
        return now('Asia/Dhaka')->format('Y-m-d');
    }

    private static function money(mixed $v, string $field): string
    {
        return self::optionalMoney($v, $field) ?? self::fail($field, 'money_invalid');
    }

    private static function optionalMoney(mixed $v, string $field): ?string
    {
        if ($v === null || (is_string($v) && trim($v) === '')) {
            return null;
        }
        if (! is_string($v) && ! is_int($v)) {
            self::fail($field, 'money_invalid');   // floats refused: money is an exact string
        }
        $s = trim((string) $v);
        if (! preg_match(self::MONEY, $s)) {
            self::fail($field, 'money_invalid');
        }

        return Decimal::of($s)->toScale(2);
    }

    private static function uuid(mixed $raw): string
    {
        $u = trim((string) $raw);
        if ($u === '' || mb_strlen($u) > 64 || ! preg_match('/^[A-Za-z0-9-]+$/', $u)) {
            self::fail('client_uuid', 'uuid_invalid');
        }

        return $u;
    }

    private static function reason(mixed $raw): string
    {
        $r = trim((string) $raw);
        if ($r === '' || mb_strlen($r) > 500) {
            self::fail('reason', 'reason_required');
        }

        return $r;
    }

    private static function text(mixed $v): ?string
    {
        return is_string($v) && trim($v) !== '' ? mb_substr($v, 0, 20000) : null;
    }

    private static function optionalText(mixed $v, int $max): ?string
    {
        $s = trim((string) $v);

        return $s === '' ? null : mb_substr($s, 0, $max);
    }

    private static function nextNumber(Shop $shop, int $root): string
    {
        $key = ['business_id' => $root, 'branch_id' => $shop->id, 'type' => 'mortgage', 'series' => ''];
        DB::table('document_counters')->insertOrIgnore($key + ['last_number' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $next = (int) DB::table('document_counters')->where($key)->lockForUpdate()->value('last_number') + 1;
        DB::table('document_counters')->where($key)->update(['last_number' => $next, 'updated_at' => now()]);
        $p = preg_replace('/[^A-Z0-9]/', '', strtoupper(trim((string) $shop->setting(self::SETTING.'.number_prefix', self::DEFAULT_PREFIX)))) ?: self::DEFAULT_PREFIX;

        return mb_substr($p, 0, 12).'-'.$shop->id.'-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    private static function acc(string $key)
    {
        return Account::bySystemKey($key)->toRef();
    }

    private static function can(User $by, string $perm): void
    {
        if (! $by->hasPermission($perm)) {
            self::fail('mortgage', 'forbidden');
        }
    }

    private static function shop(): Shop
    {
        return Tenancy::shop() ?? throw new LogicException('Mortgages need a tenant (no shop resolved).');
    }

    private static function fail(string $field, string $key, array $params = []): never
    {
        throw ValidationException::withMessages([$field => __('mortgage.err.'.$key, $params)]);
    }
}
