<?php

namespace BobFinances\Hdm\Sdk;

use BobFinances\Hdm\Core\Money\Money;

/** Exact decimals: strings in, integers inside. Floats are refused, because 0.1 + 0.2 is not 0.3. */
final class Amount
{
    /** Products of two amounts stay below the 64-bit limit. */
    const MAX_PRODUCT = 9.0e18;

    /** Integer cents (luma) to the string the SDK takes: cents(150050) = "1500.50". */
    public static function cents(int $cents): string
    {
        if ($cents < 0) {
            throw new InputException('invalid_input', 'Cents must not be negative');
        }
        return Money::format($cents);
    }

    /**
     * Money string to cents: "1500", "1500.5", "1500.0000"; "10.005" is refused, never rounded silently.
     *
     * @param mixed $v
     * @internal
     */
    public static function money($v, string $field): int
    {
        if (!is_string($v)) {
            throw new InputException('invalid_input', $field . ' must be a decimal string like "1500.00" (or Amount::cents()), not ' . gettype($v));
        }
        return self::units($v, 2, 10, $field);
    }

    /**
     * Quantity to thousandths: an integer, or a string such as "2" or "0.5".
     *
     * @param mixed $v
     * @internal
     */
    public static function quantity($v, string $field): int
    {
        if (!is_int($v) && !is_string($v)) {
            throw new InputException('invalid_input', $field . ' must be an integer or a decimal string like "0.5", not ' . gettype($v));
        }
        return self::units((string) $v, 3, 6, $field);
    }

    private static function units(string $v, int $decimals, int $intDigits, string $field): int
    {
        if (!preg_match('/^([0-9]+)(?:\.([0-9]+))?$/D', trim($v, " \t\r\n"), $m)) {
            throw new InputException('invalid_input', $field . ' is not a non-negative decimal number');
        }
        $int = ltrim($m[1], '0');
        $frac = isset($m[2]) ? rtrim($m[2], '0') : '';
        if (strlen($int) > $intDigits) {
            throw new InputException('invalid_input', $field . ' is too large');
        }
        if (strlen($frac) > $decimals) {
            throw new InputException('invalid_input', $field . ' has more than ' . $decimals . ' decimals');
        }
        return (int) ($int . str_pad($frac, $decimals, '0'));
    }
}
