<?php

namespace App\Support\Ornaments;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\InvoiceOrnamentLine;
use App\Models\OrnamentMovement;
use App\Models\OrnamentProduct;
use App\Models\OrnamentStock;
use App\Models\Party;
use App\Models\Shop;
use App\Models\User;
use App\Support\Accounting\AccountRef;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\PartyRef;
use App\Support\Activity;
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
 * The ONLY writer of ornaments (imitation / fashion / jorowa jewellery sold by the piece). docs/jewellery/15_ORNAMENTS.md
 *
 * Catalogue: createProduct / updateProduct (inventory.manage). Stock per branch: receive (inventory.manage), adjust with a
 * reason (inventory.adjust), transfer to another branch of the same business, immediate (inventory.transfer). Selling and
 * cancelling go through InvoiceService, which calls sell() / restore() inside its own transaction.
 *
 * Every stock change: one DB transaction, the stock row locked FOR UPDATE, quantity never below zero (also a CHECK), one
 * append-only movement, one audit row, and — when money moves — one balanced journal. Valuation is MOVING AVERAGE kept
 * exactly: each stock row carries `value` (the cost of exactly its pieces); taking n of q pieces takes value × n / q
 * rounded to paisa, and the last piece takes whatever value is left. So Σ value = the ORNAMENT_INVENTORY balance, always.
 *
 * Client submits carry a client_uuid (stored as the movement reference): a repeat returns without doing anything twice.
 */
final class OrnamentService
{
    public const FEATURE = 'ornaments';

    public const SOURCES = ['opening', 'purchase'];

    public const PAID_WITH = ['cash' => T::CASH_IN_HAND, 'bank' => T::BANK, 'bkash' => T::BKASH, 'nagad' => T::NAGAD, 'credit' => T::ACCOUNTS_PAYABLE];

    public const MAX_QTY = 1000000;

    private static int $writing = 0;

    public static function writing(): bool
    {
        return self::$writing > 0;
    }

    public static function enabled(?Shop $shop = null): bool
    {
        $shop ??= Tenancy::shop();

        return $shop !== null && $shop->hasFeature(self::FEATURE);
    }

    // =================================================================== catalogue

    /** @param array<string,mixed> $a code?, barcode?, name_bn, name_en?, category?, cost_price?, sale_price, low_stock_level?, is_active? */
    public static function createProduct(array $a, User $by): OrnamentProduct
    {
        $shop = self::guard($by, 'inventory.manage');
        $root = $shop->businessRootId();
        $fields = self::productFields($a, true);

        try {
            return self::atomic(function () use ($fields, $root, $by) {
                $fields['code'] ??= self::freshCode($root);
                $fields['barcode'] ??= $fields['code'];
                self::assertFree('code', $fields['code'], $root);
                self::assertFree('barcode', $fields['barcode'], $root);
                $p = OrnamentProduct::create($fields + ['business_id' => $root, 'created_by' => $by->id, 'is_active' => $fields['is_active'] ?? true]);
                Activity::log('ornaments.product.create', "অর্নামেন্ট যোগ: {$p->code}", $p, ['code' => $p->code, 'name' => $p->name_bn, 'sale_price' => $p->sale_price]);

                return $p;
            });
        } catch (UniqueConstraintViolationException) {
            self::fail('code', 'duplicate');
        }
    }

    public static function updateProduct(OrnamentProduct $product, array $a, User $by): OrnamentProduct
    {
        $shop = self::guard($by, 'inventory.manage');
        $fields = self::productFields($a, false);

        return self::atomic(function () use ($product, $fields, $shop) {
            $p = OrnamentProduct::where('business_id', $shop->businessRootId())->whereKey($product->id)->lockForUpdate()->first() ?? self::fail('product', 'not_found');
            unset($fields['code']);   // the code is the product's identity on old invoices; it never changes
            if (isset($fields['barcode']) && $fields['barcode'] !== $p->barcode) {
                self::assertFree('barcode', $fields['barcode'], $p->business_id, $p->id);
            }
            $changes = [];
            foreach ($fields as $k => $v) {
                $old = $p->getAttribute($k);
                $same = in_array($k, ['cost_price', 'sale_price'], true) ? Decimal::of((string) $old)->eq((string) $v) : (string) $old === (string) $v;
                if (! $same) {
                    $changes[$k] = ['from' => $k === 'cost_price' ? null : $old, 'to' => $k === 'cost_price' ? null : $v];
                }
            }
            if ($changes === []) {
                return $p;
            }
            $p->update(array_intersect_key($fields, $changes));
            Activity::log('ornaments.product.update', "অর্নামেন্ট সম্পাদনা: {$p->code}", $p, ['code' => $p->code, 'fields' => array_keys($changes), 'changes' => $changes]);

            return $p;
        });
    }

    // =================================================================== stock

    /**
     * Pieces arrive at the acting branch. Journal (money only): Dr ORNAMENT_INVENTORY qty × unit_cost /
     * Cr OPENING_BALANCE_EQUITY (opening) or the paid_with account (purchase; credit = ACCOUNTS_PAYABLE[supplier]).
     *
     * @param  array{client_uuid: string, quantity: mixed, unit_cost?: mixed, source: string, paid_with?: ?string, supplier_party_id?: mixed, note?: ?string}  $a
     */
    public static function receive(OrnamentProduct $product, array $a, User $by): OrnamentMovement
    {
        $shop = self::guard($by, 'inventory.manage');
        $uuid = self::uuid($a['client_uuid'] ?? null);
        if ($done = self::byUuid($shop, $uuid)) {
            return $done;
        }
        $qty = self::qty($a['quantity'] ?? null, 'quantity', false);
        $unit = self::money($a['unit_cost'] ?? $product->getAttribute('cost_price') ?? '0', 'unit_cost');
        $source = (string) ($a['source'] ?? '');
        if (! in_array($source, self::SOURCES, true)) {
            self::fail('source', 'source_invalid');
        }
        $party = isset($a['supplier_party_id']) && $a['supplier_party_id'] !== '' && $a['supplier_party_id'] !== null ? (int) $a['supplier_party_id'] : null;
        if ($party !== null && ! Party::suppliers()->whereKey($party)->exists()) {
            self::fail('supplier_party_id', 'supplier_invalid');
        }
        $total = Decimal::of($unit)->mul($qty);
        $paidWith = isset($a['paid_with']) && $a['paid_with'] !== '' ? (string) $a['paid_with'] : null;
        if ($source === 'purchase' && $total->isPositive()) {
            if ($paidWith === null || ! isset(self::PAID_WITH[$paidWith])) {
                self::fail('paid_with', 'paid_with_invalid');
            }
            if ($paidWith === 'credit' && $party === null) {
                self::fail('supplier_party_id', 'supplier_required');
            }
        } elseif ($paidWith !== null) {
            self::fail('paid_with', 'paid_with_invalid');
        }

        return self::onceFor($shop, $uuid, function () use ($product, $shop, $by, $uuid, $qty, $unit, $total, $source, $paidWith, $party, $a) {
            $p = self::product($product->id, $shop);
            if (! $p->is_active) {
                self::fail('product', 'inactive');
            }
            $row = self::lockStock($p, $shop->id);
            $row->quantity += $qty;
            $row->value = Decimal::of((string) $row->value)->add($total)->toScale(2);
            $row->save();
            if (Decimal::of($unit)->isPositive()) {
                $p->update(['cost_price' => $unit]);   // the catalogue shows the latest purchase cost
            }

            $journalId = null;
            if ($total->isPositive()) {
                $amount = $total->toScale(2);
                $d = self::draft("ornament:receive:{$uuid}", "Ornament receive ({$source}) {$p->code} × {$qty}", $p, $shop->id)
                    ->debit(self::acc(T::ORNAMENT_INVENTORY), $amount, null, $p->code);
                $d = $source === 'opening'
                    ? $d->credit(self::acc(T::OPENING_BALANCE_EQUITY), $amount, null, $p->code)
                    : $d->credit(self::acc(self::PAID_WITH[$paidWith]), $amount, $paidWith === 'credit' ? PartyRef::supplier($party) : null, $p->code);
                $journalId = self::post($d, $by);
            }
            $m = self::move($p, $shop->id, 'received', $qty, $row->quantity, $unit, $total->toScale(2), $by, [
                'source' => $source, 'paid_with' => $paidWith, 'supplier_party_id' => $party, 'journal_id' => $journalId,
                'reason' => self::text($a['note'] ?? null, 500), 'reference_type' => 'client', 'reference_id' => $uuid,
            ]);
            Activity::log('ornaments.stock.receive', "অর্নামেন্ট মজুদ যোগ: {$p->code} × {$qty}", $p, [
                'code' => $p->code, 'quantity' => $qty, 'branch_id' => $shop->id, 'source' => $source, 'paid_with' => $paidWith, 'journal_id' => $m->journal_id,
            ], sensitive: true);

            return $m;
        });
    }

    /**
     * Count correction at the acting branch, with a reason (inventory.adjust). A shortage takes cost out at the moving
     * average: Dr OTHER_EXPENSE / Cr ORNAMENT_INVENTORY. A surplus is valued at the product's catalogue cost:
     * Dr ORNAMENT_INVENTORY / Cr OTHER_INCOME. Zero cost = no journal.
     *
     * @param  array{client_uuid: string, quantity_delta: mixed, reason: string}  $a
     */
    public static function adjust(OrnamentProduct $product, array $a, User $by): OrnamentMovement
    {
        $shop = self::guard($by, 'inventory.adjust');
        $uuid = self::uuid($a['client_uuid'] ?? null);
        if ($done = self::byUuid($shop, $uuid)) {
            return $done;
        }
        $delta = self::qty($a['quantity_delta'] ?? null, 'quantity_delta', true);
        $reason = trim((string) ($a['reason'] ?? ''));
        if ($reason === '' || mb_strlen($reason) > 500) {
            self::fail('reason', 'reason_required');
        }

        return self::onceFor($shop, $uuid, function () use ($product, $shop, $by, $uuid, $delta, $reason) {
            $p = self::product($product->id, $shop);
            $row = self::lockStock($p, $shop->id);
            if ($delta < 0) {
                $n = -$delta;
                if ($n > $row->quantity) {
                    self::fail('quantity_delta', 'not_enough', ['available' => (string) $row->quantity]);
                }
                $cost = self::costOut($row, $n);
                $row->quantity -= $n;
                $row->value = Decimal::of((string) $row->value)->sub($cost)->toScale(2);
                $valueDelta = $cost->neg();
            } else {
                $cost = Decimal::of((string) $p->getAttribute('cost_price'))->mul($delta);
                $row->quantity += $delta;
                $row->value = Decimal::of((string) $row->value)->add($cost)->toScale(2);
                $valueDelta = $cost;
            }
            $row->save();
            $unit = $valueDelta->abs()->div(abs($delta), 2)->toScale(2);
            $journalId = null;
            if (! $valueDelta->isZero()) {
                $amount = $valueDelta->abs()->toScale(2);
                $d = self::draft("ornament:adjust:{$uuid}", "Ornament adjustment {$p->code} ({$delta}): {$reason}", $p, $shop->id);
                $d = $delta < 0
                    ? $d->debit(self::acc(T::OTHER_EXPENSE), $amount, null, $p->code)->credit(self::acc(T::ORNAMENT_INVENTORY), $amount, null, $p->code)
                    : $d->debit(self::acc(T::ORNAMENT_INVENTORY), $amount, null, $p->code)->credit(self::acc(T::OTHER_INCOME), $amount, null, $p->code);
                $journalId = self::post($d, $by);
            }
            $m = self::move($p, $shop->id, 'adjustment', $delta, $row->quantity, $unit, $valueDelta->toScale(2), $by, [
                'reason' => $reason, 'reference_type' => 'client', 'reference_id' => $uuid, 'journal_id' => $journalId,
            ]);
            Activity::log('ornaments.stock.adjust', "অর্নামেন্ট মজুদ সংশোধন: {$p->code} ({$delta})", $p, [
                'code' => $p->code, 'quantity_delta' => $delta, 'branch_id' => $shop->id, 'reason' => $reason, 'journal_id' => $m->journal_id,
            ], sensitive: true);

            return $m;
        });
    }

    /**
     * Immediate transfer of pieces from the acting branch to another branch of the same business (inventory.transfer).
     * The cost moves with the pieces (moving average). No journal: ORNAMENT_INVENTORY is one business-wide account and its
     * balance does not change; each branch's stock value is in ornament_stocks.
     */
    public static function transfer(OrnamentProduct $product, int $toShopId, mixed $quantity, string $clientUuid, User $by, ?string $note = null): OrnamentMovement
    {
        $shop = self::guard($by, 'inventory.transfer');
        $uuid = self::uuid($clientUuid);
        if ($done = self::byUuid($shop, $uuid)) {
            return $done;
        }
        $qty = self::qty($quantity, 'quantity', false);
        $to = Shop::withoutGlobalScopes()->find($toShopId);
        if (! $to || $to->id === $shop->id || $to->businessRootId() !== $shop->businessRootId()) {
            self::fail('to_shop_id', 'branch_invalid');
        }

        return self::onceFor($shop, $uuid, function () use ($product, $shop, $to, $by, $uuid, $qty, $note) {
            $p = self::product($product->id, $shop);
            // lock both rows in a fixed order so two opposite transfers cannot deadlock
            $ids = [$shop->id, $to->id];
            sort($ids);
            $rows = [];
            foreach ($ids as $id) {
                $rows[$id] = self::lockStock($p, $id);
            }
            $from = $rows[$shop->id];
            $dest = $rows[$to->id];
            if ($qty > $from->quantity) {
                self::fail('quantity', 'not_enough', ['available' => (string) $from->quantity]);
            }
            $cost = self::costOut($from, $qty);
            $from->quantity -= $qty;
            $from->value = Decimal::of((string) $from->value)->sub($cost)->toScale(2);
            $from->save();
            $dest->quantity += $qty;
            $dest->value = Decimal::of((string) $dest->value)->add($cost)->toScale(2);
            $dest->save();
            $unit = $cost->div($qty, 2)->toScale(2);
            $reason = self::text($note, 500);
            $out = self::move($p, $shop->id, 'transfer_out', -$qty, $from->quantity, $unit, $cost->neg()->toScale(2), $by, [
                'reason' => $reason, 'reference_type' => 'client', 'reference_id' => $uuid, 'counterpart_shop_id' => $to->id,
            ]);
            self::move($p, $to->id, 'transfer_in', $qty, $dest->quantity, $unit, $cost->toScale(2), $by, [
                'reason' => $reason, 'reference_type' => 'client', 'reference_id' => $uuid, 'counterpart_shop_id' => $shop->id,
            ]);
            Activity::log('ornaments.stock.transfer', "অর্নামেন্ট স্থানান্তর: {$p->code} × {$qty}", $p, [
                'code' => $p->code, 'quantity' => $qty, 'from_branch_id' => $shop->id, 'to_branch_id' => $to->id,
            ], sensitive: true);

            return $out;
        });
    }

    // =================================================================== POS API (inside InvoiceService's transaction)

    /**
     * Take $qty pieces out of the invoice's branch for this invoice. Returns the cost that left stock.
     *
     * @return array{unit_cost: string, cost_total: string}
     */
    public static function sell(int $productId, int $qty, Invoice $invoice, int $by): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('OrnamentService::sell() runs only inside the invoice transaction.');
        }
        self::$writing++;
        try {
            $p = OrnamentProduct::withoutGlobalScopes()->where('business_id', $invoice->business_id)->whereKey($productId)->firstOrFail();
            $row = self::lockStock($p, (int) $invoice->shop_id);
            if ($qty < 1 || $qty > $row->quantity) {
                throw ValidationException::withMessages(['ornaments' => __('ornaments.err.not_enough_named', ['code' => $p->code, 'available' => (string) $row->quantity])]);
            }
            $cost = self::costOut($row, $qty);
            $row->quantity -= $qty;
            $row->value = Decimal::of((string) $row->value)->sub($cost)->toScale(2);
            $row->save();
            $unit = $cost->div($qty, 2)->toScale(2);
            self::moveRaw($p, (int) $invoice->shop_id, 'sold', -$qty, $row->quantity, $unit, $cost->neg()->toScale(2), $by, [
                'reference_type' => 'invoice', 'reference_id' => (string) $invoice->id,
            ]);

            return ['unit_cost' => $unit, 'cost_total' => $cost->toScale(2)];
        } finally {
            self::$writing--;
        }
    }

    /** Cancellation: the pieces of one invoice ornament line go back to the invoice's branch at the cost they left with. */
    public static function restore(InvoiceOrnamentLine $line, Invoice $invoice, int $by): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('OrnamentService::restore() runs only inside the cancel transaction.');
        }
        self::$writing++;
        try {
            $p = OrnamentProduct::withoutGlobalScopes()->where('business_id', $invoice->business_id)->whereKey($line->product_id)->firstOrFail();
            $row = self::lockStock($p, (int) $invoice->shop_id);
            $row->quantity += (int) $line->quantity;
            $row->value = Decimal::of((string) $row->value)->add((string) $line->cost_total)->toScale(2);
            $row->save();
            self::moveRaw($p, (int) $invoice->shop_id, 'returned', (int) $line->quantity, $row->quantity, (string) $line->unit_cost, Decimal::of((string) $line->cost_total)->toScale(2), $by, [
                'reference_type' => 'invoice', 'reference_id' => $invoice->id.':'.$line->id,
            ]);
        } finally {
            self::$writing--;
        }
    }

    /** Quantity in stock of one product at one branch (0 when it never had any). */
    public static function quantityAt(int $productId, int $shopId): int
    {
        return (int) OrnamentStock::withoutGlobalScopes()->where('product_id', $productId)->where('shop_id', $shopId)->value('quantity');
    }

    // =================================================================== internals

    private static function guard(User $by, string $perm): Shop
    {
        $shop = Tenancy::shop() ?? throw new LogicException('Ornaments need a tenant (no shop resolved).');
        if (! self::enabled($shop)) {
            self::fail('product', 'feature_off');
        }
        if (! $by->hasPermission($perm)) {
            self::fail('product', 'forbidden');
        }

        return $shop;
    }

    private static function atomic(callable $fn): mixed
    {
        self::$writing++;
        try {
            return DB::transaction($fn);
        } finally {
            self::$writing--;
        }
    }

    /** Run once per client_uuid: a concurrent duplicate that loses the unique race returns the winner's movement. */
    private static function onceFor(Shop $shop, string $uuid, callable $fn): OrnamentMovement
    {
        try {
            return self::atomic($fn);
        } catch (UniqueConstraintViolationException $e) {
            return self::byUuid($shop, $uuid) ?? throw $e;
        }
    }

    private static function byUuid(Shop $shop, string $uuid): ?OrnamentMovement
    {
        return OrnamentMovement::withoutGlobalScopes()->where('business_id', $shop->businessRootId())->where('reference_type', 'client')
            ->where('reference_id', $uuid)->where('shop_id', $shop->id)->orderBy('id')->first();
    }

    private static function product(int $id, Shop $shop): OrnamentProduct
    {
        return OrnamentProduct::withoutGlobalScopes()->where('business_id', $shop->businessRootId())->whereKey($id)->first() ?? self::fail('product', 'not_found');
    }

    /** The (product, branch) stock row, created empty if missing, locked FOR UPDATE. */
    private static function lockStock(OrnamentProduct $p, int $shopId): OrnamentStock
    {
        DB::table('ornament_stocks')->insertOrIgnore([
            'business_id' => $p->business_id, 'shop_id' => $shopId, 'product_id' => $p->id, 'quantity' => 0, 'value' => '0.00',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return OrnamentStock::withoutGlobalScopes()->where('product_id', $p->id)->where('shop_id', $shopId)->lockForUpdate()->firstOrFail();
    }

    /** Moving-average cost of $n of the row's pieces: the last piece takes all that is left (Σ value stays exact). */
    private static function costOut(OrnamentStock $row, int $n): Decimal
    {
        $value = Decimal::of((string) $row->value);
        if ($n >= $row->quantity) {
            return $value;
        }

        return $value->mul($n)->div($row->quantity, 2);
    }

    private static function move(OrnamentProduct $p, int $shopId, string $type, int $delta, int $after, ?string $unit, string $valueDelta, User $by, array $extra): OrnamentMovement
    {
        return self::moveRaw($p, $shopId, $type, $delta, $after, $unit, $valueDelta, $by->id, $extra);
    }

    private static function moveRaw(OrnamentProduct $p, int $shopId, string $type, int $delta, int $after, ?string $unit, string $valueDelta, int $by, array $extra): OrnamentMovement
    {
        return OrnamentMovement::create($extra + [
            'business_id' => $p->business_id, 'shop_id' => $shopId, 'product_id' => $p->id, 'type' => $type, 'qty_delta' => $delta,
            'qty_after' => $after, 'unit_cost' => $unit, 'value_delta' => $valueDelta, 'created_by' => $by,
        ]);
    }

    private static function draft(string $key, string $memo, OrnamentProduct $p, int $branchId): JournalDraft
    {
        return JournalDraft::on(new DateTimeImmutable(now('Asia/Dhaka')->format('Y-m-d').' 12:00:00', new DateTimeZone('Asia/Dhaka')), mb_substr($memo, 0, 250))
            ->withIdempotencyKey($key)->withSource('ornament_product', $p->id)->withBranch($branchId);
    }

    /** Post the journal BEFORE the movement row, so the append-only movement is written once with its journal id. */
    private static function post(JournalDraft $d, User $by): int
    {
        return (int) (new LedgerService)->post($d, $by->id)->id;
    }

    private static function acc(string $key): AccountRef
    {
        return Account::bySystemKey($key)->toRef();
    }

    /** @return array<string,mixed> */
    private static function productFields(array $a, bool $creating): array
    {
        $out = [];
        if ($creating || array_key_exists('name_bn', $a)) {
            $name = self::text($a['name_bn'] ?? null, 255);
            if ($name === null) {
                self::fail('name_bn', 'name_required');
            }
            $out['name_bn'] = $name;
        }
        foreach (['name_en' => 255, 'category' => 60] as $k => $max) {
            if (array_key_exists($k, $a)) {
                $out[$k] = self::text($a[$k], $max);
            }
        }
        foreach (['code' => 40, 'barcode' => 64] as $k => $max) {
            if (array_key_exists($k, $a) && trim((string) $a[$k]) !== '') {
                $s = trim((string) $a[$k]);
                if (! preg_match('/^[\x21-\x7E]+$/', $s) || strlen($s) > $max) {
                    self::fail($k, 'code_invalid');
                }
                $out[$k] = $s;
            }
        }
        if ($creating || array_key_exists('sale_price', $a)) {
            $out['sale_price'] = self::money($a['sale_price'] ?? null, 'sale_price', true);
        }
        if ($creating || array_key_exists('cost_price', $a)) {
            $out['cost_price'] = self::money($a['cost_price'] ?? '0', 'cost_price');
        }
        if (array_key_exists('low_stock_level', $a)) {
            $v = $a['low_stock_level'];
            $out['low_stock_level'] = ($v === null || $v === '') ? 0 : self::qty($v, 'low_stock_level', false, true);
        }
        if (array_key_exists('is_active', $a)) {
            $out['is_active'] = filter_var($a['is_active'], FILTER_VALIDATE_BOOL);
        }

        return $out;
    }

    private static function money(mixed $raw, string $field, bool $required = false): string
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            if ($required) {
                self::fail($field, 'money_invalid');
            }
            $raw = '0';
        }
        if (! is_string($raw) && ! is_int($raw)) {
            self::fail($field, 'money_invalid');   // floats are refused: money is an exact string
        }
        $s = trim((string) $raw);
        if (! preg_match('/^\d{1,12}(\.\d{1,2})?$/', $s)) {
            self::fail($field, 'money_invalid');
        }

        return Decimal::of($s)->toScale(2);
    }

    private static function qty(mixed $raw, string $field, bool $signed, bool $allowZero = false): int
    {
        $s = is_int($raw) ? (string) $raw : (is_string($raw) ? trim($raw) : '');
        if (! preg_match($signed ? '/^-?\d{1,7}$/' : '/^\d{1,7}$/', $s)) {
            self::fail($field, 'qty_invalid');
        }
        $n = (int) $s;
        if ((! $allowZero && $n === 0) || abs($n) > self::MAX_QTY) {
            self::fail($field, 'qty_invalid');
        }

        return $n;
    }

    private static function uuid(mixed $raw): string
    {
        $u = trim((string) ($raw ?? ''));
        if ($u === '' || mb_strlen($u) > 64 || ! preg_match('/^[A-Za-z0-9-]+$/', $u)) {
            self::fail('client_uuid', 'uuid_invalid');
        }

        return $u;
    }

    private static function text(mixed $v, int $max): ?string
    {
        $s = trim((string) ($v ?? ''));

        return $s === '' ? null : mb_substr($s, 0, $max);
    }

    private static function assertFree(string $field, string $value, int $root, ?int $except = null): void
    {
        $q = OrnamentProduct::withoutGlobalScopes()->where('business_id', $root)->where($field, $value);
        if ($except) {
            $q->where('id', '!=', $except);
        }
        if ($q->exists()) {
            self::fail($field, 'duplicate');
        }
    }

    private static function freshCode(int $root): string
    {
        $n = (int) OrnamentProduct::withoutGlobalScopes()->where('business_id', $root)->count() + 1;
        for ($i = 0; $i < 1000; $i++, $n++) {
            $code = 'ORN-'.str_pad((string) $n, 5, '0', STR_PAD_LEFT);
            if (! OrnamentProduct::withoutGlobalScopes()->where('business_id', $root)->where(fn ($w) => $w->where('code', $code)->orWhere('barcode', $code))->exists()) {
                return $code;
            }
        }
        throw new LogicException('Could not find a free ornament code.');
    }

    private static function fail(string $field, string $key, array $params = []): never
    {
        throw ValidationException::withMessages([$field => __('ornaments.err.'.$key, $params)]);
    }
}
