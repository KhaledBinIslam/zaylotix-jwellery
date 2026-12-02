<?php

namespace Tests\Feature\Halkhata;

use App\Models\CustomerMessage;
use App\Support\Accounting\PartyRef;
use App\Support\Halkhata\Halkhata;
use App\Support\Math\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class HalkhataDuesAndMessagesTest extends HalkhataTestCase
{
    public function test_dues_are_exact_strings_identical_to_the_ledger(): void
    {
        $a = $this->customer(['name' => 'রহিমা বেগম', 'phone' => '01711000111']);
        $this->vatInvoice($a);
        $b = $this->customer(['name' => 'Karim', 'phone' => '01811000222']);
        $this->openingMoney($b, '9000.05');
        $this->openingGold($b, '2.000');
        $clear = $this->customer(['name' => 'Paid Up']);

        $props = $this->props();
        $ra = $this->row($props, $a->id);
        $rb = $this->row($props, $b->id);

        $this->assertSame('40849.50', $ra['money_due']);
        $this->assertSame('0.00000', $ra['gold_due_fine']);
        $this->assertSame('9000.05', $rb['money_due']);
        $this->assertNull($this->row($props, $clear->id));

        // gold: the ledger's own fine balance on the customer gold-due account, digit for digit
        $fine = Decimal::zero();
        foreach ($this->ledger()->partyBalances(PartyRef::customer($b->id))->gold as $g) {
            if ($g->account->key() === $this->acc('customer_gold_due')->key()) {
                $fine = $fine->add($g->balanceFine());
            }
        }
        $this->assertTrue($fine->isPositive());
        $this->assertSame($fine->toScale(5), $rb['gold_due_fine']);
        $this->assertSame($this->ledger()->partyBalances(PartyRef::customer($a->id))->moneyBalance($this->acc('accounts_receivable'))->toScale(2), $ra['money_due']);

        // the text a reminder will carry
        $this->assertSame('৳৪০,৮৪৯.৫০', $ra['due_text']['bn']);
        $this->assertSame('৳40,849.50', $ra['due_text']['en']);
        $g = rtrim(rtrim($fine->toScale(5), '0'), '.');
        $this->assertSame("৳9,000.05 and {$g} g fine gold", $rb['due_text']['en']);
        $this->assertSame('8801711000111', $ra['wa_phone']);
        $this->assertSame([$a->id, $b->id], array_column($props['dues'], 'party_id'));  // by amount, largest first
    }

    public function test_sort_by_age_and_minimum_due_filter(): void
    {
        $old = $this->customer(['name' => 'Old']);
        $this->web()->post("/app/ledger/{$old->id}/opening", ['kind' => 'money', 'side' => 'owes_shop', 'amount' => '100', 'date' => $this->daysAgo(200)])->assertSessionHasNoErrors();
        $big = $this->customer(['name' => 'Big']);
        $this->openingMoney($big, '50000');

        $this->assertSame([$big->id, $old->id], array_column($this->props()['dues'], 'party_id'));
        $byAge = $this->props('/app/halkhata?sort=age')['dues'];
        $this->assertSame([$old->id, $big->id], array_column($byAge, 'party_id'));
        $this->assertSame(200, $byAge[0]['age_days']);
        $this->assertSame([$big->id], array_column($this->props('/app/halkhata?min_due=100.01')['dues'], 'party_id'));
        $this->assertSame([$big->id, $old->id], array_column($this->props('/app/halkhata?min_due=100')['dues'], 'party_id'));
        $this->page('/app/halkhata?min_due=abc')->assertSessionHasErrors('min_due');
    }

    public function test_opening_the_page_never_sends_anything(): void
    {
        Http::fake();
        $this->connectWhatsapp();
        $a = $this->customer(['phone' => '01711000111']);
        $this->openingMoney($a, '500');
        $b = $this->customer(['phone' => '01711000112', 'birthday' => now('Asia/Dhaka')->addDays(2)->subYears(30)->format('Y-m-d')]);

        $props = $this->props();
        $this->assertTrue($props['api']['available']);
        $this->assertCount(1, $props['dues']);
        $this->assertCount(1, $props['occasions']);

        Http::assertNothingSent();
        $this->assertSame(0, CustomerMessage::withoutGlobalScopes()->count());
    }

    public function test_wa_link_is_built_from_the_template_with_bangla_text_encoded_and_the_number_normalised(): void
    {
        Http::fake();
        $this->shop->forceFill(['name' => 'রহমান জুয়েলার্স', 'name_en' => 'Rahman Jewellers'])->save();
        $p = $this->customer(['name' => 'রহিমা বেগম', 'phone' => '+880 1711-000111']);
        $this->openingMoney($p, '1234567.5');

        $res = $this->web()->postJson('/app/halkhata/messages', $this->msg(['party_id' => $p->id, 'template' => 'প্রিয় {name}, বকেয়া {due} — {shop} & ধন্যবাদ?']));
        $res->assertOk();

        $text = 'প্রিয় রহিমা বেগম, বকেয়া ৳১২,৩৪,৫৬৭.৫০ — রহমান জুয়েলার্স & ধন্যবাদ?';
        $this->assertSame($text, $res->json('text'));
        $link = $res->json('wa_link');
        $this->assertSame('https://wa.me/8801711000111?text='.rawurlencode($text), $link);
        $this->assertStringContainsString('%E0%A6%AA%E0%A7%8D%E0%A6%B0', $link);       // "প্র" percent-encoded UTF-8
        $this->assertStringContainsString('%20%26%20', $link);                           // " & " cannot break the query
        $this->assertDoesNotMatchRegularExpression('/[\x{0980}-\x{09FF}\s]/u', $link);   // no raw Bangla, no spaces
        $this->assertSame($text, rawurldecode(substr($link, strlen('https://wa.me/8801711000111?text='))));

        // the record: exact text snapshot, channel, who, status — and still nothing went out by itself
        $m = CustomerMessage::withoutGlobalScopes()->sole();
        $this->assertSame([$p->id, 'wa_link', 'reminder', 'default', $text, '8801711000111', 'opened', $this->owner->id],
            [(int) $m->party_id, $m->channel, $m->purpose, $m->template_key, $m->text, $m->phone, $m->status, (int) $m->sent_by]);
        Http::assertNothingSent();

        // the list now shows when this customer was last reminded
        $this->assertSame('wa_link', $this->row($this->props(), $p->id)['last_message']['channel']);
    }

    public function test_phone_spellings_normalise_and_invalid_numbers_are_refused(): void
    {
        $this->assertSame('8801711000111', Halkhata::waPhone('01711000111'));
        $this->assertSame('8801711000111', Halkhata::waPhone('০১৭১১-০০০১১১'));
        $this->assertSame('8801711000111', Halkhata::waPhone('8801711000111'));
        $this->assertNull(Halkhata::waPhone('01211000111'));
        $this->assertNull(Halkhata::waPhone('12345'));
        $this->assertNull(Halkhata::waPhone(null));

        $p = $this->customer(['phone' => null]);
        $this->openingMoney($p, '10');
        $this->web()->postJson('/app/halkhata/messages', $this->msg(['party_id' => $p->id]))->assertStatus(422)->assertJsonValidationErrors('party_id');
        // copying the text needs no phone
        $this->web()->postJson('/app/halkhata/messages', $this->msg(['party_id' => $p->id, 'channel' => 'copied']))->assertOk()->assertJsonPath('wa_link', null);
        $this->assertSame(['copied'], CustomerMessage::withoutGlobalScopes()->pluck('status')->all());
    }

    public function test_template_keys_are_validated_and_english_messages_use_the_english_shop_name(): void
    {
        $this->shop->forceFill(['name' => 'রহমান জুয়েলার্স', 'name_en' => 'Rahman Jewellers'])->save();
        $p = $this->customer(['name' => 'Karim', 'phone' => '01711000111']);
        $this->openingMoney($p, '700');
        $this->web()->postJson('/app/halkhata/messages', $this->msg(['party_id' => $p->id, 'template_key' => 'custom:999']))->assertStatus(422)->assertJsonValidationErrors('template_key');
        $this->web()->postJson('/app/halkhata/messages', $this->msg(['party_id' => $p->id, 'channel' => 'sms']))->assertStatus(422);
        $res = $this->web()->postJson('/app/halkhata/messages', $this->msg(['party_id' => $p->id, 'lang' => 'en', 'template_key' => 'edited', 'template' => '{name}: {due} @ {shop} {unknown}']))->assertOk();
        $this->assertSame('Karim: ৳700.00 @ Rahman Jewellers {unknown}', $res->json('text'));
    }

    public function test_the_reminder_log_is_append_only(): void
    {
        $p = $this->customer(['phone' => '01711000111']);
        $this->openingMoney($p, '10');
        $this->web()->postJson('/app/halkhata/messages', $this->msg(['party_id' => $p->id]))->assertOk();
        $m = CustomerMessage::withoutGlobalScopes()->sole();

        foreach ([
            fn () => DB::table('customer_messages')->where('id', $m->id)->update(['text' => 'rewritten']),
            fn () => DB::table('customer_messages')->where('id', $m->id)->delete(),
            fn () => $m->update(['status' => 'sent']),
            fn () => $m->delete(),
        ] as $i => $attempt) {
            try {
                $attempt();
                $this->fail("attempt {$i} changed an append-only row");
            } catch (\Throwable $e) {
                $this->assertMatchesRegularExpression('/append-only/', $e->getMessage());
            }
        }
        $this->assertSame($m->text, DB::table('customer_messages')->where('id', $m->id)->value('text'));
    }

    public function test_occasions_list_the_next_thirty_days_only(): void
    {
        $now = now('Asia/Dhaka');
        $in5 = $this->customer(['name' => 'Soon', 'birthday' => $now->copy()->addDays(5)->subYears(25)->format('Y-m-d')]);
        $today = $this->customer(['name' => 'Today', 'anniversary' => $now->copy()->subYears(3)->format('Y-m-d')]);
        $this->customer(['name' => 'Far', 'birthday' => $now->copy()->addDays(31)->subYears(25)->format('Y-m-d')]);
        $this->customer(['name' => 'Yesterday', 'birthday' => $now->copy()->subDay()->subYears(25)->format('Y-m-d')]);
        $this->customer(['name' => 'Inactive', 'is_active' => false, 'birthday' => $now->copy()->addDay()->subYears(25)->format('Y-m-d')]);

        $occ = $this->props()['occasions'];
        $this->assertSame([[$today->id, 'anniversary', 0], [$in5->id, 'birthday', 5]], array_map(fn ($o) => [$o['party_id'], $o['kind'], $o['days_until']], $occ));
    }
}
