<?php

namespace App\Support\OldGold;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\OldGoldLine;
use App\Models\OldGoldPayment;
use App\Models\OldGoldTransaction;
use App\Models\Party;
use App\Models\Purity as PurityModel;
use App\Models\Shop;
use App\Models\User;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\JournalDraft;
use App\Support\Activity;
use App\Support\Gold\RateBook;
use App\Support\Gold\ShopPricing;
use App\Support\Gold\ShopPricingException;
use App\Support\Gold\Weight;
use App\Support\Inventory\InvalidWeightException;
use App\Support\Inventory\ItemWeights;
use App\Support\Ledger\LedgerService;
use App\Support\Math\Decimal;
use App\Support\Math\RoundingMode;
use App\Support\Sales\StaleQuoteException;
use App\Support\Tenancy;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Old gold (Module 5). The ONLY writer of old_gold_* rows.
 *
 * quote()     — pure server valuation: per piece, net = gross − stone, fine = net × fineness (5 dp, once);
 *               gross value = net grams × current APPROVED rate per bhori of the piece's purity ÷ 11.664 (paisa, HALF_UP);
 *               deduction (khad) = gross value × deduction % (paisa, HALF_UP); value = gross value − deduction.
 *               The deduction % is the shop's setting `oldgold.deduction_percent` (default 0) unless a manual % is typed
 *               (needs oldgold.manage). No approved rate → refusal naming the purity. Exact Decimal only.
 * purchase()  — the customer sells old gold; the shop pays the full value (cash / bank / cheque / bKash / Nagad).
 *               One journal: Dr inventory_valuation, Cr the payment accounts; gold In old_gold_stock / Out gold_purchased.
 * recordExchange() + addExchangeTo() — called by InvoiceService::issue INSIDE its transaction when the sale carries an
 *               `old_gold` block: the value reduces the amount due; the invoice's single journal carries the lines.
 * cancel()    — purchases only, by reversal (oldgold.manage). An exchange is cancelled with its invoice.
 *
 * Posting map and open questions: docs/jewellery/05_OLD_GOLD.md.
 */
final class OldGoldService
{
    public const DEDUCTION_SETTING = 'oldgold.deduction_percent';

    public const NUMBER_PREFIX = 'OG';

    private const MONEY = '/^\d{1,14}(\.\d{1,2})?$/';

    private const PERCENT = '/^\d{1,2}(\.\d{1,4})?$/';

    private const MAX_LINES = 50;

    public const METHOD_ACCOUNTS = [
        'cash' => T::CASH_IN_HAND, 'bank' => T::BANK, 'cheque' => T::BANK, 'bkash' => T::BKASH, 'nagad' => T::NAGAD,
    ];

    private static int $writing = 0;

    /** Test hook: thrown right after the purchase journal is posted, to prove the purchase is one transaction. */
    public static ?\Closure $afterJournal = null;

    public static function writing(): bool
    {
        return self::$writing > 0;
    }

    // ================================================================== quote

    /**
     * @param  array{lines?: list<array>}  $input
     * @return array{lines: list<array>, totals: array{gross_value: string, deduction_total: string, total_value: string, fine_total: string}, manual_deduction: bool}
     */
    public static function quote(array $input, string $field = 'lines'): array
    {
        $shop = self::shop();
        $rows = $input['lines'] ?? null;
        if (! is_array($rows) || $rows === []) {
            self::fail($field, 'lines_empty');
        }
        if (count($rows) > self::MAX_LINES) {
            self::fail($field, 'lines_too_many');
        }
        $branchId = $shop->isBranch() ? $shop->id : null;
        $shopPct = self::shopDeduction($shop);

        $lines = [];
        $manualAny = false;
        $sum = ['gross' => Decimal::zero(), 'ded' => Decimal::zero(), 'value' => Decimal::zero(), 'fine' => Decimal::zero()];
        foreach (array_values($rows) as $i => $row) {
            $f = "{$field}.{$i}";
            if (! is_array($row)) {
                self::fail($f, 'line_invalid');
            }
            $pid = filter_var($row['purity_id'] ?? null, FILTER_VALIDATE_INT);
            $purity = $pid ? PurityModel::where('is_active', true)->find($pid) : null;
            if (! $purity) {
                self::fail("{$f}.purity_id", 'purity_missing');
            }
            if (! $purity->isConfigured()) {
                self::fail("{$f}.purity_id", 'purity_unconfigured', ['purity' => $purity->code]);
            }

            $gross = self::grams($row['gross_weight'] ?? null, "{$f}.gross_weight");
            $stone = self::grams($row['stone_weight'] ?? null, "{$f}.stone_weight");
            try {
                $w = ItemWeights::compute($gross, $stone, (string) $purity->fineness);
            } catch (InvalidWeightException $e) {
                self::fail($e->field === 'stone_weight' ? "{$f}.stone_weight" : "{$f}.gross_weight", 'weight_invalid');
            }

            $rate = RateBook::current($purity, $branchId);
            if (! $rate) {
                self::fail("{$f}.purity_id", 'no_rate', ['purity' => $purity->code]);
            }
            $perBhori = Decimal::of((string) $rate->rate_per_bhori);

            $manualRaw = $row['deduction_percent'] ?? null;
            $manual = ! ($manualRaw === null || (is_string($manualRaw) && trim($manualRaw) === ''));
            $pct = $manual ? self::percent($manualRaw, "{$f}.deduction_percent") : $shopPct;
            if ($manual && $pct->eq($shopPct)) {
                $manual = false;   // typing the shop's own figure is not an override
            }
            $manualAny = $manualAny || $manual;

            $grossValue = Decimal::of($w['net'])->mul($perBhori)->div(Weight::GRAMS_PER_BHORI, 2, RoundingMode::HalfUp);
            $deduction = $grossValue->percent($pct, 2, RoundingMode::HalfUp);
            $value = $grossValue->sub($deduction);
            if (! $value->isPositive()) {
                self::fail("{$f}.gross_weight", 'value_zero');
            }

            $desc = trim((string) ($row['description'] ?? ''));
            $lines[] = [
                'purity_id' => $purity->id,
                'purity_code' => $purity->code,
                'fineness' => Decimal::of((string) $purity->fineness)->toString(),
                'description' => $desc === '' ? null : mb_substr($desc, 0, 255),
                'gross_weight' => $w['gross'], 'stone_weight' => $w['stone'], 'net_weight' => $w['net'], 'fine_weight' => $w['fine'],
                'rate_per_bhori' => $perBhori->toScale(2),
                'rate_per_gram' => RateBook::perGram($perBhori),
                'rate_id' => $rate->id,
                'rate_effective_at' => $rate->effective_at?->format('Y-m-d H:i'),
                'deduction_percent' => $pct->toString(),
                'deduction_source' => $manual ? 'manual' : 'shop',
                'gross_value' => $grossValue->toScale(2),
                'deduction_amount' => $deduction->toScale(2),
                'value' => $value->toScale(2),
            ];
            $sum['gross'] = $sum['gross']->add($grossValue);
            $sum['ded'] = $sum['ded']->add($deduction);
            $sum['value'] = $sum['value']->add($value);
            $sum['fine'] = $sum['fine']->add($w['fine']);
        }

        return [
            'lines' => $lines,
            'totals' => [
                'gross_value' => $sum['gross']->toScale(2), 'deduction_total' => $sum['ded']->toScale(2),
                'total_value' => $sum['value']->toScale(2), 'fine_total' => $sum['fine']->toScale(5),
            ],
            'manual_deduction' => $manualAny,
            'shop_deduction_percent' => $shopPct->toString(),
        ];
    }

    // ================================================================== purchase

    /**
     * @param  array{client_uuid: string, party_id: mixed, lines: list<array>, payments: list<array>, expected_total?: mixed, note?: mixed}  $input
     *
     * @throws StaleQuoteException when expected_total differs from the server's total value
     */
    public static function purchase(array $input, User $by): OldGoldTransaction
    {
        $shop = self::shop();
        $root = $shop->businessRootId();
        $uuid = self::uuid($input);
        if ($existing = self::byUuid($root, $uuid)) {
            return $existing;
        }
        if (! $by->hasPermission('oldgold.manage')) {
            self::fail('lines', 'forbidden');
        }

        self::$writing++;
        try {
            return DB::transaction(fn () => self::purchaseLocked($input, $by, $shop, $root, $uuid));
        } catch (UniqueConstraintViolationException $e) {
            if ($existing = self::byUuid($root, $uuid)) {
                return $existing;
            }
            throw $e;
        } finally {
            self::$writing--;
        }
    }

    private static function purchaseLocked(array $input, User $by, Shop $shop, int $root, string $uuid): OldGoldTransaction
    {
        $quote = self::quote($input);
        $total = Decimal::of($quote['totals']['total_value']);
        self::checkExpected($input, $total, $quote);
        self::checkManual($quote, $by);
        $party = self::customer($input['party_id'] ?? null);

        $payments = self::payments($input['payments'] ?? null);
        $paid = array_reduce($payments, fn (Decimal $s, array $p) => $s->add($p['amount']), Decimal::zero());
        if (! $paid->eq($total)) {
            self::fail('payments', 'payment_mismatch', ['total' => $total->toScale(2)]);
        }

        $note = trim((string) ($input['note'] ?? ''));
        $tx = self::store($quote, OldGoldTransaction::PURCHASE, $party, $by, $shop, $root, $uuid, $paid, null, $note === '' ? null : mb_substr($note, 0, 500));
        foreach ($payments as $p) {
            OldGoldPayment::create(['old_gold_transaction_id' => $tx->id, 'shop_id' => $shop->id, 'method' => $p['method'], 'amount' => $p['amount'], 'reference' => $p['reference']]);
        }

        $tx->load(['lines', 'payments']);
        $journal = (new LedgerService)->post(self::journalFor($tx), $by->id);
        $tx->journal_id = (int) $journal->id;
        $tx->save();

        if (self::$afterJournal) {
            (self::$afterJournal)($tx);
        }

        Activity::log('oldgold.purchase', "পুরাতন স্বর্ণ ক্রয়: {$tx->number}", $tx, [
            'number' => $tx->number, 'branch_id' => $shop->id, 'party_id' => $party->id, 'lines' => count($quote['lines']),
            'total_value' => $tx->total_value, 'deduction_total' => $tx->deduction_total, 'fine_total' => $quote['totals']['fine_total'],
            'manual_deduction' => $quote['manual_deduction'], 'journal_id' => $tx->journal_id,
        ], sensitive: true);

        return $tx;
    }

    /** The journal of a purchase (money + fine gold), built only from the stored snapshot. */
    public static function journalFor(OldGoldTransaction $tx): JournalDraft
    {
        $acc = fn (string $key) => Account::bySystemKey($key)->toRef();
        $date = new DateTimeImmutable($tx->txn_date->format('Y-m-d').' 12:00:00', new DateTimeZone('Asia/Dhaka'));

        $draft = JournalDraft::on($date, "Old gold purchase {$tx->number}")
            ->withIdempotencyKey("old_gold:{$tx->id}:post")
            ->withSource('old_gold', $tx->id)
            ->withBranch($tx->shop_id)
            ->debit($acc(T::INVENTORY_VALUATION), Decimal::of((string) $tx->total_value)->toScale(2), null, 'old gold');
        foreach ($tx->payments as $p) {
            $draft = $draft->credit($acc(self::METHOD_ACCOUNTS[$p->method]), (string) $p->amount, null, $p->method);
        }

        return self::goldLines($draft, $tx);
    }

    // ================================================================== exchange (inside InvoiceService::issue)

    /**
     * Validate the optional `old_gold` block of a sale. Returns null when the sale carries no old gold.
     *
     * @return array|null the quote() result
     */
    public static function exchangeQuote(mixed $block, ?User $by = null): ?array
    {
        if ($block === null || $block === [] || (is_array($block) && ($block['lines'] ?? []) === [])) {
            return null;
        }
        if (! is_array($block)) {
            self::fail('old_gold', 'line_invalid');
        }
        if ($by && ! $by->hasPermission('oldgold.manage')) {
            self::fail('old_gold', 'forbidden');
        }
        $quote = self::quote($block, 'old_gold.lines');
        if ($by) {
            self::checkManual($quote, $by, 'old_gold.lines');
        }

        return $quote;
    }

    /** Store the exchange rows of an invoice (inside InvoiceService's transaction, before its journal is posted). */
    public static function recordExchange(Invoice $invoice, array $quote, Party $party, User $by): OldGoldTransaction
    {
        $shop = self::shop();
        self::$writing++;
        try {
            return self::store($quote, OldGoldTransaction::EXCHANGE, $party, $by, $shop, (int) $invoice->business_id,
                "invoice-{$invoice->id}", Decimal::zero(), $invoice->id, null);
        } finally {
            self::$writing--;
        }
    }

    /** The exchange part of an invoice's journal: Dr inventory_valuation (old-gold value); gold In old_gold_stock / Out gold_purchased. */
    public static function addExchangeTo(JournalDraft $draft, Invoice $invoice): JournalDraft
    {
        $tx = OldGoldTransaction::where('invoice_id', $invoice->id)->with('lines')->first();
        if (! $tx) {
            return $draft;
        }
        $draft = $draft->debit(Account::bySystemKey(T::INVENTORY_VALUATION)->toRef(), Decimal::of((string) $tx->total_value)->toScale(2), null, "old gold {$tx->number}");

        return self::goldLines($draft, $tx);
    }

    /** Attach the invoice's journal to its exchange row (same transaction). */
    public static function attachInvoiceJournal(Invoice $invoice, User $by): ?OldGoldTransaction
    {
        $tx = OldGoldTransaction::where('invoice_id', $invoice->id)->first();
        if (! $tx) {
            return null;
        }
        self::$writing++;
        try {
            $tx->journal_id = (int) $invoice->journal_id;
            $tx->save();
        } finally {
            self::$writing--;
        }
        Activity::log('oldgold.exchange', "পুরাতন স্বর্ণ বদল: {$tx->number} (চালান {$invoice->number})", $tx, [
            'number' => $tx->number, 'invoice_id' => $invoice->id, 'party_id' => $tx->party_id, 'total_value' => $tx->total_value,
            'deduction_total' => $tx->deduction_total, 'journal_id' => $tx->journal_id,
        ], sensitive: true);

        return $tx;
    }

    /** Called by InvoiceService::cancel inside its transaction: the invoice reversal already undid the exchange lines. */
    public static function cancelWithInvoice(Invoice $invoice, int $reversalId, string $reason, User $by): void
    {
        $tx = OldGoldTransaction::where('invoice_id', $invoice->id)->lockForUpdate()->first();
        if (! $tx || $tx->isCancelled()) {
            return;
        }
        self::$writing++;
        try {
            $tx->forceFill(['status' => OldGoldTransaction::CANCELLED, 'cancel_journal_id' => $reversalId, 'cancelled_at' => now(),
                'cancelled_by' => $by->id, 'cancel_reason' => $reason])->save();
        } finally {
            self::$writing--;
        }
        Activity::log('oldgold.cancel', "পুরাতন স্বর্ণ বদল বাতিল (চালানের সাথে): {$tx->number}", $tx, [
            'number' => $tx->number, 'invoice_id' => $invoice->id, 'reason' => $reason, 'cancel_journal_id' => $reversalId,
        ], sensitive: true);
    }

    // ================================================================== cancel (purchase)

    public static function cancel(OldGoldTransaction $tx, string $reason, User $by): OldGoldTransaction
    {
        $shop = self::shop();
        $reason = trim($reason);
        if (! $by->hasPermission('oldgold.manage')) {
            self::fail('reason', 'forbidden_cancel');
        }
        if ($reason === '' || mb_strlen($reason) > 500) {
            self::fail('reason', 'reason_required');
        }

        self::$writing++;
        try {
            return DB::transaction(function () use ($tx, $reason, $by, $shop) {
                $locked = OldGoldTransaction::whereKey($tx->id)->lockForUpdate()->first() ?? self::fail('transaction', 'not_found');
                if ($locked->type === OldGoldTransaction::EXCHANGE) {
                    self::fail('transaction', 'cancel_via_invoice');
                }
                if ($locked->isCancelled()) {
                    self::fail('transaction', 'already_cancelled');
                }
                if ((int) $locked->shop_id !== (int) $shop->id) {
                    self::fail('transaction', 'wrong_branch');
                }

                $reversal = (new LedgerService)->reverse((int) $locked->journal_id, new DateTimeImmutable('now', new DateTimeZone('Asia/Dhaka')), "Cancel old gold {$locked->number}: {$reason}", $by->id);
                $locked->forceFill([
                    'status' => OldGoldTransaction::CANCELLED, 'cancel_journal_id' => (int) $reversal->id, 'cancelled_at' => now(),
                    'cancelled_by' => $by->id, 'cancel_reason' => $reason,
                ])->save();

                Activity::log('oldgold.cancel', "পুরাতন স্বর্ণ ক্রয় বাতিল: {$locked->number}", $locked, [
                    'number' => $locked->number, 'reason' => $reason, 'total_value' => $locked->total_value,
                    'journal_id' => $locked->journal_id, 'cancel_journal_id' => $locked->cancel_journal_id,
                ], sensitive: true);

                return $locked;
            });
        } finally {
            self::$writing--;
        }
    }

    // ================================================================== helpers

    private static function store(array $quote, string $type, Party $party, User $by, Shop $shop, int $root, string $uuid, Decimal $paid, ?int $invoiceId, ?string $note): OldGoldTransaction
    {
        $t = $quote['totals'];
        $tx = OldGoldTransaction::create([
            'shop_id' => $shop->id, 'business_id' => $root, 'number' => self::nextNumber($shop, $root), 'client_uuid' => $uuid,
            'type' => $type, 'party_id' => $party->id, 'txn_date' => now()->toDateString(), 'status' => OldGoldTransaction::POSTED,
            'gross_value' => $t['gross_value'], 'deduction_total' => $t['deduction_total'], 'total_value' => $t['total_value'],
            'paid_total' => $paid->toScale(2), 'invoice_id' => $invoiceId, 'note' => $note, 'created_by' => $by->id,
        ]);
        foreach ($quote['lines'] as $l) {
            OldGoldLine::create([
                'old_gold_transaction_id' => $tx->id, 'shop_id' => $shop->id, 'purity_id' => $l['purity_id'], 'purity_code' => $l['purity_code'],
                'fineness' => $l['fineness'], 'description' => $l['description'], 'gross_weight' => $l['gross_weight'],
                'stone_weight' => $l['stone_weight'], 'net_weight' => $l['net_weight'], 'fine_weight' => $l['fine_weight'],
                'rate_per_bhori' => $l['rate_per_bhori'], 'rate_id' => $l['rate_id'], 'deduction_percent' => $l['deduction_percent'],
                'deduction_source' => $l['deduction_source'], 'gross_value' => $l['gross_value'], 'deduction_amount' => $l['deduction_amount'],
                'value' => $l['value'],
            ]);
        }

        return $tx;
    }

    private static function goldLines(JournalDraft $draft, OldGoldTransaction $tx): JournalDraft
    {
        $acc = fn (string $key) => Account::bySystemKey($key)->toRef();
        foreach ($tx->lines as $l) {
            $draft = $draft
                ->goldIn($acc(T::OLD_GOLD_STOCK), $l->purity_code, (string) $l->net_weight, (string) $l->fine_weight, null, $tx->number)
                ->goldOut($acc(T::GOLD_PURCHASED), $l->purity_code, (string) $l->net_weight, (string) $l->fine_weight, null, $tx->number);
        }

        return $draft;
    }

    private static function checkExpected(array $input, Decimal $total, array $quote): void
    {
        if (array_key_exists('expected_total', $input) && $input['expected_total'] !== null && $input['expected_total'] !== '') {
            $expected = (string) $input['expected_total'];
            if (! preg_match('/^\d{1,14}(\.\d{1,2})?$/', $expected) || ! Decimal::of($expected)->eq($total)) {
                throw new StaleQuoteException($expected, $quote);
            }
        }
    }

    private static function checkManual(array $quote, User $by, string $field = 'lines'): void
    {
        if ($quote['manual_deduction'] && ! $by->hasPermission('oldgold.manage')) {
            self::fail($field, 'forbidden_manual_deduction');
        }
    }

    public static function customer(mixed $partyId, string $field = 'party_id'): Party
    {
        if ($partyId === null || $partyId === '' || ! filter_var($partyId, FILTER_VALIDATE_INT)) {
            self::fail($field, 'party_required');
        }
        $party = Party::whereKey((int) $partyId)->first();   // business-wide (tenant scope)
        if (! $party || ! $party->is_customer || ! $party->is_active) {
            self::fail($field, 'party_required');
        }

        return $party;
    }

    /** A weight from the form: a grams string, or the WeightInput object (grams or bhori/ana/ratti/point). */
    private static function grams(mixed $raw, string $field): string
    {
        if ($raw === null || $raw === '') {
            return '0';
        }
        if (is_float($raw)) {
            self::fail($field, 'weight_invalid');
        }
        if (is_array($raw) && ($raw['mode'] ?? 'gram') !== 'traditional') {
            $raw = $raw['gram'] ?? '';
            if ($raw === null || $raw === '') {
                return '0';
            }
        }
        if (! is_array($raw)) {
            if (! is_string($raw) && ! is_int($raw)) {
                self::fail($field, 'weight_invalid');
            }

            return trim((string) $raw);   // plain grams: ItemWeights refuses more than 5 decimals (no silent rounding)
        }
        try {
            $w = ShopPricing::weight($raw);   // bhori/ana/ratti/point: a fractional point is rounded once to 5 dp
        } catch (ShopPricingException|\InvalidArgumentException) {
            self::fail($field, 'weight_invalid');
        }

        return $w->toDatabase();
    }

    private static function percent(mixed $raw, string $field): Decimal
    {
        if (! is_string($raw) && ! is_int($raw)) {
            self::fail($field, 'percent_invalid');
        }
        $s = trim((string) $raw);
        if (! preg_match(self::PERCENT, $s)) {
            self::fail($field, 'percent_invalid');
        }

        return Decimal::of($s);
    }

    public static function shopDeduction(Shop $shop): Decimal
    {
        $v = $shop->setting(self::DEDUCTION_SETTING);
        if ($v === null || $v === '') {
            return Decimal::zero();
        }
        $s = trim((string) $v);
        if (! preg_match(self::PERCENT, $s)) {
            throw ValidationException::withMessages(['lines' => __('oldgold.err.setting_invalid')]);
        }

        return Decimal::of($s);
    }

    /** @return list<array{method: string, amount: string, reference: ?string}> */
    private static function payments(mixed $rows): array
    {
        if (! is_array($rows)) {
            self::fail('payments', 'payment_invalid');
        }
        $out = [];
        foreach (array_values($rows) as $i => $p) {
            $method = is_array($p) ? ($p['method'] ?? null) : null;
            if (! in_array($method, OldGoldPayment::METHODS, true)) {
                self::fail("payments.{$i}.method", 'method_invalid');
            }
            $raw = $p['amount'] ?? null;
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                continue;
            }
            if ((! is_string($raw) && ! is_int($raw)) || ! preg_match(self::MONEY, trim((string) $raw))) {
                self::fail("payments.{$i}.amount", 'money_invalid');
            }
            $amount = Decimal::of(trim((string) $raw));
            if ($amount->isZero()) {
                continue;
            }
            $ref = trim((string) ($p['reference'] ?? ''));
            $out[] = ['method' => $method, 'amount' => $amount->toScale(2), 'reference' => $ref === '' ? null : mb_substr($ref, 0, 120)];
        }

        return $out;
    }

    private static function nextNumber(Shop $shop, int $root): string
    {
        $key = ['business_id' => $root, 'branch_id' => $shop->id, 'type' => 'old_gold', 'series' => ''];
        DB::table('document_counters')->insertOrIgnore($key + ['last_number' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $last = (int) DB::table('document_counters')->where($key)->lockForUpdate()->value('last_number');
        $next = $last + 1;
        DB::table('document_counters')->where($key)->update(['last_number' => $next, 'updated_at' => now()]);

        return self::NUMBER_PREFIX.'-'.$shop->id.'-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    private static function uuid(array $input): string
    {
        $uuid = trim((string) ($input['client_uuid'] ?? ''));
        if ($uuid === '' || mb_strlen($uuid) > 64 || ! preg_match('/^[A-Za-z0-9-]+$/', $uuid)) {
            self::fail('client_uuid', 'uuid_invalid');
        }

        return $uuid;
    }

    private static function byUuid(int $root, string $uuid): ?OldGoldTransaction
    {
        return OldGoldTransaction::where('business_id', $root)->where('client_uuid', $uuid)->first();
    }

    private static function shop(): Shop
    {
        return Tenancy::shop() ?? throw new LogicException('Old gold needs a tenant (no shop resolved).');
    }

    private static function fail(string $field, string $key, array $params = []): never
    {
        throw ValidationException::withMessages([$field => __('oldgold.err.'.$key, $params)]);
    }
}
