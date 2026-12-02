<?php

namespace Tests\Unit\Inventory;

use PHPUnit\Framework\TestCase;

/** The server-side messages exist in both languages with the same keys and the same :placeholders. */
class MessagesCatalogueTest extends TestCase
{
    private function flat(array $a, string $p = ''): array
    {
        $out = [];
        foreach ($a as $k => $v) {
            is_array($v) ? $out += $this->flat($v, "{$p}{$k}.") : $out["{$p}{$k}"] = $v;
        }

        return $out;
    }

    public function test_bangla_and_english_agree(): void
    {
        $bn = $this->flat(require __DIR__.'/../../../lang/bn/inventory.php');
        $en = $this->flat(require __DIR__.'/../../../lang/en/inventory.php');

        $this->assertSame(array_keys($bn), array_keys($en));
        foreach ($bn as $k => $text) {
            $this->assertNotSame('', trim($text), $k);
            $this->assertNotSame('', trim($en[$k]), $k);
            preg_match_all('/:[a-z]+/', $text, $a);
            preg_match_all('/:[a-z]+/', $en[$k], $b);
            $this->assertSame($a[0], $b[0], "placeholders of {$k}");
        }
    }
}
