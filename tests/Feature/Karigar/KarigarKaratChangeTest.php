<?php

namespace Tests\Feature\Karigar;

use App\Models\GoldReceipt;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Karigar\KarigarService;
use App\Support\Math\Decimal;
use Illuminate\Validation\ValidationException;

/**
 * Gap 4: finished pieces of a different (lower) purity than issued. Conservation is on FINE grams across purities;
 * alloy added by the karigar is not gold and is not booked.
 *
 * Hand fixtures (22K fineness = 22/24, 24K = 1; fine half-up to 0.00001 g):
 *   A  issue 24K 11.000 g (fine 11.00000) -> receive 22K piece gross 12.000 g: fine 12 x 22/24 = 11.00000.
 *      Consumes 24K weight 11.00000 / fine 11.00000; alloy 1.000 g; nothing left; wastage 0.
 *   B  issue 24K 10.000 g -> receive 22K piece gross 10.909 g: fine 10.909 x 22/24 = 9.9999166.. -> 9.99992.
 *      Consumes 24K 9.99992; 24K left 0.00008 g = wastage at completion (0.0008 %).
 */
class KarigarKaratChangeTest extends KarigarTestCase
{
    /** @return array<string, array{w: string, f: string}> gold lines of a journal for one account+direction, per purity */
    private function linesOf(int $journalId, string $key, string $dir): array
    {
        $out = [];
        foreach ($this->ledger()->find($journalId)->goldLines as $l) {
            if ($l->account->key() === $this->acc($key)->key() && $l->direction->value === $dir) {
                $out[$l->purity] = ['w' => $l->weightGrams->toScale(5), 'f' => $l->fineGrams->toScale(5)];
            }
        }

        return $out;
    }

    public function test_fixture_a_24k_issued_22k_made_exact(): void
    {
        $o = $this->order();
        $this->issue($o, '11', '24K');
        $rows = $this->receiveFinished($o, '12', '22K');
        $r = $rows[0];
        $this->assertSame('22K', $r->purity_code);
        $this->assertSame('12.00000', (string) $r->weight);
        $this->assertSame('11.00000', (string) $r->fine);
        $this->assertSame('24K', $r->source_purity_code);
        $this->assertSame('11.00000', (string) $r->source_weight);

        $j = (int) $r->journal_id;
        $this->assertSame(['22K' => ['w' => '12.00000', 'f' => '11.00000']], $this->linesOf($j, T::FINISHED_JEWELLERY_GOLD, 'in'));
        $this->assertSame(['24K' => ['w' => '11.00000', 'f' => '11.00000']], $this->linesOf($j, T::KARIGAR_GOLD, 'out'));
        $this->assertSame('1200.00', $this->moneyOn($j, T::KARIGAR_PAYABLE, 'credit'));   // per gram on the finished NET 12 g

        $pos = KarigarService::position($o->fresh());
        $this->assertSame('0.00000', $pos['remaining_fine']);
        $this->assertSame('0.00000', $pos['remaining_weight']);
        $this->assertSame('11.00000', $pos['finished_fine']);
        $this->assertSame('12.00000', $pos['finished_weight']);
        $this->assertSame([], KarigarService::goldWithKarigar($this->karigar->id));

        $done = $this->op('complete', $o, ['date' => '2026-05-21']);
        $this->assertSame('0.00000', (string) $done->wastage_fine);
    }

    public function test_fixture_b_rounding_remainder_becomes_wastage(): void
    {
        $o = $this->order();
        $this->issue($o, '10', '24K');
        $r = $this->receiveFinished($o, '10.909', '22K')[0];
        $this->assertSame('9.99992', (string) $r->fine);
        $this->assertSame('9.99992', (string) $r->source_weight);
        $this->assertSame(['24K' => ['w' => '9.99992', 'f' => '9.99992']], $this->linesOf((int) $r->journal_id, T::KARIGAR_GOLD, 'out'));

        $pos = KarigarService::position($o->fresh());
        $this->assertSame('0.00008', $pos['remaining_fine']);
        $done = $this->op('complete', $o, ['date' => '2026-05-21']);
        $this->assertSame('0.00008', (string) $done->wastage_fine);
        $this->assertSame('0.00008', $this->fineOn((int) $done->close_journal_id, T::WASTAGE_GOLD, 'in'));
        // business-wide fine conservation: issued 10 from gold stock = 9.99992 finished + 0.00008 wastage
        $g = $this->goldByAccount();
        $this->assertSame('9.99992', $g[$this->acc(T::FINISHED_JEWELLERY_GOLD)->key()]);
        $this->assertTrue(Decimal::of($g[$this->acc(T::KARIGAR_GOLD)->key()] ?? '0')->isZero());
    }

    public function test_more_fine_than_issued_is_refused(): void
    {
        $o = $this->order();
        $this->issue($o, '10', '24K');
        try {
            $this->receiveFinished($o, '11', '22K');   // fine 10.08333 > 10
            $this->fail('expected refusal');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines.0.gross', $e->errors());
        }
        $this->assertSame(0, GoldReceipt::withoutGlobalScopes()->count());
    }

    public function test_higher_purity_than_issued_is_refused(): void
    {
        $o = $this->order();
        $this->issue($o, '12', '22K');
        try {
            $this->receiveFinished($o, '5', '24K');
            $this->fail('expected refusal');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines.0.purity_id', $e->errors());
        }
    }

    public function test_two_issued_purities_need_an_explicit_source(): void
    {
        $o = $this->order();
        $this->issue($o, '10', '24K');
        $this->issue($o, '5', '21K');
        try {
            $this->receiveFinished($o, '6', '18K');
            $this->fail('expected refusal');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines.0.source_purity_id', $e->errors());
        }
        $r = $this->receiveFinished($o, '6', '18K', null, ['source_purity_id' => $this->purityId($this->shop, '24K')])[0];
        $this->assertSame('24K', $r->source_purity_code);
        $this->assertSame('4.50000', (string) $r->fine);          // 6 x 18/24
        $this->assertSame('4.50000', (string) $r->source_weight);
    }

    public function test_same_purity_receipt_is_unchanged(): void
    {
        $o = $this->order();
        $this->issue($o, '50', '24K');
        $r = $this->receiveFinished($o, '49.5', '24K')[0];
        $this->assertSame('24K', $r->source_purity_code);
        $this->assertSame('49.50000', (string) $r->source_weight);
        $this->assertSame(['24K' => ['w' => '49.50000', 'f' => '49.50000']], $this->linesOf((int) $r->journal_id, T::KARIGAR_GOLD, 'out'));
    }
}
