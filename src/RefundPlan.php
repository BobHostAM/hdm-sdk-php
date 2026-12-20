<?php

namespace BobFinances\Hdm\Sdk;

use BobFinances\Hdm\Core\Money\Money;

/** Refunded order quantities to receipt lines, by what is really left on each line of the fresh sale receipt. @internal */
final class RefundPlan
{
    /**
     * @param array $receipt the sale receipt
     * @param array $lineMap [line key => [[receipt line number, order quantity, receipt quantity], ...]], thousandths
     * @param array $lines [line key => thousandths to refund]
     * @return array[] [index, quantity], by index
     */
    public static function items(array $receipt, array $lineMap, array $lines): array
    {
        $refunded = self::byIndex($receipt, $lineMap);
        $out = [];
        foreach ($lines as $key => $want) {
            if (!isset($lineMap[$key])) {
                throw new InputException('unknown_line', 'Unknown line key: ' . $key);
            }
            if ($want > 0 && $lineMap[$key] !== []) {
                $out += self::line((string) $key, $lineMap[$key], $refunded, $want);
            }
        }
        if ($out === []) {
            throw new InputException('invalid_input', 'There is nothing to refund in lines');
        }
        ksort($out);
        $items = [];
        foreach ($out as $index => $milli) {
            $items[] = ['index' => $index, 'quantity' => Money::formatQty($milli)];
        }
        return $items;
    }

    /** [line key => quantity refunded so far] */
    public static function refunded(array $receipt, array $lineMap): array
    {
        $byIndex = self::byIndex($receipt, $lineMap);
        $out = [];
        foreach ($lineMap as $key => $entries) {
            $sum = 0;
            foreach ($entries as $entry) {
                $sum += self::collapsed($entry) ? ($byIndex[$entry[0]] > 0 ? $entry[1] : 0) : $byIndex[$entry[0]];
            }
            if ($sum > 0) {
                $out[$key] = Money::formatQty($sum);
            }
        }
        return $out;
    }

    /** @return int[] [receipt line number => thousandths] */
    private static function line(string $key, array $entries, array $refunded, int $want): array
    {
        $left = 0;
        $started = [];
        foreach ($entries as $entry) {
            $used = $refunded[$entry[0]];
            if (self::collapsed($entry)) {
                // The receipt line is "1 x total": only the whole quantity can go back.
                if ($used === 0 && $want < $entry[1]) {
                    throw new InputException('collapsed_partial', sprintf('Line %s was sold as a single receipt line for %s units; only the whole quantity can be refunded', $key, Money::formatQty($entry[1])));
                }
                if ($used > 0 || $want > $entry[1]) {
                    throw new InputException('exceeds', 'Refund of line ' . $key . ' exceeds the quantity left');
                }
                return [$entry[0] => $entry[2]];
            }
            $left += $entry[1] - $used;
            if ($used > 0 && $used < $entry[1]) {
                $started[] = $entry[0];
            }
        }
        if ($want > $left) {
            throw new InputException('exceeds', 'Refund of line ' . $key . ' exceeds the quantity left');
        }
        // A receipt line that already had a partial refund goes back whole or not at all. An order line is at most two
        // receipt lines, so every choice is tried; untouched lines are preferred.
        for ($mask = 0; $mask < 1 << count($started); $mask++) {
            $rest = $want;
            $take = [];
            foreach ($entries as $entry) {
                $at = array_search($entry[0], $started, true);
                $room = $entry[1] - $refunded[$entry[0]];
                $n = $at === false ? min($rest, $room) : ($mask >> $at & 1 ? $room : 0);
                if ($n > 0) {
                    $take[$entry[0]] = $n;
                    $rest -= $n;
                }
            }
            if ($rest === 0) {
                return $take;
            }
        }
        throw new InputException('second_partial', sprintf('Line %s already had a partial refund; the tax service now allows only the whole rest: %s', $key, Money::formatQty($left)));
    }

    /** @return int[] [receipt line number => refunded thousandths]; the receipt must be the one the line map belongs to */
    private static function byIndex(array $receipt, array $lineMap): array
    {
        $items = [];
        foreach (is_array($receipt['items'] ?? null) ? $receipt['items'] : [] as $item) {
            $items[(int) ($item['index'] ?? 0)] = $item;
        }
        $out = [];
        foreach ($lineMap as $entries) {
            foreach ($entries as $entry) {
                $item = $items[$entry[0]] ?? [];
                if (!isset($item['quantity'], $item['refunded_quantity']) || Amount::quantity((string) $item['quantity'], 'quantity') !== $entry[2]) {
                    throw new InputException('invalid_input', 'The receipt is not the sale receipt of this line map');
                }
                $out[$entry[0]] = Amount::quantity((string) $item['refunded_quantity'], 'refunded_quantity');
            }
        }
        return $out;
    }

    private static function collapsed(array $entry): bool
    {
        return $entry[1] !== $entry[2];
    }
}
