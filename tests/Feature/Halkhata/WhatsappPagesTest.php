<?php

namespace Tests\Feature\Halkhata;

use App\Models\WhatsappCredential;
use App\Models\WhatsappMessageTemplate;

/** The WhatsApp Business settings page (credentials + saved templates), rebuilt as an Inertia page. */
class WhatsappPagesTest extends HalkhataTestCase
{
    public function test_the_page_renders_with_a_masked_summary_and_the_templates(): void
    {
        $res = $this->page('/app/whatsapp-business');
        $res->assertOk();
        $page = $res->viewData('page');
        $this->assertSame('App/Settings/Whatsapp', $page['component']);
        $this->assertNull($page['props']['configured']);

        $this->web()->post('/app/whatsapp-business', ['phone_number_id' => '109876543210', 'access_token' => 'EAAG-secret-token-123'])->assertSessionHasNoErrors();
        $this->web()->post('/app/whatsapp-templates', ['label' => 'বকেয়া', 'send_type' => 'text', 'message' => 'প্রিয় {name}'])->assertSessionHasNoErrors();
        $this->web()->post('/app/whatsapp-templates', ['label' => 'Meta', 'send_type' => 'template', 'template_name' => 'due_reminder', 'language_code' => 'bn'])->assertSessionHasNoErrors();

        $props = $this->page('/app/whatsapp-business')->viewData('page')['props'];
        $this->assertSame(['is_active' => true, 'masked_summary' => '1098••••••••'], $props['configured']);
        $this->assertSame(['Meta', 'বকেয়া'], array_column($props['templates'], 'label'));
        $this->assertSame('EAAG-secret-token-123', WhatsappCredential::withoutGlobalScopes()->sole()->credentials['access_token']);

        // a text template is offered on the halkhata screen; a Meta template is not (it has no text to put in a link)
        $this->assertSame(['বকেয়া'], array_column($this->props()['customTemplates'], 'label'));
    }

    public function test_template_update_and_delete_and_toggle(): void
    {
        $this->web()->post('/app/whatsapp-templates', ['label' => 'A', 'send_type' => 'text', 'message' => 'x'])->assertSessionHasNoErrors();
        $t = WhatsappMessageTemplate::withoutGlobalScopes()->sole();
        $this->web()->put("/app/whatsapp-templates/{$t->id}", ['label' => 'B', 'send_type' => 'text', 'message' => 'y'])->assertSessionHasNoErrors();
        $this->assertSame(['B', 'y'], [$t->fresh()->label, $t->fresh()->message]);
        $this->web()->post('/app/whatsapp-templates', ['label' => 'C', 'send_type' => 'text'])->assertSessionHasErrors('message');
        $this->web()->delete("/app/whatsapp-templates/{$t->id}")->assertSessionHasNoErrors();
        $this->assertSame(0, WhatsappMessageTemplate::withoutGlobalScopes()->count());

        $this->connectWhatsapp();
        $this->web()->patch('/app/whatsapp-business/toggle', ['is_active' => false])->assertSessionHasNoErrors();
        $this->assertFalse($this->page('/app/whatsapp-business')->viewData('page')['props']['configured']['is_active']);
        $this->assertFalse($this->props()['api']['available']);
    }

    public function test_another_business_cannot_touch_our_templates(): void
    {
        $this->web()->post('/app/whatsapp-templates', ['label' => 'Ours', 'send_type' => 'text', 'message' => 'x'])->assertSessionHasNoErrors();
        $t = WhatsappMessageTemplate::withoutGlobalScopes()->sole();
        [, $otherOwner] = $this->salesBusiness();
        $this->web($otherOwner)->put("/app/whatsapp-templates/{$t->id}", ['label' => 'Hacked', 'send_type' => 'text', 'message' => 'y'])->assertNotFound();
        $this->web($otherOwner)->delete("/app/whatsapp-templates/{$t->id}")->assertNotFound();
        $this->assertSame([], $this->page('/app/whatsapp-business', $otherOwner)->viewData('page')['props']['templates']);
        $this->assertSame('Ours', $t->fresh()->label);
    }
}
