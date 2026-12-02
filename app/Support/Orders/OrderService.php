<?php

namespace App\Support\Orders;

use App\Models\Account;
use App\Models\CustomOrder;
use App\Models\CustomOrderPayment;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\Purity as PurityModel;
use App\Models\Shop;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\PartyRef;
use App\Support\Activity;
use App\Support\Gold\RateBook;
use App\Support\Gold\Weight;
use App\Support\Inventory\ItemInput;
use App\Support\Ledger\LedgerService;
use App\Support\Math\Decimal;
use App\Support\Sales\InvoiceService;
use App\Support\Tenancy;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Custom orders. The ONLY writer of custom_orders / custom_order_payments. Posting map and rules: docs/jewellery/11_CUSTOM_ORDERS.md.
 * Every operation is one DB transaction (rows + journal).
 *
 *   create          no journal: the order, the customer, the design and the gold-value estimate snapshot (rate book)
 *   receiveAdvance  Dr cash/bank/bkash/nagad / Cr customer_advances[customer] ; branch = the acting branch
 *   markReady       no journal: open -> ready
 *   deliver         ready -> delivered: the sale is an ordinary POS invoice issued THROUGH InvoiceService for the order's
 *                   customer, with the order's outstanding advance applied via the existing `advance` payment method
 *                   (Dr customer_advances[customer]); the invoice id and the advance applied are stored on the order
 *   cancel          open -> cancelled (orders.manage): the advance still held is REFUNDED by a refund payment posted today
 *                   Dr customer_advances[customer] / Cr cash/bank/bkash/nagad (the advance journals are never reversed)
 */
final class OrderService
{
    public const SETTING = 'orders';

    public const DEFAULT_PREFIX = 'CO';

    public const METHODS = ['cash' => T::CASH_IN_HAND, 'bank' => T::BANK, 'bkash' => T::BKASH, 'nagad' => T::NAGAD];

    public const MAX_PHOTOS = 5;

    private const MONEY = '/^\d{1,14}(\.\d{1,2})?$/';

    private static int $writing = 0;

    /** Test hook: thrown after the main journal (or invoice) of an operation is posted, to prove atomicity. */
    public static ?\Closure $afterJournal = null;

    public static function writing(): bool
    {
        return self::$writing > 0;
    }

    // ================================================================== reading

    /**
     * What the order holds of the customer's money, from its own rows: advances received, refunded, applied to the sale,
     * and the outstanding advance (received - refunded - applied; never below zero: an advance larger than the sale stays
     * on the customer's advance account and is no longer held for this order).
     *
     * @return array{received: string, refunded: string, applied: string, outstanding: string, left_with_customer: string}
     */
    public static function advancePosition(CustomOrder $o): array
    {
        $received = Decimal::zero();
        $refunded = Decimal::zero();
        foreach (CustomOrderPayment::withoutGlobalScopes()->where('custom_order_id', $o->id)->get() as $p) {
            $p->kind === CustomOrderPayment::ADVANCE ? $received = $received->add((string) $p->amount) : $refunded = $refunded->add((string) $p->amount);
        }
        $applied = Decimal::of((string) ($o->advance_applied ?? '0'));
        $held = $received->sub($refunded)->sub($applied);
        $delivered = $o->status === CustomOrder::DELIVERED;

        return [
            'received' => $received->toScale(2),
            'refunded' => $refunded->toScale(2),
            'applied' => $applied->toScale(2),
            'outstanding' => $delivered ? '0.00' : $held->max(0)->toScale(2),
            'left_with_customer' => $delivered ? $held->max(0)->toScale(2) : '0.00',
        ];
    }

    public static function outstandingAdvance(CustomOrder $o): string
    {
        return self::advancePosition($o)['outstanding'];
    }

    /** The customer's whole advance balance (customer_advances credit), from the ledger. */
    public static function customerAdvanceBalance(int $partyId): string
    {
        return (new LedgerService)->partyBalances(PartyRef::customer($partyId))->moneyBalance(self::acc(T::CUSTOMER_ADVANCES))->toScale(2);
    }

    /**
     * Gold value of a weight at a rate per bhori (making / wastage / VAT are not known for a design and are NOT included).
     * weight x rate / 11.664, 2 decimals half-up.
     */
    public static function goldValue(string $grams, string $ratePerBhori): string
    {
        return Decimal::of($grams)->mul($ratePerBhori)->div(Weight::GRAMS_PER_BHORI, 2)->toScale(2);
    }

    // ================================================================== create

    /**
     * @param  array<string, mixed>  $input  client_uuid, party_id, description, design_notes?, order_date, promised_date?,
     *                                       purity_id?, weight_min?, weight_max? (grams or WeightInput arrays), work_order_id?,
     *                                       photos?: list<UploadedFile>
     */
    public static function create(array $input, User $by): CustomOrder
    {
        $shop = self::shop();
        $root = $shop->businessRootId();
        $uuid = self::uuid($input['client_uuid'] ?? null);
        if ($existing = CustomOrder::where('business_id', $root)->where('client_uuid', $uuid)->first()) {
            return $existing;
        }
        self::can($by, 'orders.manage');

        $party = Party::find((int) ($input['party_id'] ?? 0));
        if (! $party || ! $party->is_customer || ! $party->is_active) {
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
        $promised = null;
        if (! self::blank($input['promised_date'] ?? null)) {
            $promised = self::date($input['promised_date'], 'promised_date');
            if ($promised < $date) {
                self::fail('promised_date', 'promised_before_order');
            }
        }
        $purity = null;
        if (! self::blank($input['purity_id'] ?? null)) {
            $purity = PurityModel::find((int) $input['purity_id']);
            if (! $purity || ! $purity->isConfigured() || ! $purity->is_active) {
                self::fail('purity_id', 'purity_invalid');
            }
        }
        $min = self::optionalGrams($input['weight_min'] ?? null, 'weight_min');
        $max = self::optionalGrams($input['weight_max'] ?? null, 'weight_max');
        if ($min !== null && $max !== null && Decimal::of($min)->gt($max)) {
            self::fail('weight_max', 'weight_range');
        }
        if (($min !== null || $max !== null) && ! $purity) {
            self::fail('purity_id', 'purity_needed_for_weight');
        }
        $workOrderId = null;
        if (! self::blank($input['work_order_id'] ?? null)) {
            $wo = WorkOrder::where('business_id', $root)->whereKey((int) $input['work_order_id'])->first();
            if (! $wo || $wo->status === WorkOrder::CANCELLED) {
                self::fail('work_order_id', 'work_order_invalid');
            }
            $workOrderId = (int) $wo->id;
        }
        $photos = array_values(array_filter((array) ($input['photos'] ?? []), fn ($f) => $f instanceof UploadedFile));
        if (count($photos) > self::MAX_PHOTOS) {
            self::fail('photos', 'photos_too_many', ['max' => self::MAX_PHOTOS]);
        }

        // the estimate: server-side, at the current approved rate of the acting branch (none without a rate: nothing invented)
        $rate = $purity ? RateBook::current($purity, $shop->isBranch() ? $shop->id : null) : null;
        $perBhori = $rate ? Decimal::of((string) $rate->rate_per_bhori)->toScale(2) : null;
        $estMin = $perBhori && $min !== null ? self::goldValue($min, $perBhori) : null;
        $estMax = $perBhori && $max !== null ? self::goldValue($max, $perBhori) : null;

        $stored = [];
        try {
            foreach ($photos as $f) {
                $stored[] = $f->store("custom-orders/{$root}", 'local');
            }
            self::$writing++;
            try {
                return DB::transaction(function () use ($shop, $root, $uuid, $party, $description, $date, $promised, $purity, $min, $max, $rate, $perBhori, $estMin, $estMax, $workOrderId, $stored, $input, $by) {
                    $o = CustomOrder::create([
                        'shop_id' => $shop->id, 'business_id' => $root, 'number' => self::nextNumber($shop, $root), 'client_uuid' => $uuid,
                        'party_id' => $party->id, 'description' => $description, 'design_notes' => self::optionalText($input['design_notes'] ?? null, 1000),
                        'order_date' => $date, 'promised_date' => $promised, 'purity_id' => $purity?->id, 'purity_code' => $purity?->code,
                        'weight_min' => $min, 'weight_max' => $max, 'rate_id' => $rate?->id, 'rate_per_bhori' => $perBhori,
                        'estimate_min' => $estMin, 'estimate_max' => $estMax, 'photos' => $stored === [] ? null : $stored,
                        'work_order_id' => $workOrderId, 'status' => CustomOrder::OPEN, 'created_by' => $by->id,
                    ]);
                    Activity::log('orders.create', "কাস্টম অর্ডার: {$o->number}", $o, [
                        'number' => $o->number, 'party_id' => $party->id, 'purity' => $purity?->code, 'weight_min' => $min, 'weight_max' => $max,
                        'estimate_min' => $estMin, 'estimate_max' => $estMax, 'photos' => count($stored),
                    ]);

                    return $o;
                });
            } catch (UniqueConstraintViolationException $e) {
                if ($existing = CustomOrder::where('business_id', $root)->where('client_uuid', $uuid)->first()) {
                    foreach ($stored as $p) {
                        Storage::disk('local')->delete($p);
                    }

                    return $existing;
                }
                throw $e;
            } finally {
                self::$writing--;
            }
        } catch (\Throwable $e) {
            foreach ($stored as $p) {
                Storage::disk('local')->delete($p);
            }
            throw $e;
        }
    }

    // ================================================================== advance

    /** @param array<string, mixed> $input client_uuid, date, amount, method, reference? */
    public static function receiveAdvance(CustomOrder $o, array $input, User $by): CustomOrderPayment
    {
        self::can($by, 'orders.manage');
        $uuid = self::uuid($input['client_uuid'] ?? null);
        $find = fn () => CustomOrderPayment::withoutGlobalScopes()->where('business_id', $o->business_id)->where('client_uuid', $uuid)->where('kind', CustomOrderPayment::ADVANCE)->first();
        if ($e = $find()) {
            return (int) $e->custom_order_id === (int) $o->id ? $e : self::fail('client_uuid', 'uuid_invalid');
        }

        try {
            return self::locked($o, [CustomOrder::OPEN, CustomOrder::READY], false, function (CustomOrder $l) use ($input, $by, $uuid) {
                $date = self::opDate($l, $input['date'] ?? null);
                $amount = self::money($input['amount'] ?? null, 'amount');
                if (! Decimal::of($amount)->isPositive()) {
                    self::fail('amount', 'money_invalid');
                }
                $method = self::method($input['method'] ?? null, 'method');
                $branch = self::shop();
                $draft = self::draft($l, $branch, $date, "Custom order {$l->number}: advance received", "custom_order:{$l->id}:advance:{$uuid}")
                    ->debit(self::acc(self::METHODS[$method]), $amount, null, $method)
                    ->credit(self::acc(T::CUSTOMER_ADVANCES), $amount, PartyRef::customer($l->party_id), 'advance');
                $journal = (new LedgerService)->post($draft, $by->id);
                self::hook($l);
                $row = self::paymentRow($l, $branch, CustomOrderPayment::ADVANCE, $date, $method, $amount, $uuid, (int) $journal->id, $by, self::optionalText($input['reference'] ?? null, 120));
                Activity::log('orders.advance', "কাস্টম অর্ডারের অগ্রিম: {$l->number}", $l, [
                    'number' => $l->number, 'amount' => $amount, 'method' => $method, 'branch_id' => $branch->id, 'journal_id' => (int) $journal->id,
                ], sensitive: true);

                return $row;
            });
        } catch (UniqueConstraintViolationException $ex) {
            if ($e = $find()) {
                return $e;
            }
            throw $ex;
        }
    }

    // ================================================================== ready

    public static function markReady(CustomOrder $o, array $input, User $by): CustomOrder
    {
        self::can($by, 'orders.manage');
        if ($o->fresh()?->status === CustomOrder::READY) {
            return $o->fresh();   // idempotent: a double click does nothing
        }

        return self::locked($o, [CustomOrder::OPEN], true, function (CustomOrder $l) use ($input, $by) {
            $date = self::opDate($l, $input['date'] ?? null);
            $l->forceFill(['status' => CustomOrder::READY, 'ready_on' => $date, 'ready_by' => $by->id])->save();
            Activity::log('orders.ready', "কাস্টম অর্ডার প্রস্তুত: {$l->number}", $l, ['number' => $l->number]);

            return $l;
        });
    }

    // ================================================================== deliver

    /**
     * Deliver the finished piece: issue the sale through InvoiceService for the order's customer with the order's
     * outstanding advance (capped at the invoice total) as an `advance` payment, then link the invoice.
     *
     * @param  array<string, mixed>  $input  client_uuid (also the invoice's), items: list<{item_id, discount?, rate?}>,
     *                                       payments?: list<{method, amount, reference?}> (anything but `advance`), expected_total?
     */
    public static function deliver(CustomOrder $o, array $input, User $by): CustomOrder
    {
        self::can($by, 'orders.manage');
        $uuid = self::uuid($input['client_uuid'] ?? null);
        $fresh = $o->fresh();
        if ($fresh && $fresh->status === CustomOrder::DELIVERED) {
            $inv = Invoice::withoutGlobalScopes()->find($fresh->invoice_id);
            if ($inv && $inv->client_uuid === $uuid) {
                return $fresh;   // idempotent: the same submit delivers once
            }
        }
        $extra = [];
        foreach ((array) ($input['payments'] ?? []) as $i => $p) {
            if (! is_array($p) || ($p['method'] ?? null) === 'advance') {
                self::fail("payments.{$i}.method", 'advance_is_automatic');
            }
            $extra[] = $p;
        }

        return self::locked($o, [CustomOrder::READY], true, function (CustomOrder $l) use ($input, $by, $uuid, $extra) {
            $grand = Decimal::of(InvoiceService::quote(['items' => $input['items'] ?? null])['totals']['grand_total']);
            $held = Decimal::of(self::advancePosition($l)['outstanding']);
            $apply = $held->min($grand);
            $payments = $apply->isPositive() ? array_merge([['method' => 'advance', 'amount' => $apply->toScale(2), 'reference' => $l->number]], $extra) : $extra;

            $invoice = InvoiceService::issue(array_filter([
                'client_uuid' => $uuid, 'items' => $input['items'] ?? null, 'payments' => $payments, 'party_id' => $l->party_id,
                'expected_total' => $input['expected_total'] ?? null,
            ], fn ($v) => $v !== null), $by);
            if (! $invoice->wasRecentlyCreated || (int) $invoice->party_id !== (int) $l->party_id) {
                self::fail('client_uuid', 'uuid_invalid');   // the uuid of some other, earlier sale
            }
            self::hook($l);

            $l->forceFill([
                'status' => CustomOrder::DELIVERED, 'invoice_id' => $invoice->id, 'advance_applied' => $apply->toScale(2),
                'delivered_on' => self::today(), 'delivered_by' => $by->id,
            ])->save();
            Activity::log('orders.deliver', "কাস্টম অর্ডার ডেলিভারি: {$l->number}", $l, [
                'number' => $l->number, 'invoice_id' => (int) $invoice->id, 'invoice_number' => $invoice->number, 'grand_total' => (string) $invoice->grand_total,
                'advance_applied' => $apply->toScale(2), 'due_total' => (string) $invoice->due_total,
            ], sensitive: true);

            return $l;
        });
    }

    // ================================================================== cancel

    /**
     * Cancel an open order. The advance still held is refunded to the customer today by a refund payment through
     * $input['refund_method']; the customer's advance balance must still cover it (an advance already spent on another
     * sale cannot be refunded in cash twice).
     *
     * @param  array<string, mixed>  $input  reason, refund_method? (required when an advance is held), client_uuid?, reference?
     */
    public static function cancel(CustomOrder $o, array $input, User $by): CustomOrder
    {
        self::can($by, 'orders.manage');
        $reason = trim((string) ($input['reason'] ?? ''));
        if ($reason === '' || mb_strlen($reason) > 500) {
            self::fail('reason', 'reason_required');
        }

        return self::locked($o, [CustomOrder::OPEN], true, function (CustomOrder $l) use ($input, $reason, $by) {
            $held = Decimal::of(self::advancePosition($l)['outstanding']);
            $journalId = null;
            $today = self::today();
            $method = null;
            if ($held->isPositive()) {
                $method = self::method($input['refund_method'] ?? null, 'refund_method');
                Party::whereKey($l->party_id)->lockForUpdate()->first();   // same lock InvoiceService takes before spending an advance
                $balance = Decimal::of(self::customerAdvanceBalance((int) $l->party_id));
                if ($held->gt($balance)) {
                    self::fail('refund_method', 'advance_spent', ['held' => $held->toScale(2), 'balance' => $balance->max(0)->toScale(2)]);
                }
                $branch = self::shop();
                $draft = self::draft($l, $branch, $today, "Cancel custom order {$l->number}: advance refunded", "custom_order:{$l->id}:refund")
                    ->debit(self::acc(T::CUSTOMER_ADVANCES), $held->toScale(2), PartyRef::customer($l->party_id), 'refund')
                    ->credit(self::acc(self::METHODS[$method]), $held->toScale(2), null, $method);
                $journalId = (int) (new LedgerService)->post($draft, $by->id)->id;
                self::hook($l);
                self::paymentRow($l, $branch, CustomOrderPayment::REFUND, $today, $method, $held->toScale(2), "refund-{$l->id}", $journalId, $by, self::optionalText($input['reference'] ?? null, 120));
            }
            $l->forceFill(['status' => CustomOrder::CANCELLED, 'cancel_journal_id' => $journalId, 'closed_on' => $today, 'closed_by' => $by->id, 'close_reason' => $reason])->save();
            Activity::log('orders.cancel', "কাস্টম অর্ডার বাতিল: {$l->number}", $l, [
                'number' => $l->number, 'reason' => $reason, 'refunded' => $held->toScale(2), 'method' => $method, 'journal_id' => $journalId,
            ], sensitive: true);

            return $l;
        });
    }

    // ================================================================== internals

    private static function paymentRow(CustomOrder $o, Shop $branch, string $kind, string $date, string $method, string $amount, string $uuid, int $journalId, User $by, ?string $reference): CustomOrderPayment
    {
        return CustomOrderPayment::create([
            'custom_order_id' => $o->id, 'shop_id' => $branch->id, 'business_id' => $o->business_id, 'party_id' => $o->party_id,
            'kind' => $kind, 'paid_on' => $date, 'method' => $method, 'amount' => $amount, 'reference' => $reference,
            'client_uuid' => $uuid, 'journal_id' => $journalId, 'created_by' => $by->id,
        ]);
    }

    private static function draft(CustomOrder $o, Shop $branch, string $date, string $memo, string $key): JournalDraft
    {
        return JournalDraft::on(new DateTimeImmutable($date.' 12:00:00', new DateTimeZone('Asia/Dhaka')), $memo)
            ->withIdempotencyKey($key)
            ->withSource('custom_order', $o->id)
            ->withBranch($branch->id);
    }

    /**
     * Lock the order, check its status is one of $statuses (and, when $ownBranch, that the acting branch is the order's),
     * and run $fn in one transaction.
     */
    private static function locked(CustomOrder $o, array $statuses, bool $ownBranch, \Closure $fn): mixed
    {
        self::$writing++;
        try {
            return DB::transaction(function () use ($o, $statuses, $ownBranch, $fn) {
                $l = CustomOrder::whereKey($o->id)->lockForUpdate()->first() ?? self::fail('order', 'not_found');
                if (! in_array($l->status, $statuses, true)) {
                    self::fail('order', 'bad_status', ['status' => __('orders.status.'.$l->status)]);
                }
                if ($ownBranch && (int) $l->shop_id !== (int) self::shop()->id) {
                    self::fail('order', 'wrong_branch');
                }

                return $fn($l);
            });
        } finally {
            self::$writing--;
        }
    }

    private static function hook(CustomOrder $o): void
    {
        if (self::$afterJournal) {
            (self::$afterJournal)($o);
        }
    }

    /** A Y-m-d operation date: valid, not in the future, not before the order date. */
    private static function opDate(CustomOrder $o, mixed $raw): string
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

    private static function blank(mixed $v): bool
    {
        return $v === null || (is_string($v) && trim($v) === '');
    }

    /** Optional grams: a WeightInput array or an exact string; floats refused. Empty -> null. */
    private static function optionalGrams(mixed $v, string $field): ?string
    {
        if (is_array($v)) {
            $empty = collect($v)->except('mode')->every(fn ($x) => self::blank($x) || $x === '0' || $x === 0);
            if ($empty) {
                return null;
            }
            $v = ItemInput::grams($v, $field);
        }
        if (self::blank($v)) {
            return null;
        }
        if (! is_string($v) && ! is_int($v)) {
            self::fail($field, 'weight_invalid');
        }
        $s = trim((string) $v);
        if (! preg_match('/^\d{1,9}(\.\d{1,5})?$/', $s) || ! Decimal::of($s)->isPositive()) {
            self::fail($field, 'weight_invalid');
        }

        return Decimal::of($s)->toScale(5);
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

    private static function method(mixed $v, string $field): string
    {
        $m = (string) $v;
        if (! isset(self::METHODS[$m])) {
            self::fail($field, 'method_invalid');
        }

        return $m;
    }

    private static function uuid(mixed $raw): string
    {
        $u = trim((string) $raw);
        if ($u === '' || mb_strlen($u) > 64 || ! preg_match('/^[A-Za-z0-9-]+$/', $u)) {
            self::fail('client_uuid', 'uuid_invalid');
        }

        return $u;
    }

    private static function optionalText(mixed $v, int $max): ?string
    {
        $s = trim((string) $v);

        return $s === '' ? null : mb_substr($s, 0, $max);
    }

    private static function nextNumber(Shop $shop, int $root): string
    {
        $key = ['business_id' => $root, 'branch_id' => $shop->id, 'type' => 'custom_order', 'series' => ''];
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
            self::fail('order', 'forbidden');
        }
    }

    private static function shop(): Shop
    {
        return Tenancy::shop() ?? throw new LogicException('Custom orders need a tenant (no shop resolved).');
    }

    private static function fail(string $field, string $key, array $params = []): never
    {
        throw ValidationException::withMessages([$field => __('orders.err.'.$key, $params)]);
    }
}
