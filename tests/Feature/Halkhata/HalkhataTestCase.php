<?php

namespace Tests\Feature\Halkhata;

use App\Models\Party;
use App\Models\User;
use App\Models\WhatsappCredential;
use App\Support\Tenancy;
use Tests\Feature\Reports\ReportsTestCase;

/**
 * Halkhata fixtures: real invoices and real ledger openings through the real services / HTTP, read back through the
 * Halkhata controller. The VAT invoice (ReportsTestCase) leaves its customer owing exactly 40,849.50.
 */
abstract class HalkhataTestCase extends ReportsTestCase
{
    protected function props(string $url = '/app/halkhata', ?User $as = null): array
    {
        $res = $this->page($url, $as);
        $res->assertOk();

        return $res->viewData('page')['props'];
    }

    protected function web(?User $as = null)
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        Tenancy::clear();

        return $this->actingAs($as ?? $this->owner, 'web');
    }

    protected function row(array $props, int $partyId): ?array
    {
        foreach ($props['dues'] as $r) {
            if ($r['party_id'] === $partyId) {
                return $r;
            }
        }

        return null;
    }

    protected function openingMoney(Party $p, string $amount): void
    {
        $this->web()->post("/app/ledger/{$p->id}/opening", ['kind' => 'money', 'side' => 'owes_shop', 'amount' => $amount, 'date' => $this->today()])->assertSessionHasNoErrors();
    }

    protected function openingGold(Party $p, string $weight): void
    {
        $this->web()->post("/app/ledger/{$p->id}/opening", ['kind' => 'gold', 'side' => 'owes_shop', 'purity_id' => $this->purityId($this->shop, '22K'), 'weight' => $weight, 'date' => $this->today()])->assertSessionHasNoErrors();
    }

    protected function connectWhatsapp(string $token = 'EAAG-secret-token-123'): WhatsappCredential
    {
        return WhatsappCredential::withoutGlobalScopes()->create([
            'shop_id' => $this->shop->id,
            'credentials' => ['phone_number_id' => '109876543210', 'access_token' => $token, 'waba_id' => null],
            'is_active' => true,
        ]);
    }

    protected function msg(array $over = []): array
    {
        return $over + ['purpose' => 'reminder', 'template_key' => 'default', 'template' => __('halkhata.template.reminder', [], 'bn'), 'lang' => 'bn', 'channel' => 'wa_link'];
    }
}
