<?php

namespace Tests\Feature\Ornaments;

use App\Models\Account;
use App\Models\OrnamentMovement;
use App\Models\OrnamentProduct;
use App\Models\Party;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Ornaments\OrnamentService;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Catalogue, receive, adjust, transfer: quantities, moving-average value, and the journals (hand-computed). */
class OrnamentStockTest extends OrnamentTestCase
{
    public function test_receive_opening_and_purchase_post_balanced_journals_and_value(): void
    {
        [$a, $b] = $this->twoProducts();

        $this->assertSame(10, $this->qtyAt($a));
        $this->assertSame('6000.00', $this->valueAt($a));
        $this->assertSame(7, $this->qtyAt($b));
        $this->assertSame('840.70', $this->valueAt($b));                     // 7 × 120.10

        $this->assertSame('6840.70', $this->balance(T::ORNAMENT_INVENTORY));
        $this->assertSame('-6000.00', $this->balance(T::OPENING_BALANCE_EQUITY));
        $this->assertSame('-840.70', $this->balance(T::CASH_IN_HAND));
        $this->assertSame($this->stockValue(), $this->balance(T::ORNAMENT_INVENTORY));

        $m = OrnamentMovement::withoutGlobalScopes()->where('product_id', $b->id)->firstOrFail();
        $this->assertSame('120.10', $m->unit_cost);
        $this->assertSame(['1235 D 840.70  JHM-1', '1010 C 840.70  JHM-1'], $this->lines((int) $m->journal_id));
    }

    public function test_purchase_on_credit_needs_a_supplier_and_tags_payable(): void
    {
        $p = $this->product(['code' => 'PRL-1']);
        $this->actAs($this->owner);
        try {
            OrnamentService::receive($p, ['client_uuid' => $this->uuid(), 'quantity' => '5', 'unit_cost' => '100', 'source' => 'purchase', 'paid_with' => 'credit'], $this->owner);
            $this->fail('credit without a supplier must be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('supplier_party_id', $e->errors());
        }
        Tenancy::set($this->shop->id);
        $sup = Party::create(['name' => 'মহাজন', 'phone' => '01799000001', 'is_supplier' => true, 'is_active' => true]);
        $m = $this->receive($p, 5, '100', ['source' => 'purchase', 'paid_with' => 'credit', 'supplier_party_id' => $sup->id]);
        $this->assertSame(['1235 D 500.00  PRL-1', "2010 C 500.00 supplier:{$sup->id} PRL-1"], $this->lines((int) $m->journal_id));
    }

    public function test_receive_is_idempotent_per_client_uuid(): void
    {
        $p = $this->product(['code' => 'X1']);
        $uuid = $this->uuid();
        $this->receive($p, 4, '50', ['client_uuid' => $uuid]);
        $this->receive($p, 4, '50', ['client_uuid' => $uuid]);
        $this->assertSame(4, $this->qtyAt($p));
        $this->assertSame(1, OrnamentMovement::withoutGlobalScopes()->where('product_id', $p->id)->count());
        $this->assertSame('200.00', $this->balance(T::ORNAMENT_INVENTORY));
    }

    public function test_adjustment_shortage_and_surplus(): void
    {
        [$a] = $this->twoProducts();
        $this->actAs($this->owner);
        // shortage of 3 of 10 at value 6,000.00 → 1,800.00 out: Dr Other expenses / Cr Ornament inventory
        $m = OrnamentService::adjust($a, ['client_uuid' => $this->uuid(), 'quantity_delta' => '-3', 'reason' => 'গণনায় কম'], $this->owner);
        $this->assertSame(['5190 D 1800.00  CHK-1', '1235 C 1800.00  CHK-1'], $this->lines((int) $m->journal_id));
        $this->assertSame(7, $this->qtyAt($a));
        $this->assertSame('4200.00', $this->valueAt($a));
        // surplus of 2 valued at the catalogue cost 600.00 → 1,200.00: Dr Ornament inventory / Cr Other income
        $m = OrnamentService::adjust($a, ['client_uuid' => $this->uuid(), 'quantity_delta' => '2', 'reason' => 'গণনায় বেশি'], $this->owner);
        $this->assertSame(['1235 D 1200.00  CHK-1', '4070 C 1200.00  CHK-1'], $this->lines((int) $m->journal_id));
        $this->assertSame('5400.00', $this->valueAt($a));
        $this->assertSame($this->stockValue(), $this->balance(T::ORNAMENT_INVENTORY));

        // never below zero; a reason is required
        foreach ([['quantity_delta' => '-10', 'reason' => 'x'], ['quantity_delta' => '-1', 'reason' => ' ']] as $bad) {
            try {
                OrnamentService::adjust($a, $bad + ['client_uuid' => $this->uuid()], $this->owner);
                $this->fail('must be refused');
            } catch (ValidationException) {
            }
        }
        $this->assertSame(9, $this->qtyAt($a));
    }

    public function test_moving_average_leaves_no_paisa_behind(): void
    {
        $p = $this->product(['code' => 'AVG']);
        $this->receive($p, 3, '100.01');                                       // value 300.03
        $this->actAs($this->owner);
        $out = [];
        foreach (['-1', '-1', '-1'] as $d) {
            $out[] = OrnamentService::adjust($p, ['client_uuid' => $this->uuid(), 'quantity_delta' => $d, 'reason' => 'ক্ষতি'], $this->owner)->value_delta;
        }
        // 300.03 / 3 = 100.01 each; the last takes exactly what is left
        $this->assertSame(['-100.01', '-100.01', '-100.01'], $out);
        $this->assertSame('0.00', $this->valueAt($p));
        $this->assertSame('0.00', $this->balance(T::ORNAMENT_INVENTORY));
    }

    public function test_transfer_moves_pieces_and_cost_without_a_journal(): void
    {
        $branch = $this->createBranch($this->shop);
        $this->enableOrnaments($branch);
        [$a] = $this->twoProducts();
        $journals = DB::table('journals')->count();
        $this->actAs($this->owner);
        OrnamentService::transfer($a, $branch->id, '4', $this->uuid(), $this->owner, 'শাখায় পাঠানো');
        $this->assertSame(6, $this->qtyAt($a));
        $this->assertSame(4, $this->qtyAt($a, $branch));
        $this->assertSame('3600.00', $this->valueAt($a));
        $this->assertSame('2400.00', $this->valueAt($a, $branch));
        $this->assertSame($journals, DB::table('journals')->count());
        $this->assertSame($this->stockValue(), $this->balance(T::ORNAMENT_INVENTORY));

        try {
            OrnamentService::transfer($a, $branch->id, '7', $this->uuid(), $this->owner);
            $this->fail('more than in stock');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('quantity', $e->errors());
        }
        [$other] = $this->createShopWithOwner();
        try {
            OrnamentService::transfer($a, $other->id, '1', $this->uuid(), $this->owner);
            $this->fail('another business is not a branch');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('to_shop_id', $e->errors());
        }
    }

    public function test_product_codes_are_unique_per_business_and_code_never_changes(): void
    {
        $p = $this->product(['code' => 'DUP']);
        try {
            $this->product(['code' => 'DUP']);
            $this->fail('duplicate code');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('code', $e->errors());
        }
        $auto = $this->product(['name_bn' => 'টিকলি']);
        $this->assertMatchesRegularExpression('/^ORN-\d{5}$/', $auto->code);
        $this->assertSame($auto->code, $auto->barcode);

        $this->actAs($this->owner);
        $u = OrnamentService::updateProduct($p, ['code' => 'NEW', 'sale_price' => '1750.25', 'low_stock_level' => '5'], $this->owner);
        $this->assertSame('DUP', $u->code);
        $this->assertSame('1750.25', $u->sale_price);
        $this->assertSame(5, $u->low_stock_level);

        // a different business may use the same code
        [$shop2, $owner2] = $this->salesBusiness();
        $this->enableOrnaments($shop2);
        $this->actAs($owner2);
        $this->assertSame('DUP', OrnamentService::createProduct(['code' => 'DUP', 'name_bn' => 'x', 'sale_price' => '1'], $owner2)->code);
        Tenancy::clear();
    }

    public function test_money_must_be_an_exact_string(): void
    {
        $this->actAs($this->owner);
        foreach ([12.5, '12.345', '-1', 'abc'] as $bad) {
            try {
                OrnamentService::createProduct(['name_bn' => 'x', 'sale_price' => $bad], $this->owner);
                $this->fail('refused: '.var_export($bad, true));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('sale_price', $e->errors());
            }
        }
        $this->assertSame(0, OrnamentProduct::withoutGlobalScopes()->count());
    }

    public function test_the_new_accounts_exist_for_a_seeded_business(): void
    {
        Tenancy::set($this->shop->id);
        $this->assertSame('1235', Account::bySystemKey(T::ORNAMENT_INVENTORY)->code);
        $this->assertSame('4015', Account::bySystemKey(T::SALES_ORNAMENTS)->code);
        Tenancy::clear();
    }
}
