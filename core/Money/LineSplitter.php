<?php

namespace BobFinances\Hdm\Core\Money;

/**
 * Turns an order line (quantity and a total with tax, after discounts) into 1 or 2 API lines
 * whose sum of quantity x price / 1000 equals the line total exactly.
 */
final class LineSplitter
{
    const NAME_MAX = 255;

    /**
     * @param array $line ['key','name','qty_milli','total_cents','sku','adg_code']
     * @return array[] each ['key','name','quantity' (milli),'price' (cents),'good_code','adg_code',
     *   'order_qty' (milli of the ORDER quantity this part stands for; differs from 'quantity' only for a collapsed
     *   "1 x total" line, which always carries the whole order quantity)]
     */
    public static function split(array $line): array
    {
        $qty = (int)$line['qty_milli'];
        $total = (int)$line['total_cents'];
        if ($qty <= 0) {
            throw new \InvalidArgumentException('Quantity must be above 0');
        }
        if ($total < 0) {
            throw new \InvalidArgumentException('Line total must not be negative');
        }
        $name = self::cut((string)$line['name'], '');
        $base = [
            'key' => (string)$line['key'],
            'good_code' => isset($line['sku']) ? $line['sku'] : null,
            'adg_code' => isset($line['adg_code']) ? $line['adg_code'] : null,
        ];

        if ($qty % 1000 === 0) {
            $n = intdiv($qty, 1000);
            $price = intdiv($total, $n);
            $rest = $total - $price * $n;
            if ($rest === 0 || $n === 1) {
                return [array_merge($base, ['name' => $name, 'quantity' => $qty, 'order_qty' => $qty, 'price' => $price])];
            }
            if ($price > 0) {
                return [
                    array_merge($base, ['name' => $name, 'quantity' => ($n - 1) * 1000, 'order_qty' => ($n - 1) * 1000, 'price' => $price]),
                    array_merge($base, ['name' => $name, 'quantity' => 1000, 'order_qty' => 1000, 'price' => $total - ($n - 1) * $price]),
                ];
            }
            // A split would give units of 0.00: collapse into one line "1 x total".
            return [array_merge($base, [
                'name' => self::cut((string)$line['name'], ' × ' . Money::formatQty($qty)),
                'quantity' => 1000,
                'order_qty' => $qty,
                'price' => $total,
            ])];
        }

        if (($total * 1000) % $qty === 0) {
            return [array_merge($base, ['name' => $name, 'quantity' => $qty, 'order_qty' => $qty, 'price' => intdiv($total * 1000, $qty)])];
        }
        return [array_merge($base, [
            'name' => self::cut((string)$line['name'], ' × ' . Money::formatQty($qty)),
            'quantity' => 1000,
            'order_qty' => $qty,
            'price' => $total,
        ])];
    }

    /** Base name truncated so that name + suffix fits in 255 characters. */
    private static function cut(string $name, string $suffix): string
    {
        $max = self::NAME_MAX - self::len($suffix);
        if (self::len($name) > $max) {
            $name = function_exists('mb_substr') ? mb_substr($name, 0, $max, 'UTF-8') : substr($name, 0, $max);
        }
        return $name . $suffix;
    }

    private static function len(string $s): int
    {
        return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
    }
}
