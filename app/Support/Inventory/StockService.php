<?php

namespace App\Support\Inventory;

use App\Models\Account;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\Party;
use App\Support\Accounting\AccountRef;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\PartyRef;
use App\Support\Ledger\LedgerService;
use DateTimeImmutable;
use DateTimeZone;
use App\Models\Purity as PurityModel;
use App\Models\Scopes\TenantScope;
use App\Models\Shop;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use App\Support\Activity;
use App\Support\Gold\Pricing\MakingChargeType;
use App\Support\Gold\Pricing\WastageType;
use App\Support\Math\Decimal;
use App\Support\Tenancy;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;

/**
 * The ONLY writer of stock. Every method runs in one DB transaction, leaves a stock movement where stock changes, and
 * writes exactly one audit row (weight/status/cost-affecting ones as sensitive; the audit meta never carries a cost price).
 *
 * STATE MACHINE (status → status, by action)
 *   in_stock     → reserved (reserve) · sold (markSold) · transferring (requestTransfer) · written_off (writeOff)
 *   reserved     → in_stock (release) · sold (markSold)
 *   transferring → in_stock (acceptTransfer [at the destination], rejectTransfer, cancelTransfer)
 *   sold         → in_stock (markReturned)
 *   written_off  → (final)
 * Anything else is refused with a validation error.
 *
 * ADJUSTMENTS are maker–checker: the requester can never approve their own, except the OWNER when the setting
 * `inventory.require_adjust_approval` is switched off. Rejecting is open to anyone who may decide (so a requester can withdraw).
 * An item with a pending adjustment cannot be sold, transferred or written off until it is decided.
 *
 * markSold / markReturned are the POS module's API: applied once per (item, reference) — a repeat is a no-op.
 */
final class StockService
{
    private static int $writing = 0;

    /** True while StockService itself is writing — the Item model refuses direct changes otherwise. */
    public static function writing(): bool
    {
        return self::$writing > 0;
    }

    private const RECEIVE_KEYS = [
        'category_id', 'purity_id', 'gross_weight', 'stone_weight', 'name_bn', 'name_en', 'design_no', 'barcode', 'tag_no',
        'making_type', 'making_value', 'wastage_type', 'wastage_value', 'stone_charge', 'cost_price', 'supplier_party_id', 'notes',
        'source', 'paid_with',
    ];

    /** Where a received piece comes from (docs/jewellery/10_STOCK_LEDGER.md). 'karigar' only via receiveFromKarigar(). */
    public const SOURCES = ['opening', 'purchase'];

    /** paid_with for a purchase with a cost: money account, or 'credit' = owed to the supplier (ACCOUNTS_PAYABLE[supplier]). */
    public const PAID_WITH = ['cash' => T::CASH_IN_HAND, 'bank' => T::BANK, 'bkash' => T::BKASH, 'nagad' => T::NAGAD, 'credit' => T::ACCOUNTS_PAYABLE];

    private static bool $fromKarigar = false;

    /**
     * KarigarService only: the karigar receipt journal ALREADY moved the gold into FINISHED_JEWELLERY_GOLD (and the wage
     * into INVENTORY_VALUATION), so this receive posts no journal.
     *
     * @param  array<string,mixed>  $attrs
     */
    public static function receiveFromKarigar(array $attrs, int $by): Item
    {
        if (array_key_exists('source', $attrs) || array_key_exists('paid_with', $attrs) || array_key_exists('cost_price', $attrs)) {
            throw new InvalidArgumentException('receiveFromKarigar() sets the source itself and takes no cost.');
        }
        self::$fromKarigar = true;
        try {
            return self::receive($attrs + ['source' => 'karigar'], $by);
        } finally {
            self::$fromKarigar = false;
        }
    }

    private const UPDATE_KEYS = ['name_bn', 'name_en', 'design_no', 'category_id', 'barcode', 'making_type', 'making_value', 'wastage_type', 'wastage_value', 'stone_charge', 'notes'];

    // =================================================================== receive / update

    /** @param array<string,mixed> $attrs */
    public static function receive(array $attrs, ?int $by = null): Item
    {
        self::onlyKeys($attrs, self::RECEIVE_KEYS);
        $shop = self::shop();
        $root = $shop->businessRootId();
        $actor = self::actor($by);

        $category = ItemCategory::where('is_active', true)->find($attrs['category_id'] ?? 0)
            ?? self::fail('category_id', 'category_invalid');
        $purity = self::usablePurity($attrs['purity_id'] ?? 0, 'purity_id');
        $w = self::weights($attrs['gross_weight'] ?? null, $attrs['stone_weight'] ?? null, $purity);
        $pricing = self::pricingConfig($attrs);
        $stoneCharge = self::money($attrs['stone_charge'] ?? '0', 'stone_charge');
        $cost = self::nullableMoney($attrs['cost_price'] ?? null, 'cost_price');
        $tag = isset($attrs['tag_no']) && trim((string) $attrs['tag_no']) !== '' ? self::code($attrs['tag_no'], 'tag_no', 40) : null;
        $barcode = isset($attrs['barcode']) && trim((string) $attrs['barcode']) !== '' ? self::code($attrs['barcode'], 'barcode', 64) : null;
        $party = isset($attrs['supplier_party_id']) && $attrs['supplier_party_id'] !== '' ? (int) $attrs['supplier_party_id'] : null;

        // where the piece comes from decides the journal (checked after the item fields, so their errors come first)
        $source = (string) ($attrs['source'] ?? '');
        if ($source === 'karigar' ? ! self::$fromKarigar : ! in_array($source, self::SOURCES, true)) {
            self::fail('source', 'source_invalid');
        }
        if ($party !== null && ! Party::suppliers()->whereKey($party)->exists()) {
            self::fail('supplier_party_id', 'supplier_invalid');
        }
        $paidWith = isset($attrs['paid_with']) && $attrs['paid_with'] !== '' ? (string) $attrs['paid_with'] : null;
        if ($source === 'purchase' && $cost !== null) {
            if ($paidWith === null || ! isset(self::PAID_WITH[$paidWith])) {
                self::fail('paid_with', 'paid_with_invalid');
            }
            if ($paidWith === 'credit' && $party === null) {
                self::fail('supplier_party_id', 'supplier_required');
            }
        } elseif ($paidWith !== null) {
            self::fail('paid_with', 'paid_with_invalid');   // only a purchase with a cost is paid for
        }

        try {
            return self::atomic(function () use ($attrs, $shop, $root, $actor, $category, $purity, $w, $pricing, $stoneCharge, $cost, $tag, $barcode, $party, $source, $paidWith) {
                $tag ??= self::freshTag($root, InventorySettings::tagPrefix($shop));
                $barcode ??= $tag;
                self::assertFree('tag_no', $tag, $root);
                self::assertFree('barcode', $barcode, $root);

                $item = Item::create([
                    'shop_id' => $shop->id, 'business_id' => $root, 'tag_no' => $tag, 'barcode' => $barcode,
                    'category_id' => $category->id, 'purity_id' => $purity->id,
                    'name_bn' => self::text($attrs['name_bn'] ?? null, 255), 'name_en' => self::text($attrs['name_en'] ?? null, 255),
                    'design_no' => self::text($attrs['design_no'] ?? null, 60),
                    'gross_weight' => $w['gross'], 'stone_weight' => $w['stone'], 'net_weight' => $w['net'], 'fine_weight' => $w['fine'],
                    ...$pricing, 'stone_charge' => $stoneCharge, 'cost_price' => $cost, 'supplier_party_id' => $party,
                    'status' => Item::IN_STOCK, 'notes' => self::text($attrs['notes'] ?? null, 2000), 'created_by' => $actor,
                ]);

                self::move($item, 'received', null, self::snap($item), ['created_by' => $actor]);
                Activity::log('inventory.item.receive', "গহনা যোগ হয়েছে: {$item->tag_no}", $item, [
                    'tag_no' => $item->tag_no, 'category' => $category->code, 'purity' => $purity->code, 'branch_id' => $shop->id,
                    'gross_weight' => $w['gross'], 'net_weight' => $w['net'], 'fine_weight' => $w['fine'],
                ], sensitive: true);

                if ($source !== 'karigar') {
                    $code = $purity->code;
                    self::journal($item, "item:{$item->id}:receive", "Stock receive ({$source}) {$item->tag_no}", $item->shop_id, $actor,
                        function (JournalDraft $d) use ($item, $code, $source, $cost, $paidWith, $party) {
                            $d = $d->goldIn(self::acc(T::FINISHED_JEWELLERY_GOLD), $code, $item->net_weight, $item->fine_weight, null, $item->tag_no)
                                ->goldOut(self::acc($source === 'opening' ? T::GOLD_CAPITAL : T::GOLD_PURCHASED), $code, $item->net_weight, $item->fine_weight, null, $item->tag_no);
                            if ($cost !== null && Decimal::of($cost)->isPositive()) {
                                $d = $d->debit(self::acc(T::INVENTORY_VALUATION), $cost, null, $item->tag_no);
                                $d = $source === 'opening'
                                    ? $d->credit(self::acc(T::OPENING_BALANCE_EQUITY), $cost, null, $item->tag_no)
                                    : $d->credit(self::acc(self::PAID_WITH[$paidWith]), $cost, $paidWith === 'credit' ? PartyRef::supplier($party) : null, $item->tag_no);
                            }

                            return $d;
                        });
                }

                return $item;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['barcode' => __('inventory.err.duplicate')]);
        }
    }

    /**
     * Non-weight fields only. Weights, purity, cost, status, branch and tag number cannot be touched here.
     *
     * @param  array<string,mixed>  $attrs
     */
    public static function update(Item $item, array $attrs): Item
    {
        self::onlyKeys($attrs, self::UPDATE_KEYS);

        return self::atomic(function () use ($item, $attrs) {
            $locked = self::lock($item);
            if (! $locked->isEditable()) {
                self::fail('item', 'not_editable');
            }
            $root = $locked->business_id;
            $new = [];

            if (array_key_exists('category_id', $attrs)) {
                $new['category_id'] = (ItemCategory::where('is_active', true)->find($attrs['category_id']) ?? self::fail('category_id', 'category_invalid'))->id;
            }
            foreach (['name_bn' => 255, 'name_en' => 255, 'design_no' => 60, 'notes' => 2000] as $k => $max) {
                if (array_key_exists($k, $attrs)) {
                    $new[$k] = self::text($attrs[$k], $max);
                }
            }
            if (array_key_exists('barcode', $attrs)) {
                $new['barcode'] = self::code($attrs['barcode'], 'barcode', 64);
                if ($new['barcode'] !== $locked->barcode) {
                    self::assertFree('barcode', $new['barcode'], $root, $locked->id);
                }
            }
            if (array_key_exists('stone_charge', $attrs)) {
                $new['stone_charge'] = self::money($attrs['stone_charge'], 'stone_charge');
            }
            if (isset($attrs['making_type']) || isset($attrs['making_value']) || isset($attrs['wastage_type']) || isset($attrs['wastage_value'])) {
                $new += self::pricingConfig($attrs + [
                    'making_type' => $locked->making_type, 'making_value' => $locked->making_value,
                    'wastage_type' => $locked->wastage_type, 'wastage_value' => $locked->wastage_value,
                ]);
            }

            $changes = [];
            foreach ($new as $k => $v) {
                $old = $locked->getAttribute($k);
                if ((string) $old !== (string) $v && ! (is_numeric($old) && is_numeric($v) && Decimal::of((string) $old)->eq((string) $v))) {
                    $changes[$k] = $v;
                }
            }
            if ($changes === []) {
                return $locked;
            }

            $before = $locked->only(array_keys($changes));
            $locked->update($changes);
            $meta = ['tag_no' => $locked->tag_no, 'fields' => array_keys($changes)];
            foreach ($changes as $k => $v) {
                if ($k !== 'notes') {
                    $meta['changes'][$k] = ['from' => $before[$k], 'to' => $locked->getAttribute($k)];
                }
            }
            Activity::log('inventory.item.update', "গহনা সম্পাদনা: {$locked->tag_no}", $locked, $meta);

            return $locked;
        });
    }

    // =================================================================== adjustments (maker–checker)

    /**
     * @param  array{gross_weight?: mixed, stone_weight?: mixed, purity_id?: mixed, cost_price?: mixed}  $proposal  absent/null = unchanged
     */
    public static function requestAdjustment(Item $item, array $proposal, string $reason, ?int $by = null): StockAdjustment
    {
        self::onlyKeys($proposal, ['gross_weight', 'stone_weight', 'purity_id', 'cost_price']);
        $actor = self::actor($by);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            self::fail('reason', 'reason_required');
        }

        return self::atomic(function () use ($item, $proposal, $reason, $actor) {
            $locked = self::lock($item);
            if (! $locked->isAdjustable()) {
                self::fail('item', 'not_adjustable');
            }
            if (self::pendingAdjustment($locked)) {
                self::fail('item', 'adjustment_pending');
            }

            $purity = isset($proposal['purity_id']) && $proposal['purity_id'] !== ''
                ? self::usablePurity($proposal['purity_id'], 'purity_id')
                : $locked->purity()->first();
            $w = self::weights(
                $proposal['gross_weight'] ?? $locked->gross_weight,
                $proposal['stone_weight'] ?? $locked->stone_weight,
                $purity
            );
            $cost = self::nullableMoney($proposal['cost_price'] ?? null, 'cost_price');

            $purityChanged = $purity->id !== $locked->purity_id;
            $costChanged = $cost !== null && ($locked->cost_price === null || ! Decimal::of($locked->cost_price)->eq($cost));
            $weightChanged = ! Decimal::of($w['gross'])->eq($locked->gross_weight) || ! Decimal::of($w['stone'])->eq($locked->stone_weight);
            if (! $purityChanged && ! $costChanged && ! $weightChanged) {
                self::fail('item', 'no_change');
            }

            $adj = StockAdjustment::create([
                'business_id' => $locked->business_id, 'shop_id' => $locked->shop_id, 'item_id' => $locked->id, 'requested_by' => $actor,
                'proposed_gross_weight' => $w['gross'], 'proposed_stone_weight' => $w['stone'],
                'proposed_purity_id' => $purityChanged ? $purity->id : null,
                'proposed_cost_price' => $costChanged ? $cost : null,
                'reason' => $reason, 'status' => StockAdjustment::PENDING,
            ]);

            Activity::log('inventory.adjustment.request', "ওজন/পিউরিটি সংশোধনের অনুরোধ: {$locked->tag_no}", $adj, [
                'item_id' => $locked->id, 'tag_no' => $locked->tag_no, 'reason' => $reason,
                'gross_from' => Decimal::of($locked->gross_weight)->toString(), 'gross_to' => Decimal::of($w['gross'])->toString(),
                'stone_from' => Decimal::of($locked->stone_weight)->toString(), 'stone_to' => Decimal::of($w['stone'])->toString(),
                'purity_to' => $purityChanged ? $purity->code : null, 'cost_changed' => $costChanged,
            ], sensitive: true);

            return $adj;
        });
    }

    public static function approveAdjustment(StockAdjustment $adjustment, User $by, ?string $note = null): StockAdjustment
    {
        return self::atomic(function () use ($adjustment, $by, $note) {
            $adj = StockAdjustment::whereKey($adjustment->id)->lockForUpdate()->firstOrFail();
            if (! $adj->isPending()) {
                self::fail('adjustment', 'already_decided');
            }

            // maker–checker: the requester never approves their own, unless they are the owner and the shop switched approval off
            $self = (int) $adj->requested_by === (int) $by->id;
            if ($self && ! ($by->isOwner() && ! InventorySettings::requireAdjustApproval())) {
                self::fail('adjustment', 'self_approval');
            }

            $item = self::lock($adj->item_id);
            if (! $item->isAdjustable()) {
                self::fail('item', 'not_adjustable');
            }
            $purity = $adj->proposed_purity_id ? self::usablePurity($adj->proposed_purity_id, 'purity_id') : $item->purity()->first();
            if (! $purity->isConfigured()) {
                self::fail('purity_id', 'purity_unconfigured');
            }
            // the fine-weight snapshot is taken NOW, with the fineness in force at approval
            $w = self::weights($adj->proposed_gross_weight, $adj->proposed_stone_weight, $purity);

            $before = self::snap($item);
            $fromPurity = $item->purity()->value('code');
            $oldCost = $item->cost_price;
            $changes = ['gross_weight' => $w['gross'], 'stone_weight' => $w['stone'], 'net_weight' => $w['net'], 'fine_weight' => $w['fine'], 'purity_id' => $purity->id];
            if ($adj->proposed_cost_price !== null) {
                $changes['cost_price'] = $adj->proposed_cost_price;
            }
            $item->update($changes);

            $movement = self::move($item, 'adjustment', $before, self::snap($item), [
                'created_by' => $adj->requested_by, 'approved_by' => $by->id, 'reason' => $adj->reason,
                'reference_type' => 'stock_adjustment', 'reference_id' => (string) $adj->id,
            ]);
            $adj->update(['status' => StockAdjustment::APPROVED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => self::text($note, 500), 'movement_id' => $movement->id]);

            // gold: the fine-gold difference against GOLD_GAIN_LOSS; a purity change moves the old purity out and the new one in.
            // money: a cost change against OPENING_BALANCE_EQUITY (a correction of the recorded value, not a trade).
            self::journal($item, "item:{$item->id}:adjust:{$adj->id}", "Stock adjustment {$item->tag_no}", $item->shop_id, $by->id,
                function (JournalDraft $d) use ($item, $before, $fromPurity, $purity, $oldCost) {
                    $fin = self::acc(T::FINISHED_JEWELLERY_GOLD);
                    $gl = self::acc(T::GOLD_GAIN_LOSS);
                    if ($fromPurity !== $purity->code) {
                        $d = $d->goldOut($fin, $fromPurity, $before['net'], $before['fine'], null, $item->tag_no)->goldIn($gl, $fromPurity, $before['net'], $before['fine'], null, $item->tag_no)
                            ->goldIn($fin, $purity->code, $item->net_weight, $item->fine_weight, null, $item->tag_no)->goldOut($gl, $purity->code, $item->net_weight, $item->fine_weight, null, $item->tag_no);
                    } else {
                        $dn = Decimal::of($item->net_weight)->sub($before['net']);
                        $df = Decimal::of($item->fine_weight)->sub($before['fine']);
                        if (! $dn->isZero() || ! $df->isZero()) {
                            $up = $df->isPositive() || ($df->isZero() && $dn->isPositive());
                            [$n, $f] = [$dn->abs()->toScale(5), $df->abs()->toScale(5)];
                            $d = $up ? $d->goldIn($fin, $purity->code, $n, $f, null, $item->tag_no)->goldOut($gl, $purity->code, $n, $f, null, $item->tag_no)
                                : $d->goldOut($fin, $purity->code, $n, $f, null, $item->tag_no)->goldIn($gl, $purity->code, $n, $f, null, $item->tag_no);
                        }
                    }
                    $dc = Decimal::of($item->cost_price ?? '0')->sub($oldCost ?? '0');
                    if (! $dc->isZero()) {
                        $a = $dc->abs()->toScale(2);
                        $inv = self::acc(T::INVENTORY_VALUATION);
                        $obe = self::acc(T::OPENING_BALANCE_EQUITY);
                        $d = $dc->isPositive() ? $d->debit($inv, $a)->credit($obe, $a) : $d->debit($obe, $a)->credit($inv, $a);
                    }

                    return $d;
                });

            Activity::log('inventory.adjustment.approve', "সংশোধন অনুমোদিত: {$item->tag_no}", $adj, [
                'item_id' => $item->id, 'tag_no' => $item->tag_no, 'requested_by' => $adj->requested_by, 'movement_id' => $movement->id,
                'gross_from' => Decimal::of($before['gross'])->toString(), 'gross_to' => Decimal::of($w['gross'])->toString(),
                'fine_from' => Decimal::of($before['fine'])->toString(), 'fine_to' => Decimal::of($w['fine'])->toString(),
                'purity_from' => $fromPurity, 'purity_to' => $purity->code, 'cost_changed' => $adj->proposed_cost_price !== null,
            ], sensitive: true);

            return $adj->fresh();
        });
    }

    public static function rejectAdjustment(StockAdjustment $adjustment, User $by, ?string $note = null): StockAdjustment
    {
        return self::atomic(function () use ($adjustment, $by, $note) {
            $adj = StockAdjustment::whereKey($adjustment->id)->lockForUpdate()->firstOrFail();
            if (! $adj->isPending()) {
                self::fail('adjustment', 'already_decided');
            }
            $adj->update(['status' => StockAdjustment::REJECTED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => self::text($note, 500)]);
            Activity::log('inventory.adjustment.reject', 'সংশোধনের অনুরোধ বাতিল', $adj, [
                'item_id' => $adj->item_id, 'requested_by' => $adj->requested_by, 'note' => self::text($note, 500),
            ], sensitive: true);

            return $adj->fresh();
        });
    }

    // =================================================================== transfers

    public static function requestTransfer(Item $item, int $toShopId, ?string $note = null, ?int $by = null): StockTransfer
    {
        $actor = self::actor($by);

        return self::atomic(function () use ($item, $toShopId, $note, $actor) {
            $locked = self::lock($item);
            if (! $locked->isInStock()) {
                self::fail('item', 'not_transferable');
            }
            self::assertNoPendingAdjustment($locked);

            $target = Shop::withoutGlobalScopes()->find($toShopId);
            if (! $target || $target->businessRootId() !== $locked->business_id || $target->status !== 'active') {
                self::fail('to_shop_id', 'branch_invalid');
            }
            if ($target->id === $locked->shop_id) {
                self::fail('to_shop_id', 'branch_same');
            }

            $before = self::snap($locked);
            $transfer = StockTransfer::create([
                'business_id' => $locked->business_id, 'from_shop_id' => $locked->shop_id, 'to_shop_id' => $target->id,
                'item_id' => $locked->id, 'status' => StockTransfer::PENDING, 'requested_by' => $actor, 'note' => self::text($note, 500),
            ]);
            $locked->update(['status' => Item::TRANSFERRING]);

            Activity::log('inventory.transfer.request', "স্থানান্তরের অনুরোধ: {$locked->tag_no}", $transfer, [
                'item_id' => $locked->id, 'tag_no' => $locked->tag_no, 'from_shop_id' => $locked->shop_id, 'to_shop_id' => $target->id,
                'status_from' => $before['status'], 'status_to' => Item::TRANSFERRING,
            ], sensitive: true);

            return $transfer;
        });
    }

    /** Done by a user acting for the DESTINATION branch. */
    public static function acceptTransfer(StockTransfer $transfer, ?int $by = null): StockTransfer
    {
        $actor = self::actor($by);

        return self::atomic(function () use ($transfer, $actor) {
            $t = self::lockTransfer($transfer, 'to_shop_id');
            $item = self::lockAnywhere($t->item_id);
            if ($item->status !== Item::TRANSFERRING || $item->shop_id !== $t->from_shop_id) {
                self::fail('transfer', 'item_state');
            }

            $before = self::snap($item);
            $item->update(['shop_id' => $t->to_shop_id, 'status' => Item::IN_STOCK]);
            $after = self::snap($item);
            $ref = ['reference_type' => 'stock_transfer', 'reference_id' => (string) $t->id, 'created_by' => $actor];

            // out of the origin (still in transit), into the destination (back on a shelf)
            self::move($item, 'transfer_out', $before, [...$before], $ref + ['shop_id' => $t->from_shop_id, 'counterpart_shop_id' => $t->to_shop_id]);
            self::move($item, 'transfer_in', [...$before], $after, $ref + ['shop_id' => $t->to_shop_id, 'counterpart_shop_id' => $t->from_shop_id]);
            $t->update(['status' => StockTransfer::ACCEPTED, 'decided_by' => $actor, 'decided_at' => now()]);

            // the gold leaves the origin's books only now: a piece in transfer is still counted on the origin's shelf
            // (Item::ON_HAND at from_shop_id), so posting at request time would break the per-branch reconciliation.
            $code = $item->purity()->value('code');
            [$n, $f] = [$item->net_weight, $item->fine_weight];
            $fin = self::acc(T::FINISHED_JEWELLERY_GOLD);
            $transit = self::acc(T::GOLD_IN_TRANSIT);
            self::journal($item, "item:{$item->id}:transfer_out:{$t->id}", "Stock transfer out {$item->tag_no}", $t->from_shop_id, $actor,
                fn (JournalDraft $d) => $d->goldOut($fin, $code, $n, $f, null, $item->tag_no)->goldIn($transit, $code, $n, $f, null, $item->tag_no));
            self::journal($item, "item:{$item->id}:transfer_in:{$t->id}", "Stock transfer in {$item->tag_no}", $t->to_shop_id, $actor,
                fn (JournalDraft $d) => $d->goldOut($transit, $code, $n, $f, null, $item->tag_no)->goldIn($fin, $code, $n, $f, null, $item->tag_no));

            Activity::log('inventory.transfer.accept', "স্থানান্তর গ্রহণ: {$item->tag_no}", $t, [
                'item_id' => $item->id, 'tag_no' => $item->tag_no, 'from_shop_id' => $t->from_shop_id, 'to_shop_id' => $t->to_shop_id,
            ], sensitive: true);

            return $t->fresh();
        });
    }

    /** Destination branch declines; the piece goes back on the origin's shelf. */
    public static function rejectTransfer(StockTransfer $transfer, ?string $note = null, ?int $by = null): StockTransfer
    {
        return self::closeTransfer($transfer, StockTransfer::REJECTED, 'to_shop_id', $note, self::actor($by), 'inventory.transfer.reject', 'স্থানান্তর প্রত্যাখ্যান');
    }

    /** Origin branch withdraws the request. */
    public static function cancelTransfer(StockTransfer $transfer, ?string $note = null, ?int $by = null): StockTransfer
    {
        return self::closeTransfer($transfer, StockTransfer::CANCELLED, 'from_shop_id', $note, self::actor($by), 'inventory.transfer.cancel', 'স্থানান্তর বাতিল');
    }

    private static function closeTransfer(StockTransfer $transfer, string $status, string $side, ?string $note, int $actor, string $action, string $label): StockTransfer
    {
        return self::atomic(function () use ($transfer, $status, $side, $note, $actor, $action, $label) {
            $t = self::lockTransfer($transfer, $side);
            $item = self::lockAnywhere($t->item_id);
            if ($item->status !== Item::TRANSFERRING) {
                self::fail('transfer', 'item_state');
            }
            $item->update(['status' => Item::IN_STOCK]);
            $t->update(['status' => $status, 'decided_by' => $actor, 'decided_at' => now(), 'decision_note' => self::text($note, 500)]);
            Activity::log($action, "{$label}: {$item->tag_no}", $t, ['item_id' => $item->id, 'tag_no' => $item->tag_no, 'from_shop_id' => $t->from_shop_id, 'to_shop_id' => $t->to_shop_id], sensitive: true);

            return $t->fresh();
        });
    }

    // =================================================================== reserve / sell / return / write off

    public static function reserve(Item $item, ?string $reason = null, ?int $by = null): Item
    {
        return self::simpleMove($item, 'reserved', [Item::IN_STOCK], Item::RESERVED, self::actor($by), ['reason' => self::text($reason, 500)], 'inventory.item.reserve', 'গহনা সংরক্ষিত');
    }

    public static function release(Item $item, ?string $reason = null, ?int $by = null): Item
    {
        return self::simpleMove($item, 'released', [Item::RESERVED], Item::IN_STOCK, self::actor($by), ['reason' => self::text($reason, 500)], 'inventory.item.release', 'সংরক্ষণ বাতিল');
    }

    public static function markSold(Item $item, string $referenceType, string $referenceId, ?int $by = null): Item
    {
        [$type, $id] = self::reference($referenceType, $referenceId);

        return self::simpleMove($item, 'sold', [Item::IN_STOCK, Item::RESERVED], Item::SOLD, self::actor($by),
            ['reference_type' => $type, 'reference_id' => $id], 'inventory.item.sold', 'গহনা বিক্রি', pendingBlocks: true);
    }

    /** The piece comes back into the stock of the ACTING branch (it may have been sold by another branch). */
    public static function markReturned(Item $item, string $referenceType, string $referenceId, ?int $by = null): Item
    {
        [$type, $id] = self::reference($referenceType, $referenceId);

        return self::simpleMove($item, 'returned', [Item::SOLD], Item::IN_STOCK, self::actor($by),
            ['reference_type' => $type, 'reference_id' => $id], 'inventory.item.returned', 'গহনা ফেরত', anyBranch: true);
    }

    public static function writeOff(Item $item, string $reason, ?int $by = null): Item
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            self::fail('reason', 'reason_required');
        }

        return self::simpleMove($item, 'written_off', [Item::IN_STOCK], Item::WRITTEN_OFF, self::actor($by), ['reason' => $reason], 'inventory.item.write_off', 'গহনা অবলোপন', pendingBlocks: true);
    }

    /** One status change with its movement and audit row; idempotent when the movement carries a reference. */
    private static function simpleMove(Item $item, string $type, array $from, string $to, int $actor, array $extra, string $action, string $label, bool $pendingBlocks = false, bool $anyBranch = false): Item
    {
        return self::atomic(function () use ($item, $type, $from, $to, $actor, $extra, $action, $label, $pendingBlocks, $anyBranch) {
            $locked = self::lock($item, $anyBranch);

            if (isset($extra['reference_type']) && StockMovement::where('item_id', $locked->id)->where('type', $type)
                ->where('reference_type', $extra['reference_type'])->where('reference_id', $extra['reference_id'])->exists()) {
                return $locked; // already applied for this reference — repeating the call changes nothing
            }
            if (! in_array($locked->status, $from, true)) {
                self::fail('item', 'illegal_'.$type, ['status' => $locked->status]);
            }
            if ($pendingBlocks) {
                self::assertNoPendingAdjustment($locked);
            }

            $before = self::snap($locked);
            $previousShop = $locked->shop_id;
            $changes = ['status' => $to];
            if ($anyBranch) {
                $changes['shop_id'] = self::shop()->id;
            }
            $locked->update($changes);

            self::move($locked, $type, $before, self::snap($locked), $extra + ['created_by' => $actor, 'shop_id' => $locked->shop_id]
                + ($previousShop !== $locked->shop_id ? ['counterpart_shop_id' => $previousShop] : []));
            self::postStatusChange($locked, $type, $extra, $actor);
            Activity::log($action, "{$label}: {$locked->tag_no}", $locked, array_filter([
                'tag_no' => $locked->tag_no, 'status_from' => $before['status'], 'status_to' => $to, 'branch_id' => $locked->shop_id,
                'reference_type' => $extra['reference_type'] ?? null, 'reference_id' => $extra['reference_id'] ?? null,
                'net_weight' => Decimal::of($before['net'])->toString(), 'fine_weight' => Decimal::of($before['fine'])->toString(), 'reason' => $extra['reason'] ?? null,
            ], fn ($v) => $v !== null), sensitive: true);

            return $locked;
        });
    }

    // =================================================================== ledger (docs/jewellery/10_STOCK_LEDGER.md)

    /**
     * write-off: Out FINISHED / In WASTAGE_GOLD; at cost Dr WASTAGE_GAIN_LOSS / Cr INVENTORY_VALUATION.
     * sold / returned with an 'invoice' reference: NOTHING — the invoice journal (and its cancellation reversal) owns it.
     * sold / returned with any other reference: Out/In FINISHED against GOLD_SOLD; at cost COGS against INVENTORY_VALUATION.
     * reserve / release: nothing (the piece stays on hand).
     */
    private static function postStatusChange(Item $item, string $type, array $extra, int $actor): void
    {
        $writeOff = $type === 'written_off';
        if (! $writeOff && (! in_array($type, ['sold', 'returned'], true) || ($extra['reference_type'] ?? null) === 'invoice')) {
            return;
        }
        $key = $writeOff ? "item:{$item->id}:write_off" : "item:{$item->id}:{$type}:{$extra['reference_type']}:{$extra['reference_id']}";
        $out = $type !== 'returned';
        self::journal($item, $key, ($writeOff ? 'Stock write-off ' : "Stock {$type} ").$item->tag_no, $item->shop_id, $actor,
            function (JournalDraft $d) use ($item, $writeOff, $out) {
                $code = $item->purity()->value('code');
                $fin = self::acc(T::FINISHED_JEWELLERY_GOLD);
                $other = self::acc($writeOff ? T::WASTAGE_GOLD : T::GOLD_SOLD);
                [$n, $f] = [$item->net_weight, $item->fine_weight];
                $d = $out ? $d->goldOut($fin, $code, $n, $f, null, $item->tag_no)->goldIn($other, $code, $n, $f, null, $item->tag_no)
                    : $d->goldIn($fin, $code, $n, $f, null, $item->tag_no)->goldOut($other, $code, $n, $f, null, $item->tag_no);
                if ($item->cost_price !== null && Decimal::of($item->cost_price)->isPositive()) {
                    $inv = self::acc(T::INVENTORY_VALUATION);
                    $exp = self::acc($writeOff ? T::WASTAGE_GAIN_LOSS : T::COST_OF_GOODS_SOLD);
                    $c = Decimal::of($item->cost_price)->toScale(2);
                    $d = $out ? $d->debit($exp, $c)->credit($inv, $c) : $d->debit($inv, $c)->credit($exp, $c);
                }

                return $d;
            });
    }

    /** Post one balanced journal for an item event, inside the caller's (stock) transaction. Nothing to post = no journal. */
    private static function journal(Item $item, string $key, string $memo, int $branchId, int $actor, callable $build): void
    {
        $draft = $build(JournalDraft::on(new DateTimeImmutable(now('Asia/Dhaka')->format('Y-m-d').' 12:00:00', new DateTimeZone('Asia/Dhaka')), $memo)
            ->withIdempotencyKey($key)->withSource('item', $item->id)->withBranch($branchId));
        if ($draft->moneyLines === [] && $draft->goldLines === []) {
            return;
        }
        (new LedgerService)->post($draft, $actor);
    }

    private static function acc(string $key): AccountRef
    {
        return Account::bySystemKey($key)->toRef();
    }

    // =================================================================== internals

    private static function atomic(callable $fn): mixed
    {
        self::$writing++;
        try {
            return DB::transaction($fn);
        } finally {
            self::$writing--;
        }
    }

    /** @return array{gross: string, net: string, fine: string, status: string} */
    private static function snap(Item $item): array
    {
        return ['gross' => $item->gross_weight, 'net' => $item->net_weight, 'fine' => $item->fine_weight, 'status' => $item->status];
    }

    /** @param ?array{gross: string, net: string, fine: string, status: string} $before */
    private static function move(Item $item, string $type, ?array $before, array $after, array $extra): StockMovement
    {
        $reason = $extra['reason'] ?? null;
        $impersonator = app()->bound('request') && request()->hasSession() ? request()->session()->get('impersonating_admin_id') : null;

        return StockMovement::create([
            'shop_id' => $extra['shop_id'] ?? $item->shop_id, 'business_id' => $item->business_id, 'item_id' => $item->id, 'type' => $type,
            'gross_before' => $before['gross'] ?? null, 'gross_after' => $after['gross'],
            'net_before' => $before['net'] ?? null, 'net_after' => $after['net'],
            'fine_before' => $before['fine'] ?? null, 'fine_after' => $after['fine'],
            'status_before' => $before['status'] ?? null, 'status_after' => $after['status'],
            'reason' => $reason, 'reference_type' => $extra['reference_type'] ?? null, 'reference_id' => $extra['reference_id'] ?? null,
            'counterpart_shop_id' => $extra['counterpart_shop_id'] ?? null,
            'created_by' => $extra['created_by'], 'approved_by' => $extra['approved_by'] ?? null, 'impersonator_admin_id' => $impersonator,
        ]);
    }

    private static function shop(): Shop
    {
        return Tenancy::shop() ?? throw new LogicException('Stock changes need a tenant (no shop resolved).');
    }

    private static function actor(?int $by): int
    {
        return $by ?? Auth::guard('web')->id() ?? Auth::guard('sanctum')->id()
            ?? throw new LogicException('A stock change needs an acting user.');
    }

    /** Lock an item held by the ACTING branch (or, for returns, any branch of the business). */
    private static function lock(Item|int $item, bool $anyBranch = false): Item
    {
        $id = $item instanceof Item ? $item->id : $item;

        return ($anyBranch ? self::lockAnywhere($id, false) : Item::whereKey($id)->lockForUpdate()->first())
            ?? self::fail('item', 'not_here');
    }

    private static function lockAnywhere(int $id, bool $fail = true): ?Item
    {
        $item = Item::withoutGlobalScope(TenantScope::class)->where('business_id', self::shop()->businessRootId())->whereKey($id)->lockForUpdate()->first();

        return $item ?? ($fail ? self::fail('item', 'not_here') : null);
    }

    /** Lock a transfer and check the acting branch is the right side of it ($side = the column that must equal the acting branch). */
    private static function lockTransfer(StockTransfer $transfer, string $side): StockTransfer
    {
        $t = StockTransfer::whereKey($transfer->id)->lockForUpdate()->firstOrFail();
        if (! $t->isPending()) {
            self::fail('transfer', 'already_decided');
        }
        if ($t->{$side} !== self::shop()->id) {
            self::fail('transfer', $side === 'to_shop_id' ? 'wrong_branch_destination' : 'wrong_branch_origin');
        }

        return $t;
    }

    private static function pendingAdjustment(Item $item): ?StockAdjustment
    {
        return StockAdjustment::where('item_id', $item->id)->where('status', StockAdjustment::PENDING)->first();
    }

    private static function assertNoPendingAdjustment(Item $item): void
    {
        if (self::pendingAdjustment($item)) {
            self::fail('item', 'adjustment_pending');
        }
    }

    private static function usablePurity(mixed $id, string $field): PurityModel
    {
        $purity = PurityModel::where('is_active', true)->find($id) ?? self::fail($field, 'purity_invalid');
        if (! $purity->isConfigured()) {
            self::fail($field, 'purity_unconfigured');
        }

        return $purity;
    }

    /** @return array{gross: string, stone: string, net: string, fine: string} */
    private static function weights(mixed $gross, mixed $stone, PurityModel $purity): array
    {
        try {
            return ItemWeights::compute($gross, $stone, $purity->fineness);
        } catch (InvalidWeightException $e) {
            self::fail($e->field, 'w_'.$e->reason);
        }
    }

    /** @return array{making_type: string, making_value: string, wastage_type: string, wastage_value: string} */
    private static function pricingConfig(array $a): array
    {
        $out = [];
        foreach (['making' => [MakingChargeType::class, 'making_charge_percent'], 'wastage' => [WastageType::class, 'wastage_percent']] as $k => [$enum, $_]) {
            $type = $a["{$k}_type"] ?? 'none';
            $values = array_map(fn ($c) => $c->value, $enum::cases());
            if (! in_array($type, $values, true)) {
                self::fail("{$k}_type", 'type_invalid');
            }
            try {
                $v = Decimal::of(trim((string) ($a["{$k}_value"] ?? '0')) ?: '0');
            } catch (InvalidArgumentException) {
                self::fail("{$k}_value", 'number_invalid');
            }
            if ($type === 'none') {
                $v = Decimal::zero();
            }
            if ($v->isNegative() || $v->scale() > 5 || $v->gt('99999999.99999') || (in_array($type, ['percent', 'percent_of_gold'], true) && $v->gt(100))) {
                self::fail("{$k}_value", 'number_invalid');
            }
            $out["{$k}_type"] = $type;
            $out["{$k}_value"] = $v->toScale(5);
        }

        return $out;
    }

    private static function money(mixed $raw, string $field): string
    {
        try {
            $v = Decimal::of(trim((string) $raw) === '' ? '0' : trim((string) $raw));
        } catch (InvalidArgumentException) {
            self::fail($field, 'money_invalid');
        }
        if ($v->isNegative() || $v->scale() > 2 || $v->gt('99999999.99')) {
            self::fail($field, 'money_invalid');
        }

        return $v->toScale(2);
    }

    private static function nullableMoney(mixed $raw, string $field): ?string
    {
        return $raw === null || trim((string) $raw) === '' ? null : self::money($raw, $field);
    }

    private static function text(mixed $v, int $max): ?string
    {
        $s = trim((string) ($v ?? ''));

        return $s === '' ? null : mb_substr($s, 0, $max);
    }

    /** tag numbers and barcodes: printable ASCII, no spaces (they are printed as Code 128) */
    private static function code(mixed $raw, string $field, int $max): string
    {
        $s = trim((string) $raw);
        if (! preg_match('/^[\x21-\x7E]+$/', $s) || strlen($s) > $max) {
            self::fail($field, 'code_invalid');
        }

        return $s;
    }

    /** @return array{0: string, 1: string} */
    private static function reference(string $type, string $id): array
    {
        $type = trim($type);
        $id = trim($id);
        if ($type === '' || $id === '' || mb_strlen($type) > 40 || mb_strlen($id) > 40) {
            throw new InvalidArgumentException('A stock sale/return needs a reference type and id (at most 40 characters each).');
        }

        return [$type, $id];
    }

    private static function assertFree(string $field, string $value, int $root, ?int $except = null): void
    {
        $q = Item::withoutGlobalScopes()->where('business_id', $root)->where($field, $value);
        if ($except) {
            $q->where('id', '!=', $except);
        }
        if ($q->exists()) {
            self::fail($field, 'duplicate');
        }
    }

    /** The next unused tag number (skips a number someone typed in by hand). */
    private static function freshTag(int $root, string $prefix): string
    {
        if (! preg_match(InventorySettings::PREFIX_PATTERN, $prefix)) {
            self::fail('tag_no', 'prefix_invalid');
        }
        for ($i = 0; $i < 1000; $i++) {
            $tag = TagNumbers::format(TagNumbers::nextNumber($root), $prefix);
            if (! Item::withoutGlobalScopes()->where('business_id', $root)->where('tag_no', $tag)->exists()) {
                return $tag;
            }
        }
        throw new LogicException('Could not find a free tag number.');
    }

    private static function onlyKeys(array $given, array $allowed): void
    {
        $bad = array_diff(array_keys($given), $allowed);
        if ($bad !== []) {
            throw new InvalidArgumentException('Not accepted here (weights, purity and cost change only through an adjustment): '.implode(', ', $bad));
        }
    }

    private static function fail(string $field, string $key, array $params = []): never
    {
        throw ValidationException::withMessages([$field => __('inventory.err.'.$key, $params)]);
    }
}
