<?php

namespace Tests\Feature\Tools;

use Tests\Feature\Halkhata\HalkhataTestCase;

/**
 * DEVELOPER TOOL, skipped unless INERTIA_FIXTURES is set. Opens the Halkhata page and the WhatsApp Business settings
 * page through the real controllers (real invoice dues, a gold opening, a birthday, a recorded reminder, saved
 * templates, connected credentials) and writes each Inertia page object as JSON, so
 * resources/js/__tests__/appHalkhataFromControllerProps.test.js renders the REAL Vue pages with exactly those props.
 *
 *   (PowerShell, D:\jwellery)  $env:INERTIA_FIXTURES='<folder>'; npx vitest run appHalkhataFromControllerProps
 */
class DumpHalkhataPropsTest extends HalkhataTestCase
{
    public function test_dump_halkhata_page_props(): void
    {
        $dir = getenv('INERTIA_FIXTURES');
        if (! $dir) {
            $this->markTestSkipped('Developer tool: set INERTIA_FIXTURES to a folder to dump page props.');
        }
        @mkdir($dir, 0777, true);

        $this->shop->forceFill(['name' => 'রহমান জুয়েলার্স', 'name_en' => 'Rahman Jewellers'])->save();
        $this->createBranch($this->shop, ['name' => 'মিরপুর শাখা']);
        $a = $this->customer(['name' => 'রহিমা বেগম', 'phone' => '01711000111']);
        $this->vatInvoice($a);
        $b = $this->customer(['name' => 'করিম উদ্দিন', 'phone' => '01811000222', 'birthday' => now('Asia/Dhaka')->addDays(3)->subYears(40)->format('Y-m-d')]);
        $this->openingGold($b, '2.000');
        $this->connectWhatsapp();
        $this->web()->post('/app/whatsapp-templates', ['label' => 'ঈদ বার্তা', 'send_type' => 'text', 'message' => 'প্রিয় {name}, ঈদ মোবারক! — {shop}'])->assertSessionHasNoErrors();
        $this->web()->post('/app/whatsapp-templates', ['label' => 'Meta due', 'send_type' => 'template', 'template_name' => 'due_reminder', 'language_code' => 'bn'])->assertSessionHasNoErrors();
        $this->web()->postJson('/app/halkhata/messages', $this->msg(['party_id' => $a->id]))->assertOk();

        // what the SERVER renders for a tricky template (Bangla, & ? ! ( ) and a gold due), for the client-parity check
        $template = 'প্রিয় {name}! বকেয়া: {due} (দোকান: {shop}) & ধন্যবাদ? *';
        $parity = [];
        foreach ([[$a, 'bn'], [$b, 'en']] as [$p, $lang]) {
            $r = $this->web()->postJson('/app/halkhata/messages', $this->msg(['party_id' => $p->id, 'channel' => 'copied', 'template_key' => 'edited', 'template' => $template, 'lang' => $lang]))->assertOk();
            $parity[] = ['party_id' => $p->id, 'lang' => $lang, 'template' => $template, 'text' => $r->json('text'), 'wa_link' => $r->json('wa_link')];
        }
        file_put_contents("{$dir}/Halkhata_Parity.json", json_encode($parity, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        $pages = ['App_Halkhata_Index' => '/app/halkhata', 'App_Settings_Whatsapp' => '/app/whatsapp-business'];
        foreach ($pages as $name => $url) {
            $response = $this->page($url);
            $response->assertOk();
            file_put_contents("{$dir}/{$name}.json", json_encode($response->viewData('page'), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $this->assertFileExists("{$dir}/{$name}.json");
        }
    }
}
