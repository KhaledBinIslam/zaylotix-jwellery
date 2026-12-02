<?php

namespace App\Support\Karigar;

use App\Models\Account;
use App\Models\GoldIssue;
use App\Models\GoldReceipt;
use App\Models\KarigarWageEntry;
use App\Models\Party;
use App\Models\Purity as PurityModel;
use App\Models\Shop;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\PartyRef;
use App\Support\Activity;
use App\Support\Inventory\InvalidWeightException;
use App\Support\Inventory\ItemInput;
use App\Support\Inventory\ItemWeights;
use App\Support\Inventory\StockService;
use App\Support\Ledger\LedgerService;
use App\Support\Math\Decimal;
use App\Support\Tenancy;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Karigar (goldsmith) work orders. The ONLY writer of work_orders / gold_issues / gold_receipts / karigar_wage_entries.
 * Posting map and rules: docs/jewellery/08_KARIGAR.md. Every operation is one DB transaction (rows + journal + stock).
 *
 *   issueGold  gold In karigar_gold[karigar] / Out gold_stock (purity, weight and fine exactly as issued)
 *   receive    per line: finished -> In finished_jewellery_gold (+ a stock item through StockService::receive when asked),
 *              scrap -> In old_gold_stock, returned_gold -> In gold_stock ; Out karigar_gold[karigar] for the same gold.
 *              Wage earned on the finished pieces (per_gram: rate x net weight; per_piece: rate x pieces):
 *              Dr inventory_valuation / Cr karigar_payable[karigar]
 *   payWage    Dr karigar_payable[karigar] / Cr cash-bank ; never more than the wage still owed on the order
 *   complete   whatever fine gold of the order is still with the karigar is the WASTAGE: In wastage_gold / Out karigar_gold
 *              per purity ; a fixed wage is earned here (Dr inventory_valuation / Cr karigar_payable). Wastage above the
 *              order's allowed % is FLAGGED, not blocked, but only a `karigar.gold` user may accept it (sensitive audit).
 *   cancel     only before anything came back or was paid: every issue journal is reversed, the gold is back in stock.
 *
 * Received gold must be of a purity issued on the order and can never exceed what is still with the karigar in that purity.
 */
final class KarigarService
{
    public const SETTING = 'karigar';

    public const DEFAULT_PREFIX = 'WO';

    public const METHODS = ['cash' => T::CASH_IN_HAND, 'bank' => T::BANK, 'bkash' => T::BKASH, 'nagad' => T::NAGAD];

    public const KINDS = ['finished', 'scrap', 'returned_gold'];

    private const KIND_ACCOUNT = ['finished' => T::FINISHED_JEWELLERY_GOLD, 'scrap' => T::OLD_GOLD_STOCK, 'returned_gold' => T::GOLD_STOCK];

    private const MONEY = '/^\d{1,14}(\.\d{1,2})?$/';

    private const PERCENT = '/^\d{1,3}(\.\d{1,4})?$/';

    private const MAX_LINES = 50;

    private static int $writing = 0;

    /** Test hook: thrown after the main journal of an operation is posted, to prove atomicity. */
    public static ?\Closure $afterJournal = null;

    public static function writing(): bool
    {
        return self::$writing > 0;
    }

    // ================================================================== reading

    /** The shop's default allowed wastage % (null when the shop has not set one: nothing is invented). */
    public static function defaultWastagePercent(Shop $shop): ?string
    {
        $v = $shop->setting(self::SETTING.'.default_wastage_percent');
        if (! (is_string($v) || is_int($v)) || ! preg_match(self::PERCENT, trim((string) $v)) || Decimal::of(trim((string) $v))->gt(100)) {
            return null;
        }

        return Decimal::of(trim((string) $v))->toString();
    }

    /**
     * The order's gold and wage position from its own rows: per purity issued / received / still with the karigar,
     * wastage (projected while open, stored once completed) against the allowed %, and wages earned / paid / owed.
     */
    public static function position(WorkOrder $o): array
    {
        $per = [];
        $zero = fn () => ['issued_weight' => Decimal::zero(), 'issued_fine' => Decimal::zero(), 'received_weight' => Decimal::zero(), 'received_fine' => Decimal::zero()];
        foreach (GoldIssue::withoutGlobalScopes()->where('work_order_id', $o->id)->orderBy('id')->get() as $i) {
            $per[$i->purity_code] ??= $zero();
            $per[$i->purity_code]['issued_weight'] = $per[$i->purity_code]['issued_weight']->add((string) $i->weight);
            $per[$i->purity_code]['issued_fine'] = $per[$i->purity_code]['issued_fine']->add((string) $i->fine);
        }
        $finished = Decimal::zero();
        $finishedWeight = Decimal::zero();
        $pieces = 0;
        foreach (GoldReceipt::withoutGlobalScopes()->where('work_order_id', $o->id)->orderBy('id')->get() as $r) {
            // a receipt reduces the purity it CONSUMED (karat change: 22K piece made from 24K reduces 24K by the piece's fine)
            $src = $r->source_purity_code ?? $r->purity_code;
            $per[$src] ??= $zero();
            $per[$src]['received_weight'] = $per[$src]['received_weight']->add((string) ($r->source_weight ?? $r->weight));
            $per[$src]['received_fine'] = $per[$src]['received_fine']->add((string) $r->fine);
            if ($r->kind === 'finished') {
                $finished = $finished->add((string) $r->fine);
                $finishedWeight = $finishedWeight->add((string) $r->weight);
                $pieces++;
            }
        }
        $issued = Decimal::zero();
        $remaining = Decimal::zero();
        $remainingWeight = Decimal::zero();
        $rows = [];
        foreach ($per as $code => $p) {
            $rw = $p['issued_weight']->sub($p['received_weight']);
            $rf = $p['issued_fine']->sub($p['received_fine']);
            $issued = $issued->add($p['issued_fine']);
            $remaining = $remaining->add($rf);
            $remainingWeight = $remainingWeight->add($rw);
            $rows[] = ['purity' => (string) $code] + array_map(fn (Decimal $d) => $d->toScale(5), $p + ['remaining_weight' => $rw, 'remaining_fine' => $rf]);
        }
        $completed = $o->status === WorkOrder::COMPLETED;
        $wastage = $completed ? Decimal::of((string) $o->wastage_fine) : ($o->status === WorkOrder::OPEN ? $remaining : Decimal::zero());
        $allowed = Decimal::of((string) $o->allowed_wastage_percent);

        $accrued = Decimal::zero();
        $paid = Decimal::zero();
        foreach (KarigarWageEntry::withoutGlobalScopes()->where('work_order_id', $o->id)->get() as $w) {
            $w->kind === 'accrual' ? $accrued = $accrued->add((string) $w->amount) : $paid = $paid->add((string) $w->amount);
        }

        return [
            'purities' => $rows,
            'issued_fine' => $issued->toScale(5),
            'received_fine' => $issued->sub($remaining)->toScale(5),
            'remaining_fine' => $remaining->toScale(5),
            'remaining_weight' => $remainingWeight->toScale(5),
            'finished_fine' => $finished->toScale(5),
            'finished_weight' => $finishedWeight->toScale(5),
            'finished_pieces' => $pieces,
            'wastage_fine' => $wastage->toScale(5),
            'wastage_percent' => self::percentOf($wastage, $issued),
            'allowed_percent' => $allowed->toString(),
            'over_limit' => self::overLimit($wastage, $issued, $allowed),
            'wastage_final' => $completed,
            'wage_accrued' => $accrued->toScale(2),
            'wage_paid' => $paid->toScale(2),
            'wage_due' => $accrued->sub($paid)->toScale(2),
        ];
    }

    /** Wastage as a % of the issued fine gold, 4 decimals (display only; the limit check never divides). */
    public static function percentOf(Decimal $wastage, Decimal $issued): ?string
    {
        return $issued->isPositive() ? $wastage->mul(100)->div($issued, 4)->toScale(4) : null;
    }

    /** wastage / issued > allowed%  <=>  wastage x 100 > allowed x issued (exact, no division). */
    public static function overLimit(Decimal $wastage, Decimal $issued, Decimal $allowed): bool
    {
        return $wastage->mul(100)->gt($allowed->mul($issued));
    }

    /**
     * What the karigar still holds, per purity, from the LEDGER (karigar_gold account, this karigar, every branch).
     *
     * @return list<array{purity: string, weight: string, fine: string}>
     */
    public static function goldWithKarigar(int $partyId): array
    {
        $key = Account::bySystemKey(T::KARIGAR_GOLD)->toRef()->key();
        $out = [];
        foreach ((new LedgerService)->partyBalances(PartyRef::karigar($partyId))->gold as $g) {
            if ($g->account?->key() === $key && ! $g->isZero()) {
                $out[] = ['purity' => (string) $g->purity, 'weight' => $g->balanceWeight()->toScale(5), 'fine' => $g->balanceFine()->toScale(5)];
            }
        }

        return $out;
    }

    /** Wages owed to the karigar (karigar_payable credit balance), from the ledger. */
    public static function wageOwed(int $partyId): string
    {
        return (new LedgerService)->partyBalances(PartyRef::karigar($partyId))->moneyBalance(Account::bySystemKey(T::KARIGAR_PAYABLE)->toRef())->toScale(2);
    }

    // ================================================================== create

    /**
     * @param  array<string, mixed>  $input  client_uuid, party_id, description, design?, order_date, expected_return_date?,
     *                                       wage_type, wage_value, allowed_wastage_percent? (else the shop setting), notes?
     */
    public static function createOrder(array $input, User $by): WorkOrder
    {
        $shop = self::shop();
        $root = $shop->businessRootId();
        $uuid = self::uuid($input['client_uuid'] ?? null);
        if ($existing = WorkOrder::where('business_id', $root)->where('client_uuid', $uuid)->first()) {
            return $existing;
        }
        self::can($by, 'karigar.manage');

        $party = Party::find((int) ($input['party_id'] ?? 0));
        if (! $party || ! $party->is_karigar || ! $party->is_active) {
            self::fail('party_id', 'party_invalid');
        }
        $description = trim((string) ($input['description'] ?? ''));
        if ($description === '' || mb_strlen($description) > 500) {
            self::fail('description', 'description_required');
        }
        $date = self::date($input['order_date'] ?? null, 'order_date');
        if ($date > self::today()) {
            self::fail('order_date', 'date_future');
        }
        $expected = null;
        if (($input['expected_return_date'] ?? '') !== '' && ($input['expected_return_date'] ?? null) !== null) {
            $expected = self::date($input['expected_return_date'], 'expected_return_date');
            if ($expected < $date) {
                self::fail('expected_return_date', 'expected_before_order');
            }
        }
        $type = (string) ($input['wage_type'] ?? '');
        if (! in_array($type, WorkOrder::WAGE_TYPES, true)) {
            self::fail('wage_type', 'wage_type_invalid');
        }
        $value = self::money($input['wage_value'] ?? null, 'wage_value');
        $raw = $input['allowed_wastage_percent'] ?? null;
        $allowed = ($raw === null || (is_string($raw) && trim($raw) === '')) ? self::defaultWastagePercent($shop) : self::percent($raw);
        if ($allowed === null) {
            self::fail('allowed_wastage_percent', 'wastage_required');
        }

        self::$writing++;
        try {
            return DB::transaction(function () use ($shop, $root, $uuid, $party, $description, $date, $expected, $type, $value, $allowed, $input, $by) {
                $o = WorkOrder::create([
                    'shop_id' => $shop->id, 'business_id' => $root, 'number' => self::nextNumber($shop, $root), 'client_uuid' => $uuid,
                    'party_id' => $party->id, 'description' => $description, 'design' => self::optionalText($input['design'] ?? null, 255),
                    'order_date' => $date, 'expected_return_date' => $expected, 'wage_type' => $type, 'wage_value' => $value,
                    'allowed_wastage_percent' => $allowed, 'notes' => self::optionalText($input['notes'] ?? null, 500),
                    'status' => WorkOrder::OPEN, 'created_by' => $by->id,
                ]);
                Activity::log('karigar.order.create', "ওয়ার্ক অর্ডার: {$o->number}", $o, [
                    'number' => $o->number, 'party_id' => $party->id, 'wage_type' => $type, 'wage_value' => $value, 'allowed_wastage_percent' => $allowed,
                ]);

                return $o;
            });
        } catch (UniqueConstraintViolationException $e) {
            if ($existing = WorkOrder::where('business_id', $root)->where('client_uuid', $uuid)->first()) {
                return $existing;
            }
            throw $e;
        } finally {
            self::$writing--;
        }
    }

    // ================================================================== gold out

    /** @param array<string, mixed> $input client_uuid, date, purity_id, weight (grams or a WeightInput array), note? */
    public static function issueGold(WorkOrder $o, array $input, User $by): GoldIssue
    {
        self::can($by, 'karigar.gold');
        $uuid = self::uuid($input['client_uuid'] ?? null);
        $find = fn () => GoldIssue::withoutGlobalScopes()->where('business_id', $o->business_id)->where('client_uuid', $uuid)->first();
        if ($e = $find()) {
            return (int) $e->work_order_id === (int) $o->id ? $e : self::fail('client_uuid', 'uuid_invalid');
        }

        try {
            return self::locked($o, false, function (WorkOrder $l) use ($input, $by, $uuid) {
                $date = self::opDate($l, $input['date'] ?? null);
                $purity = self::purity($input['purity_id'] ?? null, 'purity_id');
                $w = self::weights($input['weight'] ?? null, null, $purity, 'weight');
                $karigar = PartyRef::karigar($l->party_id);

                $draft = self::draft($l, $date, "Work order {$l->number}: gold issued to karigar", "karigar:{$l->id}:issue:{$uuid}")
                    ->goldIn(self::acc(T::KARIGAR_GOLD), $purity->code, $w['net'], $w['fine'], $karigar)
                    ->goldOut(self::acc(T::GOLD_STOCK), $purity->code, $w['net'], $w['fine']);
                $journal = (new LedgerService)->post($draft, $by->id);
                self::hook($l);

                $issue = GoldIssue::create([
                    'work_order_id' => $l->id, 'shop_id' => self::shop()->id, 'business_id' => $l->business_id, 'party_id' => $l->party_id,
                    'client_uuid' => $uuid, 'issued_on' => $date, 'purity_id' => $purity->id, 'purity_code' => $purity->code,
                    'fineness' => Decimal::of((string) $purity->fineness)->toString(), 'weight' => $w['net'], 'fine' => $w['fine'],
                    'note' => self::optionalText($input['note'] ?? null, 255), 'journal_id' => (int) $journal->id, 'created_by' => $by->id,
                ]);
                Activity::log('karigar.gold.issue', "কারিগরকে স্বর্ণ ইস্যু: {$l->number}", $l, [
                    'number' => $l->number, 'purity' => $purity->code, 'weight' => $w['net'], 'fine' => $w['fine'], 'journal_id' => (int) $journal->id,
                ], sensitive: true);

                return $issue;
            });
        } catch (UniqueConstraintViolationException $ex) {
            if ($e = $find()) {
                return $e;
            }
            throw $ex;
        }
    }

    // ================================================================== gold back

    /**
     * @param  array<string, mixed>  $input  client_uuid, date, lines: list<{kind, purity_id, gross, stone?, description?,
     *                                       to_stock?, category_id?, name_bn?, name_en?, design_no?}>
     * @return list<GoldReceipt>
     */
    public static function receive(WorkOrder $o, array $input, User $by): array
    {
        self::can($by, 'karigar.gold');
        $uuid = self::uuid($input['client_uuid'] ?? null);
        $find = fn () => GoldReceipt::withoutGlobalScopes()->where('business_id', $o->business_id)->where('client_uuid', $uuid)->orderBy('line_no')->get();
        if (($rows = $find())->isNotEmpty()) {
            return (int) $rows->first()->work_order_id === (int) $o->id ? $rows->all() : self::fail('client_uuid', 'uuid_invalid');
        }
        $lines = self::lines($input['lines'] ?? null);

        try {
            return self::locked($o, false, function (WorkOrder $l) use ($input, $by, $uuid, $lines) {
                $date = self::opDate($l, $input['date'] ?? null);
                $pos = self::position($l);
                $left = [];
                $leftWeight = [];
                foreach ($pos['purities'] as $p) {
                    $left[$p['purity']] = Decimal::of($p['remaining_fine']);
                    $leftWeight[$p['purity']] = Decimal::of($p['remaining_weight']);
                }
                $issuedFineness = [];
                $issuedIds = [];
                foreach (GoldIssue::withoutGlobalScopes()->where('work_order_id', $l->id)->get() as $gi) {
                    $issuedFineness[$gi->purity_code] ??= Decimal::of((string) $gi->fineness);
                    $issuedIds[(int) $gi->purity_id] = $gi->purity_code;
                }
                foreach ($lines as $i => $ln) {
                    $code = $ln['purity']->code;
                    // which issued purity this line consumed: given explicitly, else its own purity, else the only one issued
                    if ($ln['source_purity_id'] !== null) {
                        $src = $issuedIds[$ln['source_purity_id']] ?? self::fail("lines.{$i}.source_purity_id", 'purity_not_issued');
                    } elseif (isset($left[$code])) {
                        $src = $code;
                    } elseif (count($issuedFineness) === 1) {
                        $src = array_key_first($issuedFineness);
                    } elseif ($issuedFineness === []) {
                        self::fail("lines.{$i}.purity_id", 'purity_not_issued');
                    } else {
                        self::fail("lines.{$i}.source_purity_id", 'source_purity_required');
                    }
                    $srcFineness = $issuedFineness[$src];
                    // alloy can lower the karat; nothing here can raise it (that would be refining)
                    if (Decimal::of((string) $ln['purity']->fineness)->gt($srcFineness)) {
                        self::fail("lines.{$i}.purity_id", 'purity_above_issued', ['purity' => $src]);
                    }
                    $fine = Decimal::of($ln['w']['fine']);
                    if ($fine->gt($left[$src])) {
                        self::fail("lines.{$i}.gross", 'over_received', ['purity' => $src]);
                    }
                    if ($src === $code) {
                        $srcWeight = Decimal::of($ln['w']['net']);   // unchanged rule for same-purity receipts
                    } elseif ($fine->eq($left[$src])) {
                        $srcWeight = $leftWeight[$src];             // the whole rest of that purity
                    } else {
                        // weight of the source purity holding exactly this fine; kept strictly inside what is left so a
                        // positive fine remainder never sits on a zero weight
                        $srcWeight = $fine->div($srcFineness, 5);
                        $cap = $leftWeight[$src]->sub('0.00001');
                        if ($srcWeight->gt($cap)) {
                            $srcWeight = $cap;
                        }
                        if (! $srcWeight->isPositive()) {
                            self::fail("lines.{$i}.gross", 'over_received', ['purity' => $src]);
                        }
                    }
                    $left[$src] = $left[$src]->sub($fine);
                    $leftWeight[$src] = $leftWeight[$src]->sub($srcWeight);
                    $lines[$i]['source'] = ['code' => $src, 'fineness' => $srcFineness->toString(), 'weight' => $srcWeight->toScale(5)];
                }

                $karigar = PartyRef::karigar($l->party_id);
                $draft = self::draft($l, $date, "Work order {$l->number}: received from karigar", "karigar:{$l->id}:receive:{$uuid}");
                $finishedWeight = Decimal::zero();
                $pieces = 0;
                foreach ($lines as $ln) {
                    $code = $ln['purity']->code;
                    $memo = $ln['source']['code'] === $code ? $ln['kind'] : "{$ln['kind']} {$ln['source']['code']}->{$code}";
                    // In: what came back, at ITS purity (weight + fine). Out: the FINE consumed from the issued purity.
                    $draft = $draft->goldIn(self::acc(self::KIND_ACCOUNT[$ln['kind']]), $code, $ln['w']['net'], $ln['w']['fine'], null, $memo)
                        ->goldOut(self::acc(T::KARIGAR_GOLD), $ln['source']['code'], $ln['source']['weight'], $ln['w']['fine'], $karigar, $memo);
                    if ($ln['kind'] === 'finished') {
                        $finishedWeight = $finishedWeight->add($ln['w']['net']);
                        $pieces++;
                    }
                }
                [$wage, $basis] = match ($l->wage_type) {
                    'per_gram' => [Decimal::of((string) $l->wage_value)->mul($finishedWeight), $finishedWeight->toScale(5).' g x '.$l->wage_value],
                    'per_piece' => [Decimal::of((string) $l->wage_value)->mul($pieces), $pieces.' x '.$l->wage_value],
                    default => [Decimal::zero(), null],
                };
                $wageAmount = $wage->toScale(2);
                if (Decimal::of($wageAmount)->isPositive()) {
                    $draft = $draft->debit(self::acc(T::INVENTORY_VALUATION), $wageAmount, null, 'karigar wage')
                        ->credit(self::acc(T::KARIGAR_PAYABLE), $wageAmount, $karigar, 'wage');
                }
                $journal = (new LedgerService)->post($draft, $by->id);
                self::hook($l);

                $out = [];
                foreach ($lines as $n => $ln) {
                    $itemId = null;
                    if ($ln['to_stock']) {
                        $item = StockService::receiveFromKarigar(array_filter([
                            'category_id' => $ln['category_id'], 'purity_id' => $ln['purity']->id,
                            'gross_weight' => $ln['w']['gross'], 'stone_weight' => $ln['w']['stone'],
                            'name_bn' => $ln['name_bn'] ?? $ln['description'], 'name_en' => $ln['name_en'], 'design_no' => $ln['design_no'] ?? $l->design,
                            'notes' => "Work order {$l->number}",
                        ], fn ($v) => $v !== null), $by->id);
                        if ((string) $item->fine_weight !== $ln['w']['fine'] || (string) $item->net_weight !== $ln['w']['net']) {
                            throw new LogicException('The stock item weights differ from the received weights.');
                        }
                        $itemId = (int) $item->id;
                    }
                    $out[] = GoldReceipt::create([
                        'work_order_id' => $l->id, 'shop_id' => self::shop()->id, 'business_id' => $l->business_id, 'party_id' => $l->party_id,
                        'client_uuid' => $uuid, 'line_no' => $n + 1, 'received_on' => $date, 'kind' => $ln['kind'], 'description' => $ln['description'],
                        'purity_id' => $ln['purity']->id, 'purity_code' => $ln['purity']->code, 'fineness' => Decimal::of((string) $ln['purity']->fineness)->toString(),
                        'gross_weight' => $ln['w']['gross'], 'stone_weight' => $ln['w']['stone'], 'weight' => $ln['w']['net'], 'fine' => $ln['w']['fine'],
                        'source_purity_code' => $ln['source']['code'], 'source_fineness' => $ln['source']['fineness'], 'source_weight' => $ln['source']['weight'],
                        'item_id' => $itemId, 'journal_id' => (int) $journal->id, 'created_by' => $by->id,
                    ]);
                }
                if (Decimal::of($wageAmount)->isPositive()) {
                    self::wageRow($l, 'accrual', $date, $wageAmount, $uuid, (int) $journal->id, $by, ['basis' => $basis]);
                }
                Activity::log('karigar.gold.receive', "কারিগর থেকে ফেরত: {$l->number}", $l, [
                    'number' => $l->number, 'lines' => count($lines), 'wage' => $wageAmount, 'journal_id' => (int) $journal->id,
                ], sensitive: true);

                return $out;
            });
        } catch (UniqueConstraintViolationException $ex) {
            if (($rows = $find())->isNotEmpty()) {
                return $rows->all();
            }
            throw $ex;
        }
    }

    // ================================================================== wages

    /** @param array<string, mixed> $input client_uuid, date, amount, method, reference? */
    public static function payWage(WorkOrder $o, array $input, User $by): KarigarWageEntry
    {
        self::can($by, 'karigar.manage');
        $uuid = self::uuid($input['client_uuid'] ?? null);
        $find = fn () => KarigarWageEntry::withoutGlobalScopes()->where('business_id', $o->business_id)->where('client_uuid', $uuid)->where('kind', 'payment')->first();
        if ($e = $find()) {
            return (int) $e->work_order_id === (int) $o->id ? $e : self::fail('client_uuid', 'uuid_invalid');
        }

        try {
            return self::locked($o, true, function (WorkOrder $l) use ($input, $by, $uuid) {
                $date = self::opDate($l, $input['date'] ?? null);
                $amount = self::money($input['amount'] ?? null, 'amount');
                if (! Decimal::of($amount)->isPositive()) {
                    self::fail('amount', 'money_invalid');
                }
                $method = (string) ($input['method'] ?? '');
                if (! isset(self::METHODS[$method])) {
                    self::fail('method', 'method_invalid');
                }
                $due = self::position($l)['wage_due'];
                if (Decimal::of($amount)->gt($due)) {
                    self::fail('amount', 'overpaid', ['max' => $due]);
                }
                $draft = self::draft($l, $date, "Work order {$l->number}: karigar wage paid", "karigar:{$l->id}:pay:{$uuid}")
                    ->debit(self::acc(T::KARIGAR_PAYABLE), $amount, PartyRef::karigar($l->party_id), 'wage')
                    ->credit(self::acc(self::METHODS[$method]), $amount, null, $method);
                $journal = (new LedgerService)->post($draft, $by->id);
                self::hook($l);
                $row = self::wageRow($l, 'payment', $date, $amount, $uuid, (int) $journal->id, $by, [
                    'method' => $method, 'reference' => self::optionalText($input['reference'] ?? null, 120),
                ]);
                Activity::log('karigar.wage.pay', "কারিগরের মজুরি পরিশোধ: {$l->number}", $l, ['amount' => $amount, 'method' => $method, 'journal_id' => (int) $journal->id], sensitive: true);

                return $row;
            });
        } catch (UniqueConstraintViolationException $ex) {
            if ($e = $find()) {
                return $e;
            }
            throw $ex;
        }
    }

    // ================================================================== close

    /**
     * Close the order: the fine gold still with the karigar for it becomes wastage. Over the allowed % it needs
     * `accept_over_limit` = true from a `karigar.gold` user; otherwise it is refused with the numbers.
     *
     * @param  array<string, mixed>  $input  date, accept_over_limit?
     */
    public static function complete(WorkOrder $o, array $input, User $by): WorkOrder
    {
        self::can($by, 'karigar.manage');

        return self::locked($o, false, function (WorkOrder $l) use ($input, $by) {
            $date = self::opDate($l, $input['date'] ?? null);
            if (! GoldReceipt::withoutGlobalScopes()->where('work_order_id', $l->id)->where('kind', 'finished')->exists()) {
                self::fail('work_order', 'nothing_received');
            }
            $pos = self::position($l);
            $issued = Decimal::of($pos['issued_fine']);
            $wastage = Decimal::of($pos['remaining_fine']);
            $over = self::overLimit($wastage, $issued, Decimal::of((string) $l->allowed_wastage_percent));
            if ($over) {
                if (! $by->hasPermission('karigar.gold')) {
                    self::fail('work_order', 'over_limit_forbidden', ['percent' => $pos['wastage_percent'], 'allowed' => $pos['allowed_percent']]);
                }
                if (! filter_var($input['accept_over_limit'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    self::fail('accept_over_limit', 'over_limit_confirm', ['percent' => $pos['wastage_percent'], 'allowed' => $pos['allowed_percent']]);
                }
            }

            $karigar = PartyRef::karigar($l->party_id);
            $draft = self::draft($l, $date, "Work order {$l->number} completed", "karigar:{$l->id}:complete");
            $hasLines = false;
            foreach ($pos['purities'] as $p) {
                $rf = Decimal::of($p['remaining_fine']);
                $rw = Decimal::of($p['remaining_weight']);
                if ($rf->isZero() && $rw->isZero()) {
                    continue;
                }
                if (! $rf->isPositive() || ! $rw->isPositive()) {
                    throw new LogicException("Work order {$l->number}: remaining {$p['purity']} gold is not positive in weight and fine.");
                }
                $draft = $draft->goldIn(self::acc(T::WASTAGE_GOLD), $p['purity'], $rw->toScale(5), $rf->toScale(5), null, 'wastage')
                    ->goldOut(self::acc(T::KARIGAR_GOLD), $p['purity'], $rw->toScale(5), $rf->toScale(5), $karigar, 'wastage');
                $hasLines = true;
            }
            $fixed = $l->wage_type === 'fixed' ? Decimal::of((string) $l->wage_value)->toScale(2) : '0.00';
            if (Decimal::of($fixed)->isPositive()) {
                $draft = $draft->debit(self::acc(T::INVENTORY_VALUATION), $fixed, null, 'karigar wage')->credit(self::acc(T::KARIGAR_PAYABLE), $fixed, $karigar, 'wage');
                $hasLines = true;
            }
            $journalId = null;
            if ($hasLines) {
                $journalId = (int) (new LedgerService)->post($draft, $by->id)->id;
                self::hook($l);
            }
            if (Decimal::of($fixed)->isPositive()) {
                self::wageRow($l, 'accrual', $date, $fixed, "complete-{$l->id}", $journalId, $by, ['basis' => 'fixed']);
            }
            $l->forceFill([
                'status' => WorkOrder::COMPLETED, 'wastage_weight' => $pos['remaining_weight'], 'wastage_fine' => $wastage->toScale(5),
                'wastage_over_limit' => $over, 'close_journal_id' => $journalId, 'closed_on' => $date, 'closed_by' => $by->id,
            ])->save();
            Activity::log('karigar.order.complete', "ওয়ার্ক অর্ডার সম্পন্ন: {$l->number}", $l, [
                'number' => $l->number, 'issued_fine' => $pos['issued_fine'], 'wastage_fine' => $wastage->toScale(5),
                'wastage_percent' => $pos['wastage_percent'], 'allowed_percent' => $pos['allowed_percent'], 'over_limit' => $over, 'journal_id' => $journalId,
            ], sensitive: true);

            return $l;
        });
    }

    /** Cancel an order given by mistake: only while nothing came back and no wage exists; every issue journal is reversed. */
    public static function cancel(WorkOrder $o, string $reason, User $by): WorkOrder
    {
        self::can($by, 'karigar.manage');
        $reason = self::reason($reason);

        return self::locked($o, false, function (WorkOrder $l) use ($reason, $by) {
            if (GoldReceipt::withoutGlobalScopes()->where('work_order_id', $l->id)->exists() || KarigarWageEntry::withoutGlobalScopes()->where('work_order_id', $l->id)->exists()) {
                self::fail('reason', 'cancel_has_receipts');
            }
            $issues = GoldIssue::withoutGlobalScopes()->where('work_order_id', $l->id)->orderByDesc('id')->get();
            if ($issues->isNotEmpty() && ! $by->hasPermission('karigar.gold')) {
                self::fail('work_order', 'forbidden');
            }
            $today = self::today();
            $when = new DateTimeImmutable($today.' 12:00:00', new DateTimeZone('Asia/Dhaka'));
            $ledger = new LedgerService;
            foreach ($issues as $i) {
                $ledger->reverse((int) $i->journal_id, $when, "Cancel work order {$l->number}: {$reason}", $by->id);
            }
            $l->forceFill(['status' => WorkOrder::CANCELLED, 'closed_on' => $today, 'closed_by' => $by->id, 'close_reason' => $reason])->save();
            Activity::log('karigar.order.cancel', "ওয়ার্ক অর্ডার বাতিল: {$l->number}", $l, ['reason' => $reason, 'issues_reversed' => $issues->count()], sensitive: true);

            return $l;
        });
    }

    // ================================================================== internals

    private static function wageRow(WorkOrder $o, string $kind, string $date, string $amount, string $uuid, ?int $journalId, User $by, array $extra): KarigarWageEntry
    {
        return KarigarWageEntry::create($extra + [
            'work_order_id' => $o->id, 'shop_id' => self::shop()->id, 'business_id' => $o->business_id, 'party_id' => $o->party_id,
            'kind' => $kind, 'entry_date' => $date, 'amount' => $amount, 'client_uuid' => $uuid, 'journal_id' => $journalId, 'created_by' => $by->id,
        ]);
    }

    /** @return list<array{kind: string, purity: PurityModel, w: array, description: ?string, to_stock: bool, category_id: ?int, name_bn: ?string, name_en: ?string, design_no: ?string}> */
    private static function lines(mixed $rows): array
    {
        if (! is_array($rows) || $rows === []) {
            self::fail('lines', 'lines_required');
        }
        if (count($rows) > self::MAX_LINES) {
            self::fail('lines', 'lines_too_many');
        }
        $out = [];
        foreach (array_values($rows) as $i => $r) {
            $r = is_array($r) ? $r : [];
            $kind = (string) ($r['kind'] ?? '');
            if (! in_array($kind, self::KINDS, true)) {
                self::fail("lines.{$i}.kind", 'kind_invalid');
            }
            $purity = self::purity($r['purity_id'] ?? null, "lines.{$i}.purity_id");
            $w = self::weights($r['gross'] ?? null, $kind === 'finished' ? ($r['stone'] ?? null) : null, $purity, "lines.{$i}.gross");
            $toStock = $kind === 'finished' && filter_var($r['to_stock'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $category = null;
            if ($toStock) {
                $category = (int) ($r['category_id'] ?? 0);
                if ($category <= 0) {
                    self::fail("lines.{$i}.category_id", 'category_required');
                }
            }
            $srcId = $r['source_purity_id'] ?? null;
            if ($srcId !== null && $srcId !== '' && ! (is_int($srcId) || (is_string($srcId) && ctype_digit($srcId)))) {
                self::fail("lines.{$i}.source_purity_id", 'purity_invalid');
            }
            $out[] = [
                'kind' => $kind, 'purity' => $purity, 'w' => $w, 'source_purity_id' => ($srcId === null || $srcId === '') ? null : (int) $srcId, 'description' => self::optionalText($r['description'] ?? null, 255),
                'to_stock' => $toStock, 'category_id' => $category, 'name_bn' => self::optionalText($r['name_bn'] ?? null, 255),
                'name_en' => self::optionalText($r['name_en'] ?? null, 255), 'design_no' => self::optionalText($r['design_no'] ?? null, 60),
            ];
        }

        return $out;
    }

    private static function purity(mixed $id, string $field): PurityModel
    {
        $p = PurityModel::find((int) $id);
        if (! $p || ! $p->isConfigured() || ! $p->is_active) {
            self::fail($field, 'purity_invalid');
        }

        return $p;
    }

    /** @return array{gross: string, stone: string, net: string, fine: string} */
    private static function weights(mixed $gross, mixed $stone, PurityModel $purity, string $field): array
    {
        $gross = is_array($gross) ? ItemInput::grams($gross, $field) : $gross;
        $stoneField = str_ends_with($field, '.gross') ? substr($field, 0, -6).'.stone' : 'stone';
        $stone = is_array($stone) ? ItemInput::grams($stone, $stoneField) : $stone;
        if (is_float($gross) || is_float($stone)) {
            self::fail($field, 'weight_invalid');   // weights are exact strings, never floats
        }
        try {
            return ItemWeights::compute($gross, $stone, (string) $purity->fineness);
        } catch (InvalidWeightException $e) {
            self::fail($e->field === 'stone_weight' ? $stoneField : $field, 'weight_invalid');
        }
    }

    private static function draft(WorkOrder $o, string $date, string $memo, string $key): JournalDraft
    {
        return JournalDraft::on(new DateTimeImmutable($date.' 12:00:00', new DateTimeZone('Asia/Dhaka')), $memo)
            ->withIdempotencyKey($key)
            ->withSource('work_order', $o->id)
            ->withBranch($o->shop_id);
    }

    /** Lock the order, check it is open (or, for wages, completed) and acted on by its own branch, run $fn in one transaction. */
    private static function locked(WorkOrder $o, bool $allowCompleted, \Closure $fn): mixed
    {
        self::$writing++;
        try {
            return DB::transaction(function () use ($o, $allowCompleted, $fn) {
                $l = WorkOrder::whereKey($o->id)->lockForUpdate()->first() ?? self::fail('work_order', 'not_found');
                if (! ($l->isOpen() || ($allowCompleted && $l->status === WorkOrder::COMPLETED))) {
                    self::fail('work_order', 'not_open');
                }
                if ((int) $l->shop_id !== (int) self::shop()->id) {
                    self::fail('work_order', 'wrong_branch');
                }

                return $fn($l);
            });
        } finally {
            self::$writing--;
        }
    }

    private static function hook(WorkOrder $o): void
    {
        if (self::$afterJournal) {
            (self::$afterJournal)($o);
        }
    }

    /** A Y-m-d operation date: valid, not in the future, not before the order date. */
    private static function opDate(WorkOrder $o, mixed $raw): string
    {
        $d = self::date($raw, 'date');
        if ($d > self::today()) {
            self::fail('date', 'date_future');
        }
        if ($d < $o->order_date->format('Y-m-d')) {
            self::fail('date', 'date_before_order', ['date' => $o->order_date->format('Y-m-d')]);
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
        if (! is_string($v) && ! is_int($v)) {
            self::fail($field, 'money_invalid');   // floats refused: money is an exact string
        }
        $s = trim((string) $v);
        if (! preg_match(self::MONEY, $s)) {
            self::fail($field, 'money_invalid');
        }

        return Decimal::of($s)->toScale(2);
    }

    private static function percent(mixed $v): string
    {
        if (! is_string($v) && ! is_int($v)) {
            self::fail('allowed_wastage_percent', 'percent_invalid');
        }
        $s = trim((string) $v);
        if (! preg_match(self::PERCENT, $s) || Decimal::of($s)->gt(100)) {
            self::fail('allowed_wastage_percent', 'percent_invalid');
        }

        return Decimal::of($s)->toString();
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

    private static function optionalText(mixed $v, int $max): ?string
    {
        $s = trim((string) $v);

        return $s === '' ? null : mb_substr($s, 0, $max);
    }

    private static function nextNumber(Shop $shop, int $root): string
    {
        $key = ['business_id' => $root, 'branch_id' => $shop->id, 'type' => 'work_order', 'series' => ''];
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
            self::fail('work_order', 'forbidden');
        }
    }

    private static function shop(): Shop
    {
        return Tenancy::shop() ?? throw new LogicException('Work orders need a tenant (no shop resolved).');
    }

    private static function fail(string $field, string $key, array $params = []): never
    {
        throw ValidationException::withMessages([$field => __('karigar.err.'.$key, $params)]);
    }
}
