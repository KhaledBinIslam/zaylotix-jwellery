<?php

namespace Tests\Feature\Ornaments;

use App\Models\Feature;
use App\Models\OrnamentProduct;
use App\Models\OrnamentStock;
use App\Models\Shop;
use App\Models\User;
use App\Support\Math\Decimal;
use App\Support\Ornaments\OrnamentService;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Sales\SalesTestCase;

/**
 * Ornament fixtures (hand-computed in each test). The business has the `ornaments` feature unless a test removes it.
 *   চোকার  CHK-1  sale 1,500.00 — 10 received as opening stock at 600.00 → value 6,000.00
 *   ঝুমকা  JHM-1  sale   350.50 —  7 bought for cash at 120.10          → value   840.70
 */
abstract class OrnamentTestCase extends SalesTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->enableOrnaments($this->shop);
    }

    protected function enableOrnaments(Shop $shop): void
    {
        $f = Feature::firstOrCreate(['key' => 'ornaments'], ['label_bn' => 'অর্নামেন্টস', 'label_en' => 'Ornaments', 'category' => 'modules', 'is_active' => true]);
        $shop->features()->syncWithoutDetaching([$f->id]);
        Tenancy::forgetShopCache();
    }

    protected function disableOrnaments(Shop $shop): void
    {
        $shop->features()->detach(Feature::where('key', 'ornaments')->value('id'));
        Tenancy::forgetShopCache();
    }

    protected function product(array $attrs = [], ?User $by = null, ?Shop $at = null): OrnamentProduct
    {
        $by ??= $this->owner;
        $this->actAs($by, $at);

        return OrnamentService::createProduct($attrs + ['name_bn' => 'চোকার', 'sale_price' => '1500', 'cost_price' => '600', 'category' => 'চোকার'], $by);
    }

    protected function receive(OrnamentProduct $p, int $qty, string $unit, array $extra = [], ?User $by = null, ?Shop $at = null)
    {
        $by ??= $this->owner;
        $this->actAs($by, $at);

        return OrnamentService::receive($p, $extra + ['client_uuid' => $this->uuid(), 'quantity' => (string) $qty, 'unit_cost' => $unit, 'source' => 'opening'], $by);
    }

    /** CHK-1 with 10 at 600.00 and JHM-1 with 7 at 120.10 (cash). @return array{0: OrnamentProduct, 1: OrnamentProduct} */
    protected function twoProducts(?Shop $at = null): array
    {
        $a = $this->product(['code' => 'CHK-1', 'name_bn' => 'চোকার']);
        $b = $this->product(['code' => 'JHM-1', 'name_bn' => 'ঝুমকা', 'sale_price' => '350.50', 'cost_price' => '120.10', 'category' => 'কানের দুল']);
        $this->receive($a, 10, '600', [], null, $at);
        $this->receive($b, 7, '120.10', ['source' => 'purchase', 'paid_with' => 'cash'], null, $at);

        return [$a->fresh(), $b->fresh()];
    }

    protected function qtyAt(OrnamentProduct $p, ?Shop $at = null): int
    {
        return OrnamentService::quantityAt($p->id, ($at ?? $this->shop)->id);
    }

    protected function valueAt(OrnamentProduct $p, ?Shop $at = null): string
    {
        return Decimal::of((string) (OrnamentStock::withoutGlobalScopes()->where('product_id', $p->id)->where('shop_id', ($at ?? $this->shop)->id)->value('value') ?? '0'))->toScale(2);
    }

    /** Ledger money balance (debit − credit) of one system account for the business, all branches. */
    protected function balance(string $key): string
    {
        $id = \App\Models\Account::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('system_key', $key)->value('id');
        $sum = Decimal::zero();
        foreach (DB::table('journal_money_lines')->where('account_id', $id)->get(['side', 'amount']) as $l) {
            $sum = $l->side === 'D' ? $sum->add((string) $l->amount) : $sum->sub((string) $l->amount);
        }

        return $sum->toScale(2);
    }

    /** Σ value of all ornament stock rows of the business. */
    protected function stockValue(): string
    {
        $sum = Decimal::zero();
        foreach (OrnamentStock::withoutGlobalScopes()->where('business_id', $this->shop->id)->pluck('value') as $v) {
            $sum = $sum->add((string) $v);
        }

        return $sum->toScale(2);
    }

    /** money lines of a journal as "code side amount" strings, in posting order */
    protected function lines(int $journalId): array
    {
        return DB::table('journal_money_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('l.journal_id', $journalId)
            ->orderBy('l.id')->get(['a.code', 'l.side', 'l.amount', 'l.party_type', 'l.party_id', 'l.memo'])
            ->map(fn ($r) => trim("{$r->code} {$r->side} ".Decimal::of((string) $r->amount)->toScale(2).' '.($r->party_type ? "{$r->party_type}:{$r->party_id}" : '').' '.($r->memo ?? '')))->all();
    }
}
