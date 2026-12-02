<?php

namespace Tests\Unit\Gold\Pricing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guards the rules this library was built under, so a later edit cannot quietly break them:
 *
 *  - every number goes through Decimal / Weight: no float literal, no float cast, no PHP arithmetic operator,
 *    no numeric PHP function (round, floor, abs, max, bcadd ...) anywhere in the library;
 *  - the library is framework-free and side-effect-free: no Illuminate import, no facade, no
 *    config()/env()/app()/now() helper, no file, clock or randomness access.
 *
 * It reads the library's own source with the PHP tokenizer, so comments and string contents never trigger it.
 */
class PricingLibraryRulesTest extends TestCase
{
    /** @return list<string> absolute paths */
    private static function libraryFiles(): array
    {
        $root = dirname(__DIR__, 4);
        $files = glob($root.'/app/Support/Gold/Pricing/*.php') ?: [];
        $files[] = $root.'/app/Support/Gold/Purity.php';
        sort($files);

        return $files;
    }

    public static function files(): array
    {
        $rows = [];
        foreach (self::libraryFiles() as $path) {
            $rows[basename($path)] = [$path];
        }

        return $rows;
    }

    /** the code tokens of a file: no whitespace, no comments */
    private function codeTokens(string $path): array
    {
        return array_values(array_filter(
            token_get_all((string) file_get_contents($path)),
            fn ($t) => ! (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)),
        ));
    }

    /**
     * Plain function calls (not methods, not static calls, not definitions, not `new`).
     *
     * @return list<array{0: string, 1: int}> lower-cased name and line
     */
    private function plainFunctionCalls(array $tokens): array
    {
        $calls = [];
        foreach ($tokens as $i => $token) {
            if (is_array($token) && $token[0] === T_STRING && ($tokens[$i + 1] ?? null) === '(') {
                $before = $tokens[$i - 1] ?? null;
                $notACall = is_array($before) && in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true);
                if (! $notACall) {
                    $calls[] = [strtolower($token[1]), $token[2]];
                }
            }
        }

        return $calls;
    }

    public function test_the_library_is_where_the_brief_says_it_is(): void
    {
        $names = array_map('basename', self::libraryFiles());

        foreach ([
            'Purity.php', 'GoldPriceCalculator.php', 'PriceRequest.php', 'PriceBreakdown.php', 'Wastage.php', 'MakingCharge.php',
            'Discount.php', 'TaxPolicy.php', 'RoundingPolicy.php', 'TaxBase.php', 'WastageType.php', 'MakingChargeType.php', 'DiscountType.php',
        ] as $expected) {
            $this->assertContains($expected, $names);
        }
    }

    #[DataProvider('files')]
    public function test_no_floats_and_no_php_arithmetic_in_the_library(string $path): void
    {
        $forbiddenCalls = [
            'round', 'floor', 'ceil', 'floatval', 'doubleval', 'intval', 'number_format', 'intdiv', 'fmod', 'abs', 'max', 'min',
            'array_sum', 'array_product', 'sqrt', 'pow', 'exp', 'log',
            'bcadd', 'bcsub', 'bcmul', 'bcdiv', 'bcmod', 'bcpow', 'bcsqrt', 'bccomp', 'bcpowmod', 'bcscale',
        ];
        $forbiddenSymbols = ['+', '-', '*', '/', '%'];
        $forbiddenTokens = [
            T_DNUMBER => 'float literal', T_DOUBLE_CAST => 'float cast', T_INT_CAST => 'int cast', T_POW => '**',
            T_INC => '++', T_DEC => '--', T_PLUS_EQUAL => '+=', T_MINUS_EQUAL => '-=', T_MUL_EQUAL => '*=',
            T_DIV_EQUAL => '/=', T_MOD_EQUAL => '%=', T_POW_EQUAL => '**=',
        ];
        $tokens = $this->codeTokens($path);
        $where = basename($path);

        foreach ($tokens as $token) {
            if (is_string($token)) {
                if (in_array($token, $forbiddenSymbols, true)) {
                    $this->fail("{$where}: PHP arithmetic operator '{$token}' — use Decimal");
                }
            } elseif (isset($forbiddenTokens[$token[0]])) {
                $this->fail("{$where}:{$token[2]}: {$forbiddenTokens[$token[0]]} ('{$token[1]}') — use Decimal");
            }
        }
        foreach ($this->plainFunctionCalls($tokens) as [$name, $line]) {
            if (in_array($name, $forbiddenCalls, true)) {
                $this->fail("{$where}:{$line}: numeric PHP function {$name}() — use Decimal");
            }
        }

        $this->assertNotEmpty($tokens, "{$where}: nothing was scanned");
    }

    #[DataProvider('files')]
    public function test_the_library_is_free_of_the_framework_database_http_config_and_side_effects(string $path): void
    {
        $facades = ['DB', 'Cache', 'Log', 'Storage', 'Auth', 'Config', 'Http', 'Session', 'Carbon', 'Schema', 'Date'];
        $helpers = [
            'config', 'env', 'app', 'resolve', 'now', 'today', 'request', 'session', 'auth', 'cache', 'logger', 'abort', 'dd', 'dump',
            'view', 'response', 'redirect', 'trans', 'storage_path', 'base_path', 'app_path', 'config_path',
        ];
        $sideEffects = ['file_get_contents', 'file_put_contents', 'fopen', 'curl_init', 'date', 'time', 'microtime', 'hrtime', 'rand', 'mt_rand', 'random_int', 'uniqid'];
        $tokens = $this->codeTokens($path);
        $where = basename($path);

        foreach ($tokens as $i => $token) {
            if (! is_array($token)) {
                continue;
            }
            [$id, $text, $line] = $token;

            if (in_array($id, [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING], true) && preg_match('/^\\\\?Illuminate\b/', $text) === 1) {
                $this->fail("{$where}:{$line}: references the framework ({$text})");
            }
            if ($id === T_STRING && in_array($text, $facades, true) && ($tokens[$i + 1][0] ?? null) === T_DOUBLE_COLON) {
                $this->fail("{$where}:{$line}: uses the {$text} facade");
            }
            if (in_array($id, [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && preg_match('/^\\\\?(PDO|mysqli)$/i', $text) === 1) {
                $this->fail("{$where}:{$line}: talks to a database ({$text})");
            }
        }
        foreach ($this->plainFunctionCalls($tokens) as [$name, $line]) {
            if (in_array($name, $helpers, true)) {
                $this->fail("{$where}:{$line}: calls the framework helper {$name}()");
            }
            if (in_array($name, $sideEffects, true)) {
                $this->fail("{$where}:{$line}: {$name}() reads the file system, the clock or randomness — the library must be a pure function");
            }
        }

        $this->assertNotEmpty($tokens, "{$where}: nothing was scanned");
    }

    #[DataProvider('files')]
    public function test_every_file_is_strictly_typed_final_and_in_its_namespace(string $path): void
    {
        $source = (string) file_get_contents($path);
        $where = basename($path);
        $expectedNamespace = $where === 'Purity.php' ? 'App\\Support\\Gold' : 'App\\Support\\Gold\\Pricing';

        $this->assertStringContainsString('declare(strict_types=1);', $source, "{$where}: strict_types");
        $this->assertStringContainsString("namespace {$expectedNamespace};", $source, "{$where}: namespace");
        $this->assertMatchesRegularExpression('/^(final (readonly )?class|enum) \w+/m', $source, "{$where}: classes are final, enums are enums");
    }

    public function test_the_guard_itself_can_see_what_it_is_looking_for(): void
    {
        // a self-check so the scanner cannot silently go blind: run it over known-bad code
        $bad = token_get_all('<?php $x = round(1.5) + $y * 2; $z = \\Illuminate\\Support\\Str::of("a"); config("app.x");');
        $kinds = array_map(fn ($t) => is_array($t) ? $t[0] : $t, $bad);

        $this->assertContains(T_DNUMBER, $kinds, 'a float literal is tokenised as T_DNUMBER');
        $this->assertContains('+', $kinds);
        $this->assertContains('*', $kinds);
        $this->assertContains(T_NAME_FULLY_QUALIFIED, $kinds, 'a fully-qualified name is ONE token');
        $this->assertSame([['round', 1], ['config', 1]], $this->plainFunctionCalls(array_values(array_filter(
            $bad,
            fn ($t) => ! (is_array($t) && $t[0] === T_WHITESPACE),
        ))));
    }
}
