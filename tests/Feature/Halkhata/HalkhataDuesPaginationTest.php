<?php

namespace Tests\Feature\Halkhata;

use App\Models\CustomerMessage;

/** Gap 5: the dues list is paginated (25 a page) and searchable by name / phone; totals stay exact over the whole list. */
class HalkhataDuesPaginationTest extends HalkhataTestCase
{
    public function test_pages_of_25_with_exact_totals(): void
    {
        // 27 debtors: customer i owes 1000 + i taka (exact sum 27*1000 + 1+..+27 = 27,378.00)
        $ids = [];
        for ($i = 1; $i <= 27; $i++) {
            $p = $this->customer(['name' => "Debtor {$i}", 'phone' => sprintf('0171100%04d', $i)]);
            $this->openingMoney($p, (string) (1000 + $i));
            $ids[$i] = $p->id;
        }

        $one = $this->props();
        $this->assertCount(25, $one['dues']);
        $this->assertSame(['current_page' => 1, 'last_page' => 2, 'per_page' => 25, 'total' => 27, 'from' => 1, 'to' => 25], $one['duesPage']);
        $this->assertSame(['count' => 27, 'money_due' => '27378.00', 'gold_due_fine' => '0.00000'], $one['duesTotals']);
        $this->assertSame($ids[27], $one['dues'][0]['party_id']);          // largest first
        $this->assertSame('1027.00', $one['dues'][0]['money_due']);

        $two = $this->props('/app/halkhata?page=2');
        $this->assertSame([$ids[2], $ids[1]], array_column($two['dues'], 'party_id'));
        $this->assertSame('1001.00', $two['dues'][1]['money_due']);
        $this->assertSame(2, $two['duesPage']['current_page']);
        $this->assertSame('27378.00', $two['duesTotals']['money_due']);
    }

    public function test_search_by_name_and_phone(): void
    {
        $a = $this->customer(['name' => 'রহিমা বেগম', 'phone' => '01711000111']);
        $this->openingMoney($a, '500');
        $b = $this->customer(['name' => 'Karim Uddin', 'phone' => '01811000222']);
        $this->openingMoney($b, '700');

        $this->assertSame([$a->id], array_column($this->props('/app/halkhata?q='.urlencode('রহিমা'))['dues'], 'party_id'));
        $this->assertSame([$b->id], array_column($this->props('/app/halkhata?q=karim')['dues'], 'party_id'));
        $byPhone = $this->props('/app/halkhata?q=000111');
        $this->assertSame([$a->id], array_column($byPhone['dues'], 'party_id'));
        $this->assertSame(['count' => 1, 'money_due' => '500.00', 'gold_due_fine' => '0.00000'], $byPhone['duesTotals']);
        $this->assertSame('000111', $byPhone['filters']['q']);
        $this->assertSame([], $this->props('/app/halkhata?q=nobody')['dues']);
    }

    public function test_last_message_is_still_attached_on_the_page(): void
    {
        $a = $this->customer(['name' => 'Msg', 'phone' => '01711000999']);
        $this->openingMoney($a, '500');
        CustomerMessage::query()->count();   // the table exists
        $row = $this->props()['dues'][0];
        $this->assertArrayHasKey('last_message', $row);
    }
}
