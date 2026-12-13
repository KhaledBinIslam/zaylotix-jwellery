<?php

namespace App\Support\Sales;

use App\Models\Account;
use App\Models\GoldRate;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceOrnamentLine;
use App\Models\OrnamentProduct;
use App\Support\Ornaments\OrnamentService;
use App\Models\InvoicePayment;
use App\Models\Item;
use App\Models\Party;
use App\Models\Purity as PurityModel;
use App\Models\Shop;
use App\Models\User;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\PartyRef;
use App\Support\Activity;
use App\Support\Gold\Pricing\Discount;
use App\Support\Gold\Pricing\GoldPriceCalculator;
use App\Support\Gold\Pricing\MakingCharge;
use App\Support\Gold\Pricing\PriceRequest;
use App\Support\Gold\Pricing\RoundingPolicy;
use App\Support\Gold\Pricing\Wastage;
use App\Support\Gold\RateBook;
use App\Support\Gold\ShopPricing;
use App\Support\Gold\ShopPricingException;
use App\Support\Gold\Weight;
use App\Support\Inventory\StockService;
use App\Support\Ledger\LedgerService;
use App\Support\Math\Decimal;
use App\Support\Tenancy;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;

/**
 * Selling jewellery (Module 4). The ONLY writer of invoices.
 *
 * quote()  — pure server pricing of a cart: every line is an item IN STOCK at the ACTING branch, priced with the current
 *            APPROVED rate of its purity for that branch (or a manual rate), the item's own making/wastage/stone charge,
 *            an optional line discount, and the shop's VAT/rounding settings (ShopPricing). A rate is never guessed.
 *            Lines are priced at paisa (no final step); the shop's rounding step is applied ONCE to the invoice total.
 * issue()  — one DB transaction: re-price, stale check, permission rules, items sold, number, rows, ONE journal.
 * cancel() — full cancellation only: reverses the journal, returns the items, sets the cancel columns once.
 *
 * Posting map: docs/jewellery/04_INVOICING.md. All money and weights are exact decimal strings.
 */
final class InvoiceService
{
    public const NUMBER_PREFIX_SETTING = 'invoicing.number_prefix';

    public const DEFAULT_PREFIX = 'INV';

    private const MONEY = '/^\d{1,14}(\.\d{1,2})?$/';

    private const MAX_LINES = 100;

    /** cash-like payment method => chart-of-accounts system key (advance is handled separately: it needs the party) */
    public const METHOD_ACCOUNTS = [
        'cash' => T::CASH_IN_HAND, 'bank' => T::BANK, 'card' => T::BANK, 'cheque' => T::BANK, 'bkash' => T::BKASH, 'nagad' => T::NAGAD,
    ];

    private static int $writing = 0;

    /** Test hook: thrown right after the journal is posted, to prove the whole issue is one transaction. */
    public static ?\Closure $afterJournal = null;

    public static function writing(): bool
    {
        return self::$writing > 0;
    }

    // ================================================================== quote

    /**
     * @param  array{items?: list<array{item_id: mixed, discount?: mixed, rate?: mixed}>, payments?: list<array>}  $input
     * @return array{lines: list<array>, totals: array<string,string>}
     */
    public static function quote(array $input): array
    {
        $shop = self::shop();
        $rows = $input['items'] ?? null;
        $ornRows = $input['ornaments'] ?? null;
        if ($ornRows !== null && ! is_array($ornRows)) {
            self::fail('ornaments', 'cart_empty');
        }
        $ornRows = array_values((array) $ornRows);
        if ($rows === null && $ornRows !== []) {
            $rows = [];   // an ornaments-only invoice
        }
        if (! is_array($rows) || ($rows === [] && $ornRows === [])) {
            self::fail('items', 'cart_empty');
        }
        if (count($rows) + count($ornRows) > self::MAX_LINES) {
            self::fail('items', 'cart_too_big');
        }
        if ($ornRows !== [] && ! OrnamentService::enabled($shop)) {
            self::fail('ornaments', 'ornaments_off');
        }

        $taxPolicy = self::taxPolicy($shop);
        $shopRounding = ShopPricing::rounding($shop);
        $lineRounding = new RoundingPolicy(2, $shopRounding->moneyMode);
        $branchId = $shop->isBranch() ? $shop->id : null;

        $lines = [];
        $seen = [];
        $sum = ['subtotal' => Decimal::zero(), 'discount_total' => Decimal::zero(), 'tax_total' => Decimal::zero(), 'before_round' => Decimal::zero()];

        foreach (array_values($rows) as $i => $row) {
            $id = is_array($row) ? filter_var($row['item_id'] ?? null, FILTER_VALIDATE_INT) : false;
            if (! $id || $id < 1) {
                self::fail("items.{$i}", 'item_missing');
            }
            if (isset($seen[$id])) {
                self::fail("items.{$i}", 'item_twice');
            }
            $seen[$id] = true;

            $item = Item::with('category')->find($id);   // acting branch only (tenant scope)
            if (! $item) {
                self::fail("items.{$i}", 'item_missing');
            }
            if ($item->status !== Item::IN_STOCK) {
                self::fail("items.{$i}", 'item_not_in_stock', ['tag' => $item->tag_no]);
            }
            $purity = PurityModel::find($item->purity_id);
            if (! $purity || ! $purity->isConfigured()) {
                self::fail("items.{$i}", 'purity_unconfigured', ['tag' => $item->tag_no]);
            }

            $manual = self::optionalMoney($row['rate'] ?? null, "items.{$i}.rate");
            if ($manual !== null && ! Decimal::of($manual)->isPositive()) {
                self::fail("items.{$i}.rate", 'rate_invalid');
            }
            $rate = null;
            if ($manual === null) {
                $rate = RateBook::current($purity, $branchId);
                if (! $rate) {
                    self::fail("items.{$i}", 'no_rate', ['purity' => $purity->code, 'tag' => $item->tag_no]);
                }
            }
            $perBhori = $manual ?? (string) $rate->rate_per_bhori;
            $discount = self::optionalMoney($row['discount'] ?? null, "items.{$i}.discount") ?? '0';

            try {
                $price = GoldPriceCalculator::quote(new PriceRequest(
                    grossWeight: Weight::fromGrams((string) $item->gross_weight),
                    purity: $purity->toValue(),
                    ratePerBhori: $perBhori,
                    stoneWeight: Weight::fromGrams((string) ($item->stone_weight ?? '0')),
                    wastage: match ($item->wastage_type) {
                        'percent' => Wastage::percent((string) $item->wastage_value),
                        'grams' => Wastage::grams((string) $item->wastage_value),
                        default => Wastage::none(),
                    },
                    makingCharge: match ($item->making_type) {
                        'per_gram' => MakingCharge::perGram((string) $item->making_value),
                        'per_bhori' => MakingCharge::perBhori((string) $item->making_value),
                        'fixed' => MakingCharge::fixed((string) $item->making_value),
                        'percent_of_gold' => MakingCharge::percentOfGold((string) $item->making_value),
                        default => MakingCharge::none(),
                    },
                    stoneCharge: (string) ($item->stone_charge ?? '0'),
                    discount: Decimal::of($discount)->isZero() ? Discount::none() : Discount::fixed($discount),
                    taxPolicy: $taxPolicy,
                    roundingPolicy: $lineRounding,
                ))->toArray();
            } catch (InvalidArgumentException) {
                self::fail("items.{$i}.discount", 'discount_too_big', ['tag' => $item->tag_no]);
            }
            foreach (['gold_value', 'wastage_value', 'making_charge', 'stone_charge', 'subtotal', 'discount', 'taxable_base', 'tax', 'grand_total'] as $k) {
                $price[$k] = Decimal::of($price[$k])->toScale(2);   // the library trims zeros; invoices show paisa
            }

            $lines[] = [
                'item_id' => $item->id,
                'tag_no' => $item->tag_no,
                'name' => $item->name_bn ?: ($item->name_en ?: ($item->category?->name_bn ?? $item->tag_no)),
                'category' => $item->category?->name_bn ?? $item->category?->code,
                'purity_code' => $purity->code,
                'fineness' => Decimal::of((string) $purity->fineness)->toString(),
                'gross_weight' => Decimal::of((string) $item->gross_weight)->toScale(5),
                'stone_weight' => Decimal::of((string) ($item->stone_weight ?? '0'))->toScale(5),
                'net_weight' => Decimal::of((string) $item->net_weight)->toScale(5),
                'fine_weight' => Decimal::of((string) $item->fine_weight)->toScale(5),   // the stock snapshot (what leaves stock)
                'rate_per_bhori' => Decimal::of($perBhori)->toScale(2),
                'rate_per_gram' => RateBook::perGram($perBhori),
                'rate_id' => $rate?->id,
                'rate_source' => $manual === null ? 'book' : 'manual',
                'rate_effective_at' => $rate?->effective_at?->format('Y-m-d H:i'),
                'making_type' => $item->making_type ?: 'none',
                'making_value' => $item->making_value === null ? null : Decimal::of((string) $item->making_value)->toString(),
                'wastage_type' => $item->wastage_type ?: 'none',
                'wastage_value' => $item->wastage_value === null ? null : Decimal::of((string) $item->wastage_value)->toString(),
                'gold_value' => $price['gold_value'],
                'wastage_value_amount' => $price['wastage_value'],
                'making_charge' => $price['making_charge'],
                'stone_charge' => $price['stone_charge'],
                'subtotal' => $price['subtotal'],
                'line_discount' => $price['discount'],
                'taxable' => $price['taxable_base'],
                'tax' => $price['tax'],
                'line_total' => $price['grand_total'],
            ];
            $sum['subtotal'] = $sum['subtotal']->add($price['subtotal']);
            $sum['discount_total'] = $sum['discount_total']->add($price['discount']);
            $sum['tax_total'] = $sum['tax_total']->add($price['tax']);
            $sum['before_round'] = $sum['before_round']->add($price['grand_total']);
        }

        $ornLines = [];
        $ornSeen = [];
        foreach ($ornRows as $i => $row) {
            $line = self::quoteOrnament($row, $i, $shop, $taxPolicy, $lineRounding, $ornSeen);
            $ornLines[] = $line;
            $sum['subtotal'] = $sum['subtotal']->add($line['subtotal']);
            $sum['discount_total'] = $sum['discount_total']->add($line['line_discount']);
            $sum['tax_total'] = $sum['tax_total']->add($line['tax']);
            $sum['before_round'] = $sum['before_round']->add($line['line_total']);
        }

        $grand = $shopRounding->step === null ? $sum['before_round'] : $sum['before_round']->roundToMultiple($shopRounding->step, $shopRounding->stepMode);

        return [
            'lines' => $lines,
            ...($ornLines === [] ? [] : ['ornament_lines' => $ornLines]),
            'totals' => [
                'subtotal' => $sum['subtotal']->toScale(2),
                'discount_total' => $sum['discount_total']->toScale(2),
                'tax_total' => $sum['tax_total']->toScale(2),
                'round_off' => $grand->sub($sum['before_round'])->toScale(2),
                'grand_total' => $grand->toScale(2),
                'tax_rate' => $taxPolicy->ratePercent->toString(),
                'tax_base' => $taxPolicy->isZeroRated() ? null : $taxPolicy->base->value,
            ],
        ];
    }

    /** quote() plus the payment split: paid and due, as the server computes them (never the browser). */
    public static function quoteWithPayments(array $input): array
    {
        $quote = self::quote($input);
        $payments = self::payments($input['payments'] ?? []);
        $paid = array_reduce($payments, fn (Decimal $s, array $p) => $s->add($p['amount']), Decimal::zero());
        $grand = Decimal::of($quote['totals']['grand_total']);
        if ($old = \App\Support\OldGold\OldGoldService::exchangeQuote($input['old_gold'] ?? null)) {
            $quote['old_gold'] = $old;
            $quote['totals']['old_gold_total'] = $old['totals']['total_value'];
            $paid = $paid->add($old['totals']['total_value']);
        }
        $quote['totals']['paid_total'] = $paid->toScale(2);
        $quote['totals']['due_total'] = $grand->sub($paid)->max(0)->toScale(2);
        $quote['totals']['overpaid'] = $paid->gt($grand);

        return $quote;
    }

    // ================================================================== issue

    /**
     * @param  array{client_uuid: string, items: list<array>, payments?: list<array>, party_id?: mixed, expected_total?: mixed}  $input
     *
     * @throws StaleQuoteException when expected_total differs from the server's grand total
     * @throws ValidationException on any business rule
     */
    public static function issue(array $input, User $by): Invoice
    {
        $shop = self::shop();
        $root = $shop->businessRootId();
        $uuid = trim((string) ($input['client_uuid'] ?? ''));
        if ($uuid === '' || mb_strlen($uuid) > 64 || ! preg_match('/^[A-Za-z0-9-]+$/', $uuid)) {
            self::fail('client_uuid', 'uuid_invalid');
        }
        if ($existing = self::byUuid($root, $uuid)) {
            return $existing; // idempotent: the same submit is never posted twice
        }
        if (! $by->hasPermission('pos.sell')) {
            self::fail('items', 'forbidden_sell');
        }

        self::$writing++;
        try {
            return DB::transaction(fn () => self::issueLocked($input, $by, $shop, $root, $uuid));
        } catch (UniqueConstraintViolationException $e) {
            // a concurrent submit with the same uuid won the race: return its invoice
            if ($existing = self::byUuid($root, $uuid)) {
                return $existing;
            }
            throw $e;
        } finally {
            self::$writing--;
        }
    }

    private static function issueLocked(array $input, User $by, Shop $shop, int $root, string $uuid): Invoice
    {
        $quote = self::quote($input);
        $t = $quote['totals'];
        $grand = Decimal::of($t['grand_total']);

        if (array_key_exists('expected_total', $input) && $input['expected_total'] !== null && $input['expected_total'] !== '') {
            $expected = (string) $input['expected_total'];
            if (! preg_match('/^-?\d{1,14}(\.\d{1,2})?$/', $expected) || ! Decimal::of($expected)->eq($grand)) {
                throw new StaleQuoteException($expected, $quote);
            }
        }

        $manual = collect($quote['lines'])->contains(fn ($l) => $l['rate_source'] === 'manual')
            || collect($quote['ornament_lines'] ?? [])->contains(fn ($l) => $l['price_source'] === 'manual');
        $discounted = ! Decimal::of($t['discount_total'])->isZero();
        if (($manual || $discounted) && ! $by->hasPermission('sales.discount')) {
            self::fail($manual ? 'items' : 'discount', $manual ? 'forbidden_manual_rate' : 'forbidden_discount');
        }

        $payments = self::payments($input['payments'] ?? []);
        $paid = array_reduce($payments, fn (Decimal $s, array $p) => $s->add($p['amount']), Decimal::zero());
        // optional old gold taken in part-payment (Module 5): its value counts as paid; posted in this same journal
        $oldGold = \App\Support\OldGold\OldGoldService::exchangeQuote($input['old_gold'] ?? null, $by);
        if ($oldGold) {
            $paid = $paid->add($oldGold['totals']['total_value']);
        }
        if ($paid->gt($grand)) {
            self::fail($oldGold ? 'old_gold' : 'payments', $oldGold ? 'overpaid' : 'overpaid');
        }
        $due = $grand->sub($paid);

        $party = null;
        $partyId = $input['party_id'] ?? null;
        if ($partyId !== null && $partyId !== '') {
            $party = Party::whereKey((int) $partyId)->lockForUpdate()->first();   // business-wide; locked so advances cannot be spent twice
            if (! $party || ! $party->is_customer || ! $party->is_active) {
                self::fail('party_id', 'party_invalid');
            }
        }
        if ($due->isPositive()) {
            if (! $party) {
                self::fail('party_id', 'walk_in_must_pay');
            }
            if (! $by->hasPermission('sales.credit')) {
                self::fail('payments', 'forbidden_credit');
            }
        }

        if ($oldGold && ! $party) {
            throw ValidationException::withMessages(['party_id' => __('oldgold.err.exchange_needs_party')]);
        }

        $advance = array_reduce($payments, fn (Decimal $s, array $p) => $p['method'] === 'advance' ? $s->add($p['amount']) : $s, Decimal::zero());
        if ($advance->isPositive()) {
            if (! $party) {
                self::fail('payments', 'advance_needs_party');
            }
            $available = (new LedgerService)->partyBalances(PartyRef::customer($party->id))
                ->moneyBalance(Account::bySystemKey(T::CUSTOMER_ADVANCES)->toRef());
            if ($advance->gt($available)) {
                self::fail('payments', 'advance_insufficient', ['available' => $available->max(0)->toScale(2)]);
            }
        }

        $now = now();
        $invoice = Invoice::create([
            'shop_id' => $shop->id, 'business_id' => $root, 'number' => self::nextNumber($shop, $root), 'client_uuid' => $uuid,
            'issue_date' => $now->toDateString(), 'party_id' => $party?->id, 'status' => Invoice::POSTED,
            'subtotal' => $t['subtotal'], 'discount_total' => $t['discount_total'], 'tax_total' => $t['tax_total'],
            'round_off' => $t['round_off'], 'grand_total' => $t['grand_total'],
            'paid_total' => $paid->toScale(2), 'due_total' => $due->toScale(2), 'created_by' => $by->id,
        ]);

        $costs = Item::whereIn('id', array_column($quote['lines'], 'item_id'))->pluck('cost_price', 'id');
        foreach ($quote['lines'] as $l) {
            $cost = $costs[$l['item_id']] ?? null;
            InvoiceLine::create([
                'invoice_id' => $invoice->id, 'shop_id' => $shop->id, 'item_id' => $l['item_id'], 'tag_no' => $l['tag_no'], 'name' => mb_substr((string) $l['name'], 0, 255),
                'category' => $l['category'] === null ? null : mb_substr($l['category'], 0, 60), 'purity_code' => $l['purity_code'],
                'fineness' => $l['fineness'], 'gross_weight' => $l['gross_weight'], 'stone_weight' => $l['stone_weight'],
                'net_weight' => $l['net_weight'], 'fine_weight' => $l['fine_weight'], 'rate_per_bhori' => $l['rate_per_bhori'],
                'rate_id' => $l['rate_id'], 'rate_source' => $l['rate_source'], 'making_type' => $l['making_type'], 'making_value' => $l['making_value'],
                'wastage_type' => $l['wastage_type'], 'wastage_value' => $l['wastage_value'], 'gold_value' => $l['gold_value'],
                'wastage_value_amount' => $l['wastage_value_amount'], 'making_charge' => $l['making_charge'], 'stone_charge' => $l['stone_charge'],
                'line_discount' => $l['line_discount'], 'taxable' => $l['taxable'], 'tax' => $l['tax'], 'line_total' => $l['line_total'],
                'cost_price' => $cost === null ? null : Decimal::of((string) $cost)->toScale(2),
            ]);
            StockService::markSold(Item::findOrFail($l['item_id']), 'invoice', (string) $invoice->id, $by->id);
        }
        foreach ($quote['ornament_lines'] ?? [] as $l) {
            // the stock row is locked here and the quantity re-checked: two tills can never sell the same last piece
            $cost = OrnamentService::sell($l['product_id'], $l['quantity'], $invoice, $by->id);
            InvoiceOrnamentLine::create([
                'invoice_id' => $invoice->id, 'shop_id' => $shop->id, 'product_id' => $l['product_id'], 'code' => $l['code'],
                'name' => mb_substr((string) $l['name'], 0, 255), 'category' => $l['category'] === null ? null : mb_substr($l['category'], 0, 60),
                'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'], 'price_source' => $l['price_source'], 'subtotal' => $l['subtotal'],
                'line_discount' => $l['line_discount'], 'taxable' => $l['taxable'], 'tax' => $l['tax'], 'line_total' => $l['line_total'],
                'unit_cost' => $cost['unit_cost'], 'cost_total' => $cost['cost_total'],
            ]);
        }
        foreach ($payments as $p) {
            InvoicePayment::create(['invoice_id' => $invoice->id, 'shop_id' => $shop->id, 'method' => $p['method'], 'amount' => $p['amount'], 'reference' => $p['reference']]);
        }

        if ($oldGold) {
            \App\Support\OldGold\OldGoldService::recordExchange($invoice, $oldGold, $party, $by);
        }

        $invoice->load(['lines', 'payments', 'ornamentLines']);
        $journal = (new LedgerService)->post(self::journalFor($invoice, $party), $by->id);
        $invoice->journal_id = (int) $journal->id;
        $invoice->save();
        if ($oldGold) {
            \App\Support\OldGold\OldGoldService::attachInvoiceJournal($invoice, $by);
        }

        if (self::$afterJournal) {
            (self::$afterJournal)($invoice);
        }

        Activity::log('sales.invoice.issue', "চালান ইস্যু: {$invoice->number}", $invoice, [
            'number' => $invoice->number, 'branch_id' => $shop->id, 'party_id' => $party?->id, 'lines' => count($quote['lines']),
            'grand_total' => $invoice->grand_total, 'paid_total' => $invoice->paid_total, 'due_total' => $invoice->due_total,
            'discount_total' => $invoice->discount_total, 'manual_rate' => $manual, 'journal_id' => $invoice->journal_id,
        ] + (isset($quote['ornament_lines']) ? ['ornament_lines' => count($quote['ornament_lines'])] : []), sensitive: true);

        return $invoice;
    }

    /** The one journal of an invoice (money + fine gold), built only from the stored snapshot. */
    public static function journalFor(Invoice $invoice, ?Party $party): JournalDraft
    {
        $acc = fn (string $key) => Account::bySystemKey($key)->toRef();
        $customer = $party ? PartyRef::customer($party->id) : null;
        $date = new DateTimeImmutable($invoice->issue_date->format('Y-m-d').' 12:00:00', new DateTimeZone('Asia/Dhaka'));

        $draft = JournalDraft::on($date, "Invoice {$invoice->number}")
            ->withIdempotencyKey("invoice:{$invoice->id}:post")
            ->withSource('invoice', $invoice->id)
            ->withBranch($invoice->shop_id);

        foreach ($invoice->payments as $p) {
            $draft = $p->method === 'advance'
                ? $draft->debit($acc(T::CUSTOMER_ADVANCES), (string) $p->amount, $customer, 'advance')
                : $draft->debit($acc(self::METHOD_ACCOUNTS[$p->method]), (string) $p->amount, null, $p->method);
        }
        if (Decimal::of((string) $invoice->due_total)->isPositive()) {
            $draft = $draft->debit($acc(T::ACCOUNTS_RECEIVABLE), (string) $invoice->due_total, $customer);
        }

        $sales = Decimal::zero();
        $making = Decimal::zero();
        $cost = Decimal::zero();
        foreach ($invoice->lines as $l) {
            $sales = $sales->add((string) $l->gold_value)->add((string) $l->wastage_value_amount)->add((string) $l->stone_charge);
            $making = $making->add((string) $l->making_charge);
            if ($l->cost_price !== null) {
                $cost = $cost->add((string) $l->cost_price);
            }
        }
        $draft = self::creditIf($draft, $acc(T::SALES_GOLD_JEWELLERY), $sales);
        $draft = self::creditIf($draft, $acc(T::MAKING_CHARGE_INCOME), $making);
        // ornaments (docs/jewellery/15_ORNAMENTS.md): nothing is added for a gold-only invoice, so its journal is unchanged
        $ornSales = Decimal::zero();
        $ornCost = Decimal::zero();
        foreach ($invoice->ornamentLines as $o) {
            $ornSales = $ornSales->add((string) $o->subtotal);
            $ornCost = $ornCost->add((string) $o->cost_total);
        }
        $draft = self::creditIf($draft, $acc(T::SALES_ORNAMENTS), $ornSales);
        $discount = Decimal::of((string) $invoice->discount_total);
        if ($discount->isPositive()) {
            $draft = $draft->debit($acc(T::DISCOUNTS_GIVEN), $discount->toScale(2));
        }
        $draft = self::creditIf($draft, $acc(T::VAT_PAYABLE), Decimal::of((string) $invoice->tax_total));
        $round = Decimal::of((string) $invoice->round_off);
        if ($round->isPositive()) {
            $draft = $draft->credit($acc(T::ROUNDING), $round->toScale(2));
        } elseif ($round->isNegative()) {
            $draft = $draft->debit($acc(T::ROUNDING), $round->abs()->toScale(2));
        }
        if ($cost->isPositive()) {
            $draft = $draft->debit($acc(T::COST_OF_GOODS_SOLD), $cost->toScale(2))->credit($acc(T::INVENTORY_VALUATION), $cost->toScale(2));
        }
        if ($ornCost->isPositive()) {
            $draft = $draft->debit($acc(T::COST_OF_GOODS_SOLD), $ornCost->toScale(2), null, 'ornaments')->credit($acc(T::ORNAMENT_INVENTORY), $ornCost->toScale(2));
        }

        foreach ($invoice->lines as $l) {
            $draft = $draft
                ->goldOut($acc(T::FINISHED_JEWELLERY_GOLD), $l->purity_code, (string) $l->net_weight, (string) $l->fine_weight, null, $l->tag_no)
                ->goldIn($acc(T::GOLD_SOLD), $l->purity_code, (string) $l->net_weight, (string) $l->fine_weight, null, $l->tag_no);
        }

        return \App\Support\OldGold\OldGoldService::addExchangeTo($draft, $invoice);
    }

    /**
     * One ornament line, priced by the server: unit price = the product's stored sale_price (or a manual `price`, which
     * issue() allows only with sales.discount); subtotal = unit × qty; discount ≤ subtotal; VAT = the shop's rate on
     * (subtotal − discount) whatever the VAT base setting says (an ornament has no gold value: its whole price is taxable);
     * line total = subtotal − discount + VAT. The quantity must be in stock at the acting branch (re-checked under lock).
     */
    private static function quoteOrnament(mixed $row, int $i, Shop $shop, $taxPolicy, RoundingPolicy $lineRounding, array &$seen): array
    {
        $id = is_array($row) ? filter_var($row['product_id'] ?? null, FILTER_VALIDATE_INT) : false;
        if (! $id || $id < 1) {
            self::fail("ornaments.{$i}", 'ornament_missing');
        }
        if (isset($seen[$id])) {
            self::fail("ornaments.{$i}", 'ornament_twice');
        }
        $seen[$id] = true;
        $qtyRaw = $row['quantity'] ?? null;
        $qty = (is_int($qtyRaw) || (is_string($qtyRaw) && preg_match('/^\d{1,7}$/', trim($qtyRaw)))) ? (int) $qtyRaw : 0;
        if ($qty < 1 || $qty > OrnamentService::MAX_QTY) {
            self::fail("ornaments.{$i}.quantity", 'quantity_invalid');
        }
        $p = OrnamentProduct::withoutGlobalScopes()->where('business_id', $shop->businessRootId())->whereKey($id)->first();
        if (! $p || ! $p->is_active) {
            self::fail("ornaments.{$i}", 'ornament_missing');
        }
        $available = OrnamentService::quantityAt($p->id, $shop->id);
        if ($qty > $available) {
            self::fail("ornaments.{$i}.quantity", 'ornament_not_enough', ['code' => $p->code, 'available' => (string) $available]);
        }
        $manual = self::optionalMoney($row['price'] ?? null, "ornaments.{$i}.price");
        if ($manual !== null && ! Decimal::of($manual)->isPositive()) {
            self::fail("ornaments.{$i}.price", 'rate_invalid');
        }
        $unit = Decimal::of($manual ?? (string) $p->sale_price);
        $subtotal = $unit->mul($qty);
        $discount = Decimal::of(self::optionalMoney($row['discount'] ?? null, "ornaments.{$i}.discount") ?? '0');
        if ($discount->gt($subtotal)) {
            self::fail("ornaments.{$i}.discount", 'discount_too_big', ['tag' => $p->code]);
        }
        $taxable = $taxPolicy->isZeroRated() ? Decimal::zero() : $subtotal->sub($discount);
        $tax = $taxPolicy->isZeroRated() ? Decimal::zero() : $taxable->percent($taxPolicy->ratePercent, 2, $lineRounding->moneyMode);

        return [
            'product_id' => $p->id, 'code' => $p->code, 'name' => $p->name_bn ?: ($p->name_en ?: $p->code), 'category' => $p->category,
            'quantity' => $qty, 'unit_price' => $unit->toScale(2), 'price_source' => $manual === null ? 'stored' : 'manual',
            'subtotal' => $subtotal->toScale(2), 'line_discount' => $discount->toScale(2), 'taxable' => $taxable->toScale(2),
            'tax' => $tax->toScale(2), 'line_total' => $subtotal->sub($discount)->add($tax)->toScale(2),
        ];
    }

    // ================================================================== cancel

    public static function cancel(Invoice $invoice, string $reason, User $by): Invoice
    {
        $shop = self::shop();
        $reason = trim($reason);
        if (! $by->hasPermission('sales.cancel')) {
            self::fail('reason', 'forbidden_cancel');
        }
        if ($reason === '' || mb_strlen($reason) > 500) {
            self::fail('reason', 'reason_required');
        }

        self::$writing++;
        try {
            return DB::transaction(function () use ($invoice, $reason, $by, $shop) {
                $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->first() ?? self::fail('invoice', 'not_found');
                if ($locked->isCancelled()) {
                    self::fail('invoice', 'already_cancelled');
                }
                if ((int) $locked->shop_id !== (int) $shop->id) {
                    self::fail('invoice', 'wrong_branch');
                }

                $reversal = (new LedgerService)->reverse((int) $locked->journal_id, new DateTimeImmutable('now', new DateTimeZone('Asia/Dhaka')), "Cancel invoice {$locked->number}: {$reason}", $by->id);
                foreach ($locked->lines as $line) {
                    StockService::markReturned(Item::withoutGlobalScopes()->findOrFail($line->item_id), 'invoice', (string) $locked->id, $by->id);
                }
                foreach ($locked->ornamentLines as $oline) {
                    OrnamentService::restore($oline, $locked, $by->id);
                }

                \App\Support\OldGold\OldGoldService::cancelWithInvoice($locked, (int) $reversal->id, $reason, $by);
                $locked->forceFill([
                    'status' => Invoice::CANCELLED, 'cancel_journal_id' => (int) $reversal->id, 'cancelled_at' => now(),
                    'cancelled_by' => $by->id, 'cancel_reason' => $reason,
                ])->save();

                Activity::log('sales.invoice.cancel', "চালান বাতিল: {$locked->number}", $locked, [
                    'number' => $locked->number, 'reason' => $reason, 'grand_total' => $locked->grand_total,
                    'journal_id' => $locked->journal_id, 'cancel_journal_id' => $locked->cancel_journal_id,
                ], sensitive: true);

                return $locked;
            });
        } finally {
            self::$writing--;
        }
    }

    // ================================================================== helpers

    /** Gapless per-branch sequence: the counter row is locked FOR UPDATE inside the issuing transaction. */
    private static function nextNumber(Shop $shop, int $root): string
    {
        $key = ['business_id' => $root, 'branch_id' => $shop->id, 'type' => 'invoice', 'series' => ''];
        DB::table('document_counters')->insertOrIgnore($key + ['last_number' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $last = (int) DB::table('document_counters')->where($key)->lockForUpdate()->value('last_number');
        $next = $last + 1;
        DB::table('document_counters')->where($key)->update(['last_number' => $next, 'updated_at' => now()]);

        return self::prefix($shop).'-'.$shop->id.'-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    public static function prefix(Shop $shop): string
    {
        $p = strtoupper(trim((string) $shop->setting(self::NUMBER_PREFIX_SETTING, self::DEFAULT_PREFIX)));
        $p = preg_replace('/[^A-Z0-9]/', '', $p) ?: self::DEFAULT_PREFIX;

        return mb_substr($p, 0, 12);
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
            if (! in_array($method, InvoicePayment::METHODS, true)) {
                self::fail("payments.{$i}.method", 'method_invalid');
            }
            $amount = self::optionalMoney($p['amount'] ?? null, "payments.{$i}.amount");
            if ($amount === null || Decimal::of($amount)->isZero()) {
                continue; // an empty row on the screen is not a payment
            }
            $ref = trim((string) ($p['reference'] ?? ''));
            $out[] = ['method' => $method, 'amount' => Decimal::of($amount)->toScale(2), 'reference' => $ref === '' ? null : mb_substr($ref, 0, 120)];
        }

        return $out;
    }

    private static function optionalMoney(mixed $v, string $field): ?string
    {
        if ($v === null || (is_string($v) && trim($v) === '')) {
            return null;
        }
        if (! is_string($v) && ! is_int($v)) {
            self::fail($field, 'money_invalid');   // floats are refused: money is an exact string
        }
        $s = trim((string) $v);
        if (! preg_match(self::MONEY, $s)) {
            self::fail($field, 'money_invalid');
        }

        return $s;
    }

    private static function creditIf(JournalDraft $d, $account, Decimal $amount): JournalDraft
    {
        return $amount->isPositive() ? $d->credit($account, $amount->toScale(2)) : $d;
    }

    private static function taxPolicy(Shop $shop)
    {
        try {
            return ShopPricing::taxPolicy($shop);
        } catch (ShopPricingException $e) {
            throw ValidationException::withMessages(['items' => $e->getMessage()]);
        }
    }

    private static function byUuid(int $root, string $uuid): ?Invoice
    {
        return Invoice::where('business_id', $root)->where('client_uuid', $uuid)->first();
    }

    private static function shop(): Shop
    {
        return Tenancy::shop() ?? throw new LogicException('Selling needs a tenant (no shop resolved).');
    }

    private static function fail(string $field, string $key, array $params = []): never
    {
        throw ValidationException::withMessages([$field => __('sales.err.'.$key, $params)]);
    }
}
