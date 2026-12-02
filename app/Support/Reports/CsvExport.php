<?php

namespace App\Support\Reports;

/**
 * CSV for Excel: UTF-8 with a byte-order mark (so Bangla opens correctly), RFC 4180 quoting, CRLF line ends.
 *
 * Formula-injection safe: a cell whose text starts with = + - @ (or a tab / carriage return) is prefixed with a single
 * quote, so a spreadsheet shows it as text instead of evaluating it. This applies to numbers too: a negative amount
 * "-50.00" is written as "'-50.00" — the exact digits are kept, never re-formatted or rounded.
 */
final class CsvExport
{
    public const BOM = "\u{FEFF}";

    public static function cell(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_float($v)) {
            throw new \InvalidArgumentException('A report cell must never be a float.');
        }
        $s = (string) $v;
        if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $s = "'".$s;
        }

        return $s;
    }

    /**
     * @param  list<string>  $meta  lines written first (report name, period, branch)
     * @param  list<array{0:string, 1:list<string>, 2:list<list<mixed>>}>  $sections
     */
    public static function render(array $meta, array $sections): string
    {
        $out = self::BOM;
        foreach ($meta as $m) {
            $out .= self::line([$m]);
        }
        foreach ($sections as [$title, $header, $rows]) {
            $out .= "\r\n".self::line(['['.$title.']']).self::line($header);
            foreach ($rows as $r) {
                $out .= self::line($r);
            }
        }

        return $out;
    }

    private static function line(array $cells): string
    {
        $q = array_map(function ($c) {
            $s = self::cell($c);

            return preg_match('/[",\r\n]/', $s) || $s !== trim($s) ? '"'.str_replace('"', '""', $s).'"' : $s;
        }, $cells);

        return implode(',', $q)."\r\n";
    }
}
