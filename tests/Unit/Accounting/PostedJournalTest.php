<?php

namespace Tests\Unit\Accounting;

use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\PartyRef;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

class PostedJournalTest extends AccountingTestCase
{
    private function sale(): JournalDraft
    {
        return JournalDraft::on($this->at('2026-01-05', '10:30:00'), '  Cash sale #123  ')
            ->withSource('invoice', 123)
            ->withIdempotencyKey('invoice:123:post')
            ->withBranch(7)
            ->debit($this->cash, '11250.50')
            ->credit($this->sales, '10000.00')
            ->credit($this->vat, '1250.50');
    }

    public function test_every_piece_of_metadata_reaches_the_posted_journal(): void
    {
        $posted = $this->sale()->finalize();

        $this->assertNull($posted->id, 'not persisted yet');
        $this->assertSame('Cash sale #123', $posted->memo, 'memo is trimmed');
        $this->assertSame('2026-01-05T10:30:00+06:00', $posted->date->format('c'));
        $this->assertSame('2026-01-05', $posted->accountingDate());
        $this->assertSame('invoice', $posted->sourceType);
        $this->assertSame(123, $posted->sourceId);
        $this->assertSame('invoice:123:post', $posted->idempotencyKey);
        $this->assertSame(7, $posted->branchId);
        $this->assertNull($posted->reversalOf);
        $this->assertFalse($posted->isReversal());
        $this->assertNull($posted->reversalOfId());
    }

    public function test_the_idempotency_key_is_preserved_exactly_and_is_optional(): void
    {
        foreach (['invoice:123:post', 'ord/42#7 ✓ বিক্রয়', 'a', str_repeat('k', 191)] as $key) {
            $this->assertSame($key, $this->sale()->withIdempotencyKey($key)->finalize()->idempotencyKey);
        }

        $without = JournalDraft::on($this->at('2026-01-05'))->debit($this->cash, '1')->credit($this->sales, '1')->finalize();
        $this->assertNull($without->idempotencyKey);

        $this->assertNull($this->sale()->withIdempotencyKey(null)->finalize()->idempotencyKey, 'null clears the key');
    }

    public static function badIdempotencyKeys(): array
    {
        return ['empty' => [''], 'blank' => ['    '], 'one character too long (192)' => [str_repeat('k', 192)]];
    }

    #[DataProvider('badIdempotencyKeys')]
    public function test_a_present_idempotency_key_must_be_usable_as_a_unique_key(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->sale()->withIdempotencyKey($key);
    }

    public function test_source_and_branch_are_validated(): void
    {
        $draft = JournalDraft::on($this->at('2026-01-05'));

        foreach ([
            fn () => $draft->withSource('', 1),
            fn () => $draft->withSource('invoice', 0),
            fn () => $draft->withSource(str_repeat('x', 65), 1),
            fn () => $draft->withBranch(0),
            fn () => $draft->withBranch(' '),
        ] as $i => $bad) {
            try {
                $bad();
                $this->fail("case {$i} accepted");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('B-7', $draft->withBranch(' B-7 ')->branchId, 'string ids are trimmed');
        $this->assertNull($draft->withBranch(3)->withBranch(null)->branchId);
    }

    public function test_a_draft_is_immutable_every_step_returns_a_new_draft(): void
    {
        $empty = JournalDraft::on($this->at('2026-01-05'), 'x');
        $one = $empty->debit($this->cash, '10');
        $two = $one->credit($this->sales, '10');

        $this->assertNotSame($empty, $one);
        $this->assertNotSame($one, $two);
        $this->assertCount(0, $empty->moneyLines);
        $this->assertCount(1, $one->moneyLines);
        $this->assertCount(2, $two->moneyLines);

        $branched = $two->withBranch(2);
        $this->assertNull($two->branchId, 'the receiver of withBranch() is untouched');
        $this->assertSame(2, $branched->branchId);
    }

    public function test_a_posted_journal_is_a_snapshot_and_later_draft_changes_cannot_reach_it(): void
    {
        $draft = $this->sale();
        $posted = $draft->finalize();

        $extended = $draft->debit($this->cash, '5')->credit($this->sales, '5')->withMemo('changed');

        $this->assertCount(3, $posted->moneyLines);
        $this->assertSame('Cash sale #123', $posted->memo);
        $this->assertCount(5, $extended->moneyLines);
        $this->assertDec('11250.5', $posted->totalDebit());
    }

    public function test_an_array_read_from_a_posted_journal_is_a_copy(): void
    {
        $posted = $this->sale()->finalize();

        $lines = $posted->moneyLines;
        $lines[] = $lines[0];
        array_shift($lines);

        $this->assertCount(3, $posted->moneyLines);
        $this->assertSame('1010', $posted->moneyLines[0]->account->code);
    }

    public function test_the_persisted_id_is_attached_once_and_on_a_copy(): void
    {
        $posted = $this->sale()->finalize();

        $stored = $posted->withId(42);
        $this->assertSame(42, $stored->id);
        $this->assertNull($posted->id, 'the original stays without an id');
        $this->assertNotSame($posted, $stored);

        $this->assertSame($stored, $stored->withId('42'), 'same id again is a no-op');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('already has id 42');
        $stored->withId(43);
    }

    public function test_a_journal_id_must_be_valid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->sale()->finalize()->withId(0);
    }

    public function test_the_array_snapshot_for_persistence_is_exact(): void
    {
        $posted = JournalDraft::on($this->at('2026-01-05', '10:30:00'), 'Cash sale #123')
            ->withSource('invoice', 123)
            ->withIdempotencyKey('invoice:123:post')
            ->withBranch(7)
            ->debit($this->cash, '11250.50', null, 'cash received')
            ->credit($this->sales, '10000.00')
            ->credit($this->vat, '1250.50', PartyRef::customer(5))
            ->finalize()
            ->withId(42);

        $this->assertSame([
            'id' => 42,
            'date' => '2026-01-05',
            'datetime' => '2026-01-05T10:30:00+06:00',
            'memo' => 'Cash sale #123',
            'source_type' => 'invoice',
            'source_id' => 123,
            'idempotency_key' => 'invoice:123:post',
            'branch_id' => 7,
            'reversal_of_id' => null,
            'is_reversal' => false,
            'money_lines' => [
                ['account_id' => 1, 'account_code' => '1010', 'side' => 'debit', 'amount' => '11250.50', 'party_type' => null, 'party_id' => null, 'memo' => 'cash received'],
                ['account_id' => 9, 'account_code' => '4010', 'side' => 'credit', 'amount' => '10000.00', 'party_type' => null, 'party_id' => null, 'memo' => null],
                ['account_id' => 6, 'account_code' => '2040', 'side' => 'credit', 'amount' => '1250.50', 'party_type' => 'customer', 'party_id' => 5, 'memo' => null],
            ],
            'gold_lines' => [],
        ], $posted->toArray());

        $this->assertSame(json_encode($posted->toArray()), json_encode($posted));
    }

    public function test_the_array_snapshot_of_a_gold_journal_has_fixed_five_decimals(): void
    {
        // 2 bhori of 22K: 23.328 g, fine 21.384 g
        $posted = $this->lendGold('2026-02-01', self::TWO_BHORI, self::TWO_BHORI_FINE_22K);

        $this->assertSame([
            ['account_id' => 23, 'account_code' => '1110', 'direction' => 'in', 'purity' => '22K', 'weight_grams' => '23.32800', 'fine_grams' => '21.38400', 'party_type' => 'customer', 'party_id' => 7, 'memo' => null],
            ['account_id' => 21, 'account_code' => '1200', 'direction' => 'out', 'purity' => '22K', 'weight_grams' => '23.32800', 'fine_grams' => '21.38400', 'party_type' => null, 'party_id' => null, 'memo' => null],
        ], $posted->toArray()['gold_lines']);
        $this->assertSame([], $posted->toArray()['money_lines']);
    }

    public function test_the_accounting_date_is_the_calendar_day_in_the_dates_own_timezone(): void
    {
        // 02:00 in Dhaka on 31 March is 20:00 UTC on 30 March. The books are kept in the business
        // timezone, so callers must hand over Dhaka dates; the day is read exactly as given.
        $dhaka = new DateTimeImmutable('2026-03-31 02:00:00', new DateTimeZone('Asia/Dhaka'));
        $posted = JournalDraft::on($dhaka)->debit($this->cash, '1')->credit($this->sales, '1')->finalize();
        $this->assertSame('2026-03-31', $posted->accountingDate());

        $utc = JournalDraft::on($dhaka->setTimezone(new DateTimeZone('UTC')))->debit($this->cash, '1')->credit($this->sales, '1')->finalize();
        $this->assertSame('2026-03-30', $utc->accountingDate(), 'same instant, read in UTC');
    }
}
