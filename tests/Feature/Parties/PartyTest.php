<?php

namespace Tests\Feature\Parties;

use App\Models\Party;
use App\Models\Shop;
use App\Models\User;
use App\Support\Parties\PhoneNumber;
use App\Support\Tenancy;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/** Parties (customers & suppliers): CRUD, validation, phones, search, permissions, isolation, history, NID, audit. */
class PartyTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    private const NID = '1990123456789';

    private function make(Shop $shop, array $attrs = []): Party
    {
        Tenancy::set($shop->id);
        try {
            return Party::create(array_merge(['name' => 'Party '.uniqid(), 'is_customer' => true], $attrs));
        } finally {
            Tenancy::clear();
        }
    }

    private function payload(array $over = []): array
    {
        return array_merge(['name' => 'আব্দুর রহিম', 'name_en' => 'Abdur Rahim', 'phone' => '01712345678', 'area' => 'Andarkilla'], $over);
    }

    private function audit(string $action)
    {
        return DB::table('audit_logs')->where('action', $action)->get();
    }

    // ------------------------------------------------------------------ CRUD, both roles

    public function test_owner_creates_a_customer_and_a_supplier_and_the_page_role_is_set(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        $this->actingAs($owner, 'web')->post('/app/customers', $this->payload())->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($owner, 'web')->post('/app/suppliers', $this->payload(['name' => 'মহাজন', 'phone' => '01812345678']))->assertSessionHasNoErrors();

        $c = Party::where('name', 'আব্দুর রহিম')->firstOrFail();
        $s = Party::where('name', 'মহাজন')->firstOrFail();
        $this->assertTrue($c->is_customer && ! $c->is_supplier && ! $c->is_karigar && $c->is_active);
        $this->assertTrue($s->is_supplier && ! $s->is_customer);
        $this->assertSame($shop->id, $c->getAttributes()['shop_id']);
        $this->assertSame($owner->id, $c->getAttributes()['created_by']);
    }

    public function test_a_party_can_hold_both_roles_and_appears_in_both_lists(): void
    {
        [, $owner] = $this->createShopWithOwner();
        $this->actingAs($owner, 'web')->post('/app/customers', $this->payload(['is_supplier' => true]))->assertSessionHasNoErrors();

        $this->actingAs($owner, 'web')->get('/app/customers')->assertInertia(fn ($p) => $p->component('App/Customers/Index')->has('parties.data', 1));
        $this->actingAs($owner, 'web')->get('/app/suppliers')->assertInertia(fn ($p) => $p->component('App/Suppliers/Index')->has('parties.data', 1));
    }

    public function test_editing_adds_the_other_role_but_never_removes_the_page_role(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $party = $this->make($shop, ['phone' => '01712345678']);

        $this->actingAs($owner, 'web')->put("/app/customers/{$party->id}", $this->payload(['is_supplier' => true, 'is_customer' => false]))->assertSessionHasNoErrors();

        $fresh = $party->fresh();
        $this->assertTrue($fresh->is_supplier);
        $this->assertTrue($fresh->is_customer, 'the side being edited keeps its role');

        $this->actingAs($owner, 'web')->put("/app/suppliers/{$party->id}", $this->payload(['is_customer' => false]))->assertSessionHasNoErrors();
        $this->assertFalse($party->fresh()->is_customer);
        $this->assertTrue($party->fresh()->is_supplier);
    }

    public function test_a_party_without_the_role_is_not_found_on_that_side(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $supplierOnly = $this->make($shop, ['is_customer' => false, 'is_supplier' => true]);

        $this->actingAs($owner, 'web')->get("/app/customers/{$supplierOnly->id}")->assertNotFound();
        $this->actingAs($owner, 'web')->put("/app/customers/{$supplierOnly->id}", $this->payload())->assertNotFound();
        $this->actingAs($owner, 'web')->patch("/app/customers/{$supplierOnly->id}/toggle")->assertNotFound();
        $this->actingAs($owner, 'web')->delete("/app/customers/{$supplierOnly->id}")->assertNotFound();
        $this->assertTrue($supplierOnly->fresh()->is_active);
    }

    public function test_the_model_refuses_a_party_with_no_role(): void
    {
        [$shop] = $this->createShopWithOwner();
        $this->expectException(LogicException::class);
        $this->make($shop, ['is_customer' => false]);
    }

    public function test_a_new_business_starts_with_no_parties(): void
    {
        [, $owner] = $this->createShopWithOwner();
        $this->actingAs($owner, 'web')->get('/app/customers')->assertInertia(fn ($p) => $p->has('parties.data', 0)->where('parties.total', 0));
        $this->assertSame(0, Party::withoutGlobalScopes()->count());
    }

    // ------------------------------------------------------------------ validation

    public function test_each_validation_rule(): void
    {
        [, $owner] = $this->createShopWithOwner();
        $as = fn (array $over) => $this->actingAs($owner, 'web')->post('/app/customers', $this->payload($over));

        $as(['name' => ''])->assertSessionHasErrors('name');
        $as(['name' => str_repeat('a', 256)])->assertSessionHasErrors('name');
        $as(['phone' => '12345'])->assertSessionHasErrors('phone');
        $as(['phone' => '01212345678'])->assertSessionHasErrors('phone');
        $as(['phone2' => 'abc'])->assertSessionHasErrors('phone2');
        $as(['phone2' => '+880 1712-345678'])->assertSessionHasErrors('phone2'); // same number as the first
        $as(['email' => 'not-an-email'])->assertSessionHasErrors('email');
        $as(['nid' => '123'])->assertSessionHasErrors('nid');
        $as(['birthday' => '2999-01-01'])->assertSessionHasErrors('birthday');
        $as(['birthday' => '12/03/1990'])->assertSessionHasErrors('birthday');
        $as(['anniversary' => '1800-01-01'])->assertSessionHasErrors('anniversary');
        $as(['credit_limit' => '-5'])->assertSessionHasErrors('credit_limit');
        $as(['credit_limit' => '1.234'])->assertSessionHasErrors('credit_limit');
        $as(['credit_limit' => 'abc'])->assertSessionHasErrors('credit_limit');
        $as(['notes' => str_repeat('x', 2001)])->assertSessionHasErrors('notes');

        $this->assertSame(0, Party::count());
    }

    public function test_money_is_stored_exactly_as_typed_digits(): void
    {
        [, $owner] = $this->createShopWithOwner();
        $this->actingAs($owner, 'web')->post('/app/customers', $this->payload(['credit_limit' => '৫০,০০০.৫']))->assertSessionHasNoErrors();

        $this->assertSame('50000.50', Party::firstOrFail()->credit_limit);
    }

    // ------------------------------------------------------------------ phones

    public function test_the_three_spellings_normalise_to_one_key_and_text_is_kept_as_typed(): void
    {
        foreach (['01712345678', '+8801712345678', '8801712345678', '+880 1712-345678', '০১৭১২৩৪৫৬৭৮'] as $typed) {
            $this->assertSame('01712345678', PhoneNumber::digits($typed), $typed);
            $this->assertTrue(PhoneNumber::isValid($typed), $typed);
        }

        [, $owner] = $this->createShopWithOwner();
        $this->actingAs($owner, 'web')->post('/app/customers', $this->payload(['phone' => ' +880 1712-345678 ']))->assertSessionHasNoErrors();
        $p = Party::firstOrFail();
        $this->assertSame('+880 1712-345678', $p->phone);
        $this->assertSame('01712345678', $p->getAttributes()['phone_digits']);
    }

    public function test_a_duplicate_phone_is_warned_about_and_saved_only_after_confirmation(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $existing = $this->make($shop, ['name' => 'Karim', 'phone' => '01712345678']);

        foreach (['+8801712345678', '8801712345678', '01712345678'] as $spelling) {
            $this->actingAs($owner, 'web')->post('/app/customers', $this->payload(['phone' => $spelling]))
                ->assertSessionHasErrors('phone')
                ->assertSessionHas('party_duplicates', fn ($d) => $d['count'] === 1 && $d['matches'][0]['id'] === $existing->id);
        }
        $this->assertSame(1, Party::count());

        $this->actingAs($owner, 'web')->post('/app/customers', $this->payload(['confirm_duplicate' => '1']))->assertSessionHasNoErrors();
        $this->assertSame(2, Party::count());
    }

    public function test_the_warning_reaches_the_page_as_a_prop_once(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->make($shop, ['name' => 'Karim', 'phone' => '01712345678']);

        $this->actingAs($owner, 'web')->post('/app/customers', $this->payload())->assertSessionHasErrors('phone');
        $this->actingAs($owner, 'web')->get('/app/customers')->assertInertia(fn ($p) => $p->where('duplicates.count', 1)->where('duplicates.matches.0.name', 'Karim'));
        $this->actingAs($owner, 'web')->get('/app/customers')->assertInertia(fn ($p) => $p->where('duplicates', null));
    }

    public function test_editing_something_else_does_not_re_warn_about_an_existing_duplicate(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->make($shop, ['phone' => '01712345678']);
        $b = $this->make($shop, ['phone' => '01712345678', 'name' => 'B']);

        $this->actingAs($owner, 'web')->put("/app/customers/{$b->id}", $this->payload(['name' => 'B', 'phone' => '01712345678', 'notes' => 'x']))->assertSessionHasNoErrors();
        $this->assertSame('x', $b->fresh()->notes);

        $this->actingAs($owner, 'web')->put("/app/customers/{$b->id}", $this->payload(['name' => 'B', 'phone' => '01912345678']))->assertSessionHasNoErrors();
        $c = $this->make($shop, ['phone' => '01512345678', 'name' => 'C']);
        $this->actingAs($owner, 'web')->put("/app/customers/{$c->id}", $this->payload(['name' => 'C', 'phone' => '01912345678']))->assertSessionHasErrors('phone');
    }

    public function test_a_duplicate_in_another_business_is_not_a_duplicate(): void
    {
        [, $ownerA] = $this->createShopWithOwner();
        [$shopB] = $this->createShopWithOwner();
        $this->make($shopB, ['phone' => '01712345678']);

        $this->actingAs($ownerA, 'web')->post('/app/customers', $this->payload())->assertSessionHasNoErrors();
    }

    public function test_duplicate_details_are_withheld_from_someone_who_may_not_view(): void
    {
        [$shop] = $this->createShopWithOwner();
        $this->make($shop, ['name' => 'Karim', 'phone' => '01712345678']);
        $manageOnly = $this->createStaff($shop, ['customers.manage']);

        $this->actingAs($manageOnly, 'web')->post('/app/customers', $this->payload())
            ->assertSessionHasErrors('phone')
            ->assertSessionHas('party_duplicates', fn ($d) => $d['count'] === 1 && $d['matches'] === []);
    }

    // ------------------------------------------------------------------ search

    public function test_search_by_bangla_english_area_digits_case_and_wildcards(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->make($shop, ['name' => 'রহিম উদ্দিন', 'name_en' => 'Rahim Uddin', 'phone' => '+8801712345678', 'area' => 'Andarkilla']);
        $this->make($shop, ['name' => 'করিম', 'name_en' => '100% Karim_X', 'phone' => '01899999999', 'area' => 'Pahartali']);

        $count = fn (string $q) => $this->actingAs($owner, 'web')->get('/app/customers?'.http_build_query(['q' => $q]))->viewData('page')['props']['parties']['total'];

        $this->assertSame(1, $count('রহিম'));
        $this->assertSame(1, $count('RAHIM'));
        $this->assertSame(1, $count('  uddin  '));
        $this->assertSame(1, $count('andar'));
        $this->assertSame(1, $count('345678'), 'suffix of the number');
        $this->assertSame(1, $count('01712'), 'prefix/substring');
        $this->assertSame(1, $count('8801712345678'), 'other spelling of the same number');
        $this->assertSame(1, $count('০১৭১২'), 'Bangla digits');
        $this->assertSame(1, $count('100%'), 'a percent sign is literal');
        $this->assertSame(1, $count('karim_x'), 'an underscore is literal');
        $this->assertSame(1, $count('%'), 'a lone percent sign matches only the name that contains one, not everything');
        $this->assertSame(0, $count('_____'), 'underscores are not "any character"');
        $this->assertSame(2, $count(''));
    }

    public function test_status_filter_defaults_to_active_and_lists_are_sorted_and_paginated(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->make($shop, ['name' => 'B']);
        $this->make($shop, ['name' => 'A']);
        $this->make($shop, ['name' => 'Z', 'is_active' => false]);
        $get = fn (string $qs) => $this->actingAs($owner, 'web')->get('/app/customers'.$qs)->viewData('page')['props']['parties'];

        $this->assertSame(['A', 'B'], array_column($get('')['data'], 'name'));
        $this->assertSame(['Z'], array_column($get('?status=inactive')['data'], 'name'));
        $this->assertSame(['A', 'B', 'Z'], array_column($get('?status=all')['data'], 'name'));
        $this->assertSame(['A', 'B'], array_column($get('?status=bogus')['data'], 'name'));

        for ($i = 0; $i < 30; $i++) {
            $this->make($shop, ['name' => sprintf('N%02d', $i)]);
        }
        $this->assertCount(25, $get('')['data']);
        $this->assertSame(32, $get('')['total']);
        $this->assertCount(7, $get('?page=2')['data']);
    }

    // ------------------------------------------------------------------ permissions

    public function test_permission_matrix(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $party = $this->make($shop, ['phone' => '01712345678']);
        $viewer = $this->createStaff($shop, ['customers.view']);
        $manager = $this->createStaff($shop, ['customers.view', 'customers.manage']);
        $writerOnly = $this->createStaff($shop, ['customers.manage']);
        $nobody = $this->createStaff($shop, ['rates.view']);
        $inactive = $this->createStaff($shop, ['customers.view', 'customers.manage'], ['is_active' => false]);

        // read
        foreach ([$owner, $viewer, $manager] as $u) {
            $this->actingAs($u, 'web')->get('/app/customers')->assertOk();
            $this->actingAs($u, 'web')->get('/app/suppliers')->assertOk();
            $this->actingAs($u, 'web')->get("/app/customers/{$party->id}")->assertOk();
        }
        foreach ([$writerOnly, $nobody, $inactive] as $u) {
            $this->actingAs($u, 'web')->get('/app/customers')->assertForbidden();
            $this->actingAs($u, 'web')->get('/app/suppliers')->assertForbidden();
            $this->actingAs($u, 'web')->get("/app/customers/{$party->id}")->assertForbidden();
        }

        // write
        foreach ([$viewer, $nobody, $inactive] as $u) {
            $this->actingAs($u, 'web')->post('/app/customers', $this->payload(['phone' => '01812345678']))->assertForbidden();
            $this->actingAs($u, 'web')->put("/app/customers/{$party->id}", $this->payload())->assertForbidden();
            $this->actingAs($u, 'web')->patch("/app/customers/{$party->id}/toggle")->assertForbidden();
            $this->actingAs($u, 'web')->delete("/app/customers/{$party->id}")->assertForbidden();
            $this->actingAs($u, 'web')->post('/app/suppliers', $this->payload(['phone' => '01812345678']))->assertForbidden();
        }
        $this->assertSame(1, Party::count());
        $this->assertTrue($party->fresh()->is_active);

        foreach ([$owner, $manager, $writerOnly] as $i => $u) {
            $this->actingAs($u, 'web')->post('/app/customers', $this->payload(['name' => "W{$i}", 'phone' => '018123456'.(70 + $i)]))->assertSessionHasNoErrors();
        }
        $this->assertSame(4, Party::count());
    }

    public function test_the_list_carries_edit_data_only_for_someone_who_can_edit(): void
    {
        [$shop] = $this->createShopWithOwner();
        $this->make($shop, ['phone' => '01712345678', 'notes' => 'secret note', 'nid' => self::NID, 'credit_limit' => '5000']);
        $viewer = $this->createStaff($shop, ['customers.view']);
        $manager = $this->createStaff($shop, ['customers.view', 'customers.manage']);

        $v = $this->actingAs($viewer, 'web')->get('/app/customers');
        $this->assertStringNotContainsString('secret note', $v->getContent());
        $this->assertStringNotContainsString(self::NID, $v->getContent());
        $v->assertInertia(fn ($p) => $p->where('can.manage', false)->missing('parties.data.0.notes')->missing('parties.data.0.can_delete'));

        $m = $this->actingAs($manager, 'web')->get('/app/customers');
        $this->assertStringNotContainsString(self::NID, $m->getContent(), 'the NID never travels in a list');
        $m->assertInertia(fn ($p) => $p->where('can.manage', true)->where('parties.data.0.notes', 'secret note')->where('parties.data.0.has_nid', true)->where('parties.data.0.credit_limit', '5000.00')->where('parties.data.0.can_delete', true)
            ->missing('parties.data.0.shop_id')->missing('parties.data.0.phone_digits')->missing('parties.data.0.nid'));
    }

    // ------------------------------------------------------------------ tenant isolation

    public function test_another_businesss_party_is_never_reachable_in_either_direction(): void
    {
        [$shopA, $ownerA] = $this->createShopWithOwner();
        [$shopB, $ownerB] = $this->createShopWithOwner();
        $a = $this->make($shopA, ['name' => 'Alpha Customer', 'phone' => '01711111111', 'is_supplier' => true]);
        $b = $this->make($shopB, ['name' => 'Beta Customer', 'phone' => '01722222222', 'is_supplier' => true]);

        foreach ([[$ownerA, $b, $a], [$ownerB, $a, $b]] as [$me, $theirs, $mine]) {
            $this->actingAs($me, 'web')->get("/app/customers/{$theirs->id}")->assertNotFound();
            foreach (['customers', 'suppliers'] as $side) {
                $this->actingAs($me, 'web')->put("/app/{$side}/{$theirs->id}", $this->payload(['name' => 'Hacked']))->assertNotFound();
                $this->actingAs($me, 'web')->patch("/app/{$side}/{$theirs->id}/toggle", ['is_active' => false])->assertNotFound();
                $this->actingAs($me, 'web')->delete("/app/{$side}/{$theirs->id}")->assertNotFound();
            }
            $this->actingAs($me, 'web')->get("/app/customers/{$mine->id}")->assertOk();

            $names = collect($this->actingAs($me, 'web')->get('/app/customers?status=all&q='.urlencode('Customer'))->viewData('page')['props']['parties']['data'])->pluck('name')->all();
            $this->assertSame([$mine->name], $names);
            $byPhone = $this->actingAs($me, 'web')->get('/app/customers?status=all&q='.$theirs->phone)->viewData('page')['props']['parties']['total'];
            $this->assertSame(0, $byPhone);
        }

        $this->assertSame('Alpha Customer', $a->fresh()->name);
        $this->assertSame('Beta Customer', Party::withoutGlobalScopes()->find($b->id)->name);
        $this->assertTrue(Party::withoutGlobalScopes()->find($b->id)->is_active);
    }

    public function test_a_branch_sees_and_writes_the_businesss_parties(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $branch = $this->createBranch($shop);
        $party = $this->make($shop, ['name' => 'Shared']);
        $staff = $this->createStaff($branch, ['customers.view', 'customers.manage']);

        $this->actingAs($staff, 'web')->get('/app/customers')->assertInertia(fn ($p) => $p->has('parties.data', 1)->where('parties.data.0.name', 'Shared'));
        $this->actingAs($staff, 'web')->post('/app/customers', $this->payload())->assertSessionHasNoErrors();
        $this->assertSame($shop->id, Party::where('name', 'আব্দুর রহিম')->firstOrFail()->getAttributes()['shop_id'], 'stamped with the business root, not the branch');
        $this->actingAs($owner, 'web')->get('/app/customers')->assertInertia(fn ($p) => $p->has('parties.data', 2));
        $this->assertNotNull($party->fresh());
    }

    public function test_a_party_cannot_be_created_without_a_tenant(): void
    {
        Tenancy::clear();
        auth('web')->logout();
        $this->expectException(LogicException::class);
        Party::create(['name' => 'x', 'is_customer' => true]);
    }

    // ------------------------------------------------------------------ deleting vs deactivating

    private function standIn(string $table, bool $typed = false, string $column = 'party_id'): void
    {
        Schema::dropIfExists($table);
        Schema::create($table, function (Blueprint $t) use ($typed, $column) {
            $t->id();
            $t->unsignedBigInteger($column)->nullable();
            if ($typed) {
                $t->string('party_type')->nullable();
            }
        });
    }

    private const TABLES = ['journal_money_lines', 'journal_gold_lines', 'invoices', 'mortgages', 'old_gold_transactions', 'gold_issues', 'custom_orders'];

    public function test_tables_that_do_not_exist_are_skipped(): void
    {
        [$shop] = $this->createShopWithOwner();
        foreach (self::TABLES as $t) {
            Schema::dropIfExists($t);
        }
        $this->assertTrue($this->make($shop)->canBeDeleted());
    }

    public function test_a_referenced_party_cannot_be_deleted_in_any_referencing_table(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        foreach (self::TABLES as $t) {
            $this->standIn($t, str_starts_with($t, 'journal_'));
        }
        foreach (self::TABLES as $table) {
            $typed = str_starts_with($table, 'journal_');
            $used = $this->make($shop, ['name' => "used-{$table}"]);
            $free = $this->make($shop, ['name' => "free-{$table}"]);
            DB::table($table)->insert(['party_id' => $used->id] + ($typed ? ['party_type' => 'customer'] : []));

            $this->assertFalse($used->canBeDeleted(), $table);
            $this->assertTrue($free->canBeDeleted(), $table);

            $this->actingAs($owner, 'web')->delete("/app/customers/{$used->id}")->assertStatus(422);
            $this->assertNotNull(Party::find($used->id), "{$table}: still there");
            $this->actingAs($owner, 'web')->patch("/app/customers/{$used->id}/toggle", ['is_active' => false])->assertSessionHasNoErrors();
            $this->assertFalse($used->fresh()->is_active, 'deactivated instead');
            $this->actingAs($owner, 'web')->delete("/app/customers/{$free->id}")->assertRedirect();
            $this->assertNull(Party::find($free->id));
        }
    }

    public function test_a_ledger_line_of_another_party_type_does_not_block_deletion(): void
    {
        [$shop] = $this->createShopWithOwner();
        $this->standIn('journal_money_lines', true);
        $p = $this->make($shop);
        DB::table('journal_money_lines')->insert(['party_id' => $p->id, 'party_type' => 'employee']);

        $this->assertTrue($p->canBeDeleted());
    }

    public function test_a_referencing_table_without_the_expected_column_fails_closed(): void
    {
        [$shop] = $this->createShopWithOwner();
        $this->standIn('invoices', false, 'customer_id');

        $this->assertFalse($this->make($shop)->canBeDeleted());
    }

    public function test_the_list_marks_which_rows_can_be_deleted(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->standIn('invoices');
        $used = $this->make($shop, ['name' => 'A used']);
        $this->make($shop, ['name' => 'B free']);
        DB::table('invoices')->insert(['party_id' => $used->id]);

        $this->actingAs($owner, 'web')->get('/app/customers')->assertInertia(fn ($p) => $p->where('parties.data.0.can_delete', false)->where('parties.data.1.can_delete', true));
    }

    // ------------------------------------------------------------------ NID

    public function test_the_nid_is_encrypted_at_rest_masked_for_viewers_and_never_audited(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $this->actingAs($owner, 'web')->post('/app/customers', $this->payload(['nid' => self::NID, 'phone' => '01712345678']))->assertSessionHasNoErrors();
        $party = Party::firstOrFail();

        $raw = DB::table('parties')->value('nid');
        $this->assertNotSame(self::NID, $raw);
        $this->assertStringNotContainsString(self::NID, $raw);
        $this->assertSame(self::NID, Crypt::decryptString($raw));
        $this->assertSame('••••6789', $party->masked_nid);
        $this->assertStringNotContainsString(self::NID, json_encode($party->toArray()), 'hidden from serialisation');

        $viewer = $this->createStaff($shop, ['customers.view']);
        $manager = $this->createStaff($shop, ['customers.view', 'customers.manage']);

        $v = $this->actingAs($viewer, 'web')->get("/app/customers/{$party->id}");
        $this->assertStringNotContainsString(self::NID, $v->getContent());
        $v->assertInertia(fn ($p) => $p->where('party.nid', '••••6789')->where('can.manage', false));
        $this->actingAs($manager, 'web')->get("/app/customers/{$party->id}")->assertInertia(fn ($p) => $p->where('party.nid', self::NID));

        $this->actingAs($owner, 'web')->put("/app/customers/{$party->id}", $this->payload(['nid' => '5550123456789']))->assertSessionHasNoErrors();
        foreach (DB::table('audit_logs')->get() as $row) {
            $json = json_encode($row);
            foreach ([self::NID, '5550123456789', '01712345678', '1712345678'] as $secret) {
                $this->assertStringNotContainsString($secret, $json);
            }
        }
    }

    public function test_a_blank_nid_keeps_it_and_clear_nid_removes_it(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();
        $party = $this->make($shop, ['nid' => self::NID, 'phone' => '01712345678']);

        $this->actingAs($owner, 'web')->put("/app/customers/{$party->id}", $this->payload(['nid' => '', 'notes' => 'n']))->assertSessionHasNoErrors();
        $this->assertSame(self::NID, $party->fresh()->nid);

        $this->actingAs($owner, 'web')->put("/app/customers/{$party->id}", $this->payload(['clear_nid' => true]))->assertSessionHasNoErrors();
        $this->assertNull($party->fresh()->nid);
        $this->assertNull(DB::table('parties')->value('nid'));
    }

    public function test_a_failed_validation_does_not_flash_the_nid_into_the_session(): void
    {
        [, $owner] = $this->createShopWithOwner();

        $this->actingAs($owner, 'web')->post('/app/customers', $this->payload(['nid' => self::NID, 'email' => 'bad']))
            ->assertSessionHasErrors('email')->assertSessionMissing('_old_input');
    }

    // ------------------------------------------------------------------ audit & atomicity

    public function test_every_write_is_audited_with_names_only_and_sensitive_flags(): void
    {
        [$shop, $owner] = $this->createShopWithOwner();

        $this->actingAs($owner, 'web')->post('/app/customers', $this->payload())->assertSessionHasNoErrors();
        $party = Party::firstOrFail();
        $create = $this->audit('party.create')->first();
        $this->assertSame(0, (int) $create->sensitive);
        $this->assertSame(Party::class, $create->subject_type);
        $this->assertSame($party->id, (int) $create->subject_id);
        $this->assertSame($party->id, json_decode($create->meta, true)['party_id']);

        $this->actingAs($owner, 'web')->put("/app/customers/{$party->id}", $this->payload(['notes' => 'hello']))->assertSessionHasNoErrors();
        $u1 = $this->audit('party.update')->last();
        $this->assertSame(['notes'], json_decode($u1->meta, true)['fields']);
        $this->assertSame(0, (int) $u1->sensitive);

        $this->actingAs($owner, 'web')->put("/app/customers/{$party->id}", $this->payload(['notes' => 'hello', 'credit_limit' => '1000']))->assertSessionHasNoErrors();
        $this->assertSame(1, (int) $this->audit('party.update')->last()->sensitive);

        $this->actingAs($owner, 'web')->put("/app/customers/{$party->id}", $this->payload(['notes' => 'hello', 'credit_limit' => '1000', 'nid' => self::NID]))->assertSessionHasNoErrors();
        $this->assertSame(1, (int) $this->audit('party.update')->last()->sensitive);
        $this->assertCount(3, $this->audit('party.update'));

        // nothing changed: no new row
        $this->actingAs($owner, 'web')->put("/app/customers/{$party->id}", $this->payload(['notes' => 'hello', 'credit_limit' => '1000']))->assertSessionHasNoErrors();
        $this->assertCount(3, $this->audit('party.update'));

        $this->actingAs($owner, 'web')->patch("/app/customers/{$party->id}/toggle", ['is_active' => false])->assertSessionHasNoErrors();
        $this->actingAs($owner, 'web')->patch("/app/customers/{$party->id}/toggle", ['is_active' => false]); // repeat: no-op
        $this->assertCount(1, $this->audit('party.toggle'));
        $this->assertFalse($party->fresh()->is_active);
        $this->actingAs($owner, 'web')->patch("/app/customers/{$party->id}/toggle")->assertSessionHasNoErrors(); // flips back
        $this->assertTrue($party->fresh()->is_active);

        $this->actingAs($owner, 'web')->delete("/app/customers/{$party->id}")->assertRedirect();
        $this->assertCount(1, $this->audit('party.delete'));
        $this->assertNull(Party::find($party->id));
    }

    public function test_the_party_and_its_audit_row_are_one_transaction(): void
    {
        [, $owner] = $this->createShopWithOwner();
        DB::unprepared("CREATE TRIGGER fail_party_audit BEFORE INSERT ON audit_logs WHEN NEW.action = 'party.create' BEGIN SELECT RAISE(ABORT, 'boom'); END");
        $this->withoutExceptionHandling();

        try {
            $this->actingAs($owner, 'web')->post('/app/customers', $this->payload());
            $this->fail('the audit failure should have propagated');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('boom', $e->getMessage());
        }

        $this->assertSame(0, Party::withoutGlobalScopes()->count(), 'no party without its audit row');
    }
}
