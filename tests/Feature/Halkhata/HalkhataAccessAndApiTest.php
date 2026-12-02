<?php

namespace Tests\Feature\Halkhata;

use App\Models\CustomerMessage;
use App\Models\Party;
use App\Models\WhatsappCredential;
use App\Support\Tenancy;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class HalkhataAccessAndApiTest extends HalkhataTestCase
{
    public function test_permissions(): void
    {
        $p = $this->customer(['phone' => '01711000111']);
        $this->openingMoney($p, '10');
        $this->connectWhatsapp();
        $none = $this->createStaff($this->shop, ['ledger.view']);
        $collector = $this->createStaff($this->shop, ['ledger.collect']);
        $sender = $this->createStaff($this->shop, ['ledger.collect', 'messages.send']);
        $send = ['party_ids' => [$p->id], 'confirm' => true] + $this->msg();

        $this->page('/app/halkhata', $none)->assertForbidden();
        $this->web($none)->postJson('/app/halkhata/messages', $this->msg(['party_id' => $p->id]))->assertForbidden();
        $this->web($none)->post('/app/halkhata/send', $send)->assertForbidden();

        $this->assertFalse($this->props('/app/halkhata', $collector)['api']['can_send']);
        $this->web($collector)->postJson('/app/halkhata/messages', $this->msg(['party_id' => $p->id]))->assertOk();
        Http::fake();
        $this->web($collector)->post('/app/halkhata/send', $send)->assertForbidden();
        Http::assertNothingSent();

        $this->assertTrue($this->props('/app/halkhata', $sender)['api']['can_send']);

        // the WhatsApp credentials page and the template CRUD are owner-only
        foreach ([$collector, $sender] as $staff) {
            $this->page('/app/whatsapp-business', $staff)->assertForbidden();
            $this->web($staff)->post('/app/whatsapp-templates', ['label' => 'x', 'send_type' => 'text', 'message' => 'y'])->assertForbidden();
        }
    }

    public function test_branch_staff_see_only_their_branch_and_the_owner_may_choose(): void
    {
        $branch = $this->createBranch($this->shop, ['name' => 'Branch B']);
        $this->approveRates($this->owner, $this->shop, ['22K' => '118000', '21K' => '112000'], $branch);
        $main = $this->customer(['name' => 'Main debtor']);
        $this->vatInvoice($main);                                                     // owes 40,849.50 at the main shop
        $staff = $this->createStaff($branch, ['ledger.collect', 'pos.sell', 'sales.credit']);
        $local = $this->customer(['name' => 'Branch debtor']);
        $this->issue(['items' => [['item_id' => $this->piece21(at: $branch)->id]], 'party_id' => $local->id, 'payments' => $this->cash('60000')], $staff, $branch);

        $mine = $this->props('/app/halkhata', $staff);
        $this->assertSame([$local->id], array_column($mine['dues'], 'party_id'));
        // 62,766.40 + 5 % VAT (left on by vatInvoice) = 65,904.72, rounded to 10 = 65,900.00; paid 60,000.00
        $this->assertSame('5900.00', $mine['dues'][0]['money_due']);
        $this->assertSame([], $mine['branches']);
        $this->page("/app/halkhata?branch={$this->shop->id}", $staff)->assertForbidden();

        $this->assertSame([$main->id, $local->id], array_column($this->props()['dues'], 'party_id'));
        $this->assertSame([$main->id], array_column($this->props("/app/halkhata?branch={$this->shop->id}")['dues'], 'party_id'));
        $this->assertSame([$local->id], array_column($this->props("/app/halkhata?branch={$branch->id}")['dues'], 'party_id'));
    }

    public function test_businesses_are_isolated_both_ways(): void
    {
        $ours = $this->customer(['name' => 'Ours', 'phone' => '01711000111']);
        $this->openingMoney($ours, '100');
        $this->web()->postJson('/app/halkhata/messages', $this->msg(['party_id' => $ours->id]))->assertOk();

        [$other, $otherOwner] = $this->salesBusiness();
        Tenancy::set($other->id);
        $theirs = Party::create(['name' => 'Theirs', 'phone' => '01811000222', 'is_customer' => true, 'is_active' => true]);
        Tenancy::clear();
        $this->web($otherOwner)->post("/app/ledger/{$theirs->id}/opening", ['kind' => 'money', 'side' => 'owes_shop', 'amount' => '200', 'date' => $this->today()])->assertSessionHasNoErrors();
        $this->web($otherOwner)->postJson('/app/halkhata/messages', $this->msg(['party_id' => $theirs->id]))->assertOk();

        $t = $this->props('/app/halkhata', $otherOwner);
        $this->assertSame([$theirs->id], array_column($t['dues'], 'party_id'));
        $this->assertSame(['Theirs'], array_column($t['recent'], 'party'));
        $this->web($otherOwner)->postJson('/app/halkhata/messages', $this->msg(['party_id' => $ours->id]))->assertNotFound();
        $this->page("/app/halkhata?branch={$this->shop->id}", $otherOwner)->assertNotFound();

        $o = $this->props();
        $this->assertSame([$ours->id], array_column($o['dues'], 'party_id'));
        $this->assertSame(['Ours'], array_column($o['recent'], 'party'));
        $this->web()->postJson('/app/halkhata/messages', $this->msg(['party_id' => $theirs->id]))->assertNotFound();
        $this->page("/app/halkhata?branch={$other->id}")->assertNotFound();
        // their credentials are not ours
        WhatsappCredential::withoutGlobalScopes()->create(['shop_id' => $other->id, 'credentials' => ['phone_number_id' => '1', 'access_token' => 't'], 'is_active' => true]);
        $this->assertFalse($this->props()['api']['available']);
    }

    public function test_api_send_is_explicit_confirmed_logged_and_uses_the_shops_own_credentials(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.ABC']]], 200)]);
        $this->shop->forceFill(['name' => 'রহমান জুয়েলার্স'])->save();
        $this->connectWhatsapp('EAAG-secret-token-123');
        $a = $this->customer(['name' => 'রহিমা', 'phone' => '01711000111']);
        $this->openingMoney($a, '1500');
        $nophone = $this->customer(['name' => 'No phone', 'phone' => null]);
        $this->openingMoney($nophone, '20');
        $send = ['party_ids' => [$a->id, $nophone->id]] + $this->msg(['template' => '{name}: {due} ({shop})']);

        // without the explicit confirmation nothing goes out
        $this->web()->post('/app/halkhata/send', $send)->assertSessionHasErrors('confirm');
        Http::assertNothingSent();
        $this->assertSame(0, CustomerMessage::withoutGlobalScopes()->count());

        $this->web()->post('/app/halkhata/send', $send + ['confirm' => true])->assertSessionHasNoErrors()->assertSessionHas('error');
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://graph.facebook.com/v20.0/109876543210/messages'
            && $r->hasHeader('Authorization', 'Bearer EAAG-secret-token-123')
            && $r['to'] === '8801711000111' && $r['type'] === 'text' && $r['text']['body'] === 'রহিমা: ৳১,৫০০.০০ (রহমান জুয়েলার্স)');

        $rows = CustomerMessage::withoutGlobalScopes()->orderBy('id')->get();
        $this->assertSame([['whatsapp_api', 'sent', 'wamid.ABC', 'রহিমা: ৳১,৫০০.০০ (রহমান জুয়েলার্স)'], ['whatsapp_api', 'failed', null, 'No phone: ৳২০.০০ (রহমান জুয়েলার্স)']],
            $rows->map(fn ($m) => [$m->channel, $m->status, $m->provider_message_id, $m->text])->all());
        $this->assertNotNull($rows[1]->error);
    }

    public function test_a_failed_api_send_is_logged_without_leaking_the_token(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Re-engagement message', 'code' => 131047]], 400)]);
        Log::spy();
        $this->connectWhatsapp('EAAG-secret-token-123');
        $a = $this->customer(['phone' => '01711000111']);
        $this->openingMoney($a, '10');

        $this->web()->post('/app/halkhata/send', ['party_ids' => [$a->id], 'confirm' => true] + $this->msg())->assertSessionHasNoErrors();
        $m = CustomerMessage::withoutGlobalScopes()->sole();
        $this->assertSame(['failed', 'Re-engagement message'], [$m->status, $m->error]);

        Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx = []) => ! str_contains($msg.json_encode($ctx), 'EAAG-secret'));
        $this->assertStringNotContainsString('EAAG-secret', json_encode(CustomerMessage::withoutGlobalScopes()->get()->toArray()));
    }

    public function test_api_send_needs_active_credentials_and_is_rate_limited(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'w']]], 200)]);
        $a = $this->customer(['phone' => '01711000111']);
        $this->openingMoney($a, '10');
        $send = ['party_ids' => [$a->id], 'confirm' => true] + $this->msg();

        $this->web()->post('/app/halkhata/send', $send)->assertSessionHasErrors('party_ids');
        $c = $this->connectWhatsapp();
        $c->update(['is_active' => false]);
        $this->web()->post('/app/halkhata/send', $send)->assertSessionHasErrors('party_ids');
        Http::assertNothingSent();

        $c->update(['is_active' => true]);
        $codes = [];
        for ($i = 0; $i < 9; $i++) {
            $codes[] = $this->web()->post('/app/halkhata/send', $send)->status();
        }
        $this->assertSame(429, end($codes));                 // 10 per minute, two already used above
        $this->assertSame(7, CustomerMessage::withoutGlobalScopes()->where('status', 'sent')->count());
    }

    public function test_secrets_never_reach_page_props(): void
    {
        $this->connectWhatsapp('EAAG-secret-token-123');
        $this->customer(['phone' => '01711000111', 'nid' => '1234567890123']);
        foreach (['/app/halkhata', '/app/whatsapp-business'] as $url) {
            $json = json_encode($this->page($url)->assertOk()->viewData('page'));
            $this->assertStringNotContainsString('EAAG-secret', $json, $url);
            $this->assertStringNotContainsString('access_token', $json, $url);
            $this->assertStringNotContainsString('1234567890123', $json, $url);
        }
    }
}
