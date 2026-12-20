<?php

namespace BobFinances\Hdm\Core\Money;

/**
 * Money as integer cents and quantities as integer thousandths. No floats in sums.
 */
final class Money
{
    /**
     * Converts a decimal value to an integer number of 10^-$decimals units (cents by default),
     * rounding half up (away from zero) from the string representation.
     * A float is first rendered with 6 decimals to drop binary noise.
     *
     * @param string|int|float $v
     */
    public static function toCents($v, int $decimals = 2): int
    {
        if (is_float($v)) {
            $s = number_format($v, 6, '.', '');
        } else {
            $s = trim((string)$v);
        }
        if ($s === '') {
            return 0;
        }
        if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/', $s, $m) || ($m[2] === '' && (!isset($m[3]) || $m[3] === ''))) {
            throw new \InvalidArgumentException('Not a decimal number: ' . $s);
        }
        $neg = $m[1] === '-';
        $int = $m[2] === '' ? '0' : $m[2];
        $frac = isset($m[3]) ? $m[3] : '';
        $next = strlen($frac) > $decimals ? (int)$frac[$decimals] : 0;
        $frac = str_pad(substr($frac, 0, $decimals), $decimals, '0');
        $units = (int)($int . $frac);
        if ($next >= 5) {
            $units++;
        }
        return $neg ? -$units : $units;
    }

    public static function format(int $cents): string
    {
        if ($cents < 0) {
            throw new \InvalidArgumentException('Negative amounts are not supported');
        }
        return intdiv($cents, 100) . '.' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @param string|int|float $q */
    public static function qtyToMilli($q): int
    {
        return self::toCents($q, 3);
    }

    /** "1", "0.5", "2.125": thousandths without trailing zeros. */
    public static function formatQty(int $milli): string
    {
        if ($milli < 0) {
            throw new \InvalidArgumentException('Negative quantities are not supported');
        }
        $s = intdiv($milli, 1000);
        $f = rtrim(str_pad((string)($milli % 1000), 3, '0', STR_PAD_LEFT), '0');
        return $f === '' ? (string)$s : $s . '.' . $f;
    }
}
