<?php

namespace Tests\Unit\Accounting;

use App\Support\Accounting\AccountRef;
use App\Support\Accounting\AccountType;
use App\Support\Accounting\BalanceSheet;
use App\Support\Accounting\ChartOfAccountsTemplate;
use App\Support\Accounting\Direction;
use App\Support\Accounting\GoldBalance;
use App\Support\Accounting\GoldBalances;
use App\Support\Accounting\GoldLine;
use App\Support\Accounting\GoldStatement;
use App\Support\Accounting\GoldStatementRow;
use App\Support\Accounting\Guard;
use App\Support\Accounting\IncomeStatement;
use App\Support\Accounting\InvalidJournalException;
use App\Support\Accounting\JournalDraft;
use App\Support\Accounting\JournalFilter;
use App\Support\Accounting\LedgerIntegrityException;
use App\Support\Accounting\MoneyLine;
use App\Support\Accounting\MoneyStatement;
use App\Support\Accounting\MoneyStatementRow;
use App\Support\Accounting\PartyLedger;
use App\Support\Accounting\PartyRef;
use App\Support\Accounting\PartyType;
use App\Support\Accounting\PostedJournal;
use App\Support\Accounting\Side;
use App\Support\Accounting\StatementLine;
use App\Support\Accounting\Totals;
use App\Support\Accounting\TrialBalance;
use App\Support\Accounting\TrialBalanceRow;
use App\Support\Accounting\UnbalancedJournalException;
use App\Support\Accounting\Unit;
use App\Support\Math\Decimal;
use Error;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

/**
 * Completed financial records are never edited: nothing in the library can be.
 */
class ImmutabilityTest extends AccountingTestCase
{
    /** Classes that hold data. Every one must be `final readonly`. */
    private const VALUE_OBJECTS = [
        AccountRef::class, PartyRef::class, MoneyLine::class, GoldLine::class,
        JournalDraft::class, PostedJournal::class,
        TrialBalance::class, TrialBalanceRow::class, GoldBalance::class,
        IncomeStatement::class, BalanceSheet::class, StatementLine::class,
        MoneyStatement::class, MoneyStatementRow::class, GoldStatement::class, GoldStatementRow::class,
    ];

    /** Final classes that only hold static functions (no state at all). */
    private const STATELESS = [
        Guard::class, Totals::class, JournalFilter::class, GoldBalances::class, PartyLedger::class, ChartOfAccountsTemplate::class,
    ];

    private const ENUMS = [AccountType::class, Unit::class, Side::class, Direction::class, PartyType::class];

    private const EXCEPTIONS = [InvalidJournalException::class, UnbalancedJournalException::class, LedgerIntegrityException::class];

    private const MUTATOR_NAME = '/^(set|add|remove|delete|clear|reset|update|append|push|pop|unset|mutate|assign|edit|modify|increment|decrement|replace)/i';

    public static function valueObjects(): array
    {
        return array_combine(
            array_map(fn (string $c) => (new ReflectionClass($c))->getShortName(), self::VALUE_OBJECTS),
            array_map(fn (string $c) => [$c], self::VALUE_OBJECTS),
        );
    }

    public static function stateless(): array
    {
        return array_combine(
            array_map(fn (string $c) => (new ReflectionClass($c))->getShortName(), self::STATELESS),
            array_map(fn (string $c) => [$c], self::STATELESS),
        );
    }

    #[DataProvider('valueObjects')]
    public function test_every_value_object_is_final_and_readonly(string $class): void
    {
        $reflection = new ReflectionClass($class);

        $this->assertTrue($reflection->isFinal(), "{$class} must be final");
        $this->assertTrue($reflection->isReadOnly(), "{$class} must be a readonly class");
        foreach ($reflection->getProperties() as $property) {
            $this->assertFalse($property->isStatic(), "{$class}::\${$property->getName()} must not be static state");
            $this->assertTrue($property->isReadOnly(), "{$class}::\${$property->getName()} must be readonly");
        }
    }

    #[DataProvider('valueObjects')]
    public function test_no_value_object_has_a_method_that_looks_like_a_mutator(string $class): void
    {
        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $this->assertDoesNotMatchRegularExpression(self::MUTATOR_NAME, $method->getName(), "{$class}::{$method->getName()}() looks like a mutator");
        }
    }

    #[DataProvider('stateless')]
    public function test_the_utility_classes_are_final_and_hold_no_state(string $class): void
    {
        $reflection = new ReflectionClass($class);

        $this->assertTrue($reflection->isFinal());
        $this->assertSame([], $reflection->getProperties(), "{$class} must not carry state");
        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $this->assertTrue($method->isStatic(), "{$class}::{$method->getName()}() must be static");
        }
    }

    public function test_every_class_in_the_library_is_covered_by_one_of_these_checks(): void
    {
        $covered = [...self::VALUE_OBJECTS, ...self::STATELESS, ...self::ENUMS, ...self::EXCEPTIONS];
        $found = [];
        foreach (glob(dirname(__DIR__, 3).'/app/Support/Accounting/*.php') as $file) {
            $found[] = 'App\\Support\\Accounting\\'.basename($file, '.php');
        }

        sort($found);
        sort($covered);
        $this->assertSame($found, $covered, 'a new class was added without deciding whether it is a value object, a utility, an enum or an exception');
    }

    public function test_properties_cannot_be_changed_from_outside(): void
    {
        $line = MoneyLine::debit($this->cash, '100');
        $posted = $this->draft('2026-01-05')->debit($this->cash, '100')->credit($this->sales, '100')->finalize();
        $draft = $this->draft('2026-01-05');
        $gold = GoldLine::in($this->goldStock, '22K', '10', '9');

        $attempts = [
            'line amount' => function () use ($line) { $line->amount = Decimal::of(1); },
            'line side' => function () use ($line) { $line->side = Side::Credit; },
            'posted memo' => function () use ($posted) { $posted->memo = 'edited'; },
            'posted date' => function () use ($posted) { $posted->date = new \DateTimeImmutable; },
            'posted id' => function () use ($posted) { $posted->id = 99; },
            'append a line to a posted journal' => function () use ($posted) { $posted->moneyLines[] = MoneyLine::debit($this->cash, '1'); },
            'replace a posted line' => function () use ($posted) { $posted->moneyLines[0] = MoneyLine::debit($this->cash, '1'); },
            'draft memo' => function () use ($draft) { $draft->memo = 'edited'; },
            'draft lines' => function () use ($draft) { $draft->moneyLines = []; },
            'gold weight' => function () use ($gold) { $gold->weightGrams = Decimal::of(1); },
            'account type' => function () { $this->cash->type = AccountType::Liability; },
            'unset a property' => function () use ($posted) { unset($posted->memo); },
            'a new dynamic property' => function () use ($posted) { $posted->note = 'x'; },
        ];

        foreach ($attempts as $name => $attempt) {
            try {
                $attempt();
                $this->fail("{$name} was possible");
            } catch (Error $e) {
                $this->assertMatchesRegularExpression('/readonly|dynamic property/i', $e->getMessage(), $name);
            }
        }

        // nothing changed
        $this->assertSame('test journal', $posted->memo);
        $this->assertCount(2, $posted->moneyLines);
        $this->assertDec('100', $line->amount);
    }

    public function test_statements_and_aggregates_cannot_be_changed_either(): void
    {
        $tb = TrialBalance::from($this->sampleLedger());
        $rows = $tb->rows;
        $rows[] = $rows[0];

        $this->assertCount(12, $tb->rows, 'an array read from a result is a copy');

        $this->expectException(Error::class);
        $tb->rows[] = $rows[0];
    }

    public function test_a_posted_journal_can_only_be_made_from_a_validated_draft(): void
    {
        foreach ([PostedJournal::class, JournalDraft::class, TrialBalance::class, IncomeStatement::class, BalanceSheet::class] as $class) {
            $constructor = (new ReflectionClass($class))->getConstructor();
            $this->assertTrue($constructor->isPrivate(), "{$class} must not be constructible directly");
        }

        // fromDraft() is public, so it must validate on its own
        $this->expectException(InvalidJournalException::class);
        PostedJournal::fromDraft($this->draft('2026-01-05')->debit($this->cash, '10')->credit($this->sales, '9.99'));
    }

    public function test_enums_are_backed_enums_with_stable_values(): void
    {
        foreach (self::ENUMS as $enum) {
            $reflection = new ReflectionClass($enum);
            $this->assertTrue($reflection->isEnum());
            $this->assertTrue($reflection->isFinal());
        }

        $this->assertSame(AccountType::Asset, AccountType::from('asset'));
        $this->assertSame(Unit::Gold, Unit::from('gold'));
        $this->assertSame(Side::Credit, Side::from('credit'));
        $this->assertSame(Direction::Out, Direction::from('out'));
        $this->assertNull(Side::tryFrom('in'), 'sides and directions are different vocabularies');
    }

    public function test_exceptions_have_the_documented_hierarchy(): void
    {
        $this->assertTrue(is_subclass_of(UnbalancedJournalException::class, InvalidJournalException::class));
        $this->assertTrue(is_subclass_of(InvalidJournalException::class, InvalidArgumentException::class));
        $this->assertTrue(is_subclass_of(LedgerIntegrityException::class, RuntimeException::class));
        $this->assertTrue((new ReflectionClass(UnbalancedJournalException::class))->isFinal());
    }

    /**
     * "Use ONLY Decimal for every number": no float literal or cast, no float-returning or raw bcmath
     * call anywhere in the library. (Comments and strings are not code and are skipped by the tokenizer.)
     */
    public function test_the_library_never_touches_floats_or_raw_bcmath(): void
    {
        $forbiddenCalls = [
            'floatval', 'doubleval', 'round', 'floor', 'ceil', 'number_format', 'fdiv', 'fmod', 'intdiv', 'array_sum', 'array_product',
            'bcadd', 'bcsub', 'bcmul', 'bcdiv', 'bcmod', 'bcpow', 'bcsqrt', 'bccomp', 'bcscale', 'bcpowmod',
        ];

        foreach (glob(dirname(__DIR__, 3).'/app/Support/Accounting/*.php') as $file) {
            $tokens = token_get_all((string) file_get_contents($file));
            foreach ($tokens as $i => $token) {
                if (! is_array($token)) {
                    continue;
                }
                $where = basename($file).':'.$token[2];

                $this->assertNotSame(T_DNUMBER, $token[0], "{$where} float literal");
                $this->assertNotSame(T_DOUBLE_CAST, $token[0], "{$where} float cast");

                if ($token[0] === T_STRING && in_array(strtolower($token[1]), $forbiddenCalls, true)) {
                    $previous = $tokens[$i - 1] ?? null;
                    $isMethodOrConstant = is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NULLSAFE_OBJECT_OPERATOR], true);
                    $this->assertTrue($isMethodOrConstant, "{$where} calls {$token[1]}()");
                }
            }
        }
    }
}
