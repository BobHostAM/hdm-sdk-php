<?php

namespace BobFinances\Hdm\Core\Receipt;

use BobFinances\Hdm\Core\Money\DiscountDistributor;
use BobFinances\Hdm\Core\Money\LineSplitter;
use BobFinances\Hdm\Core\Money\Money;

final class PayloadBuilder
{
    /** Allowed difference between the sum of lines and the order total, in cents. */
    const TOLERANCE_CENTS = 5;
    /** API limit for items[]. */
    const MAX_ITEMS = 100;
    /** API limit for good_code. */
    const GOOD_CODE_MAX = 50;
    /** API limit for discount, in cents. */
    const DISCOUNT_MAX = 999999999999;

    /**
     * Builds the API ReceiptRequest body and the map from order line keys to API line positions.
     *
     * $order: external_id, currency, paid_at (ISO 8601), email (?string), lines (neutral order lines),
     *   negative_fees_cents (int, a non-negative discount amount spread over all lines),
     *   order_total_cents (int), payment_kind ('card'|'cash'),
     *   payment_cash_cents (optional int): a split payment. When present (not null), cash = this amount and
     *   card = receipt total - cash (payment_kind is then ignored); it must be within 0..receipt total.
     * A line may have discount_cents: a discount already taken off its total_cents. It is only stated on the receipt line
     *   (items[].discount), together with the line's share of negative_fees_cents; amounts never depend on it.
     * $defaults: adg_code, good_code, unit, dep (null or '' = not set).
     *
     * line_map: [key => [[index, order_qty_milli, api_qty_milli], ...]] where index is the 1-based position in the
     * FINAL items array (after zero-amount lines are removed). order_qty is the part of the ORDER quantity the API
     * line stands for; api_qty is the quantity sent. They differ only for a collapsed "1 x total" line.
     * A line that produced no API line (zero amount) maps to an empty list.
     *
     * @return array{payload: array, line_map: array}
     * @throws PayloadMismatch zero_total | total_mismatch | too_many_items
     */
    public static function build(array $order, array $defaults): array
    {
        $lines = array_values($order['lines']);
        $before = $lines;
        $discount = abs((int)$order['negative_fees_cents']);
        try {
            $lines = DiscountDistributor::apply($lines, $discount);
        } catch (\InvalidArgumentException $e) {
            throw new PayloadMismatch(PayloadMismatch::TOTAL_MISMATCH, $e->getMessage());
        }

        $items = [];
        $lineMap = [];
        $sum = 0;
        foreach ($lines as $n => $line) {
            $off = max(0, (int)(isset($line['discount_cents']) ? $line['discount_cents'] : 0))
                + (int)$before[$n]['total_cents'] - (int)$line['total_cents'];
            $lineMap[(string)$line['key']] = [];
            foreach (LineSplitter::split($line) as $part) {
                $amount = intdiv($part['quantity'] * $part['price'], 1000);
                if ($amount === 0) {
                    continue;
                }
                $sum += $amount;
                // a line split in two states its discount once
                $items[] = self::item($part, $defaults, $off);
                $off = 0;
                $lineMap[$part['key']][] = [count($items), $part['order_qty'], $part['quantity']];
            }
        }

        if ($sum === 0) {
            throw new PayloadMismatch(PayloadMismatch::ZERO_TOTAL, 'The order total is zero');
        }
        if (count($items) > self::MAX_ITEMS) {
            throw new PayloadMismatch(PayloadMismatch::TOO_MANY_ITEMS, count($items) . ' receipt lines, the limit is ' . self::MAX_ITEMS);
        }
        if (abs($sum - (int)$order['order_total_cents']) > self::TOLERANCE_CENTS) {
            throw new PayloadMismatch(
                PayloadMismatch::TOTAL_MISMATCH,
                'Lines sum to ' . Money::format($sum) . ', order total is ' . Money::format(max(0, (int)$order['order_total_cents']))
            );
        }

        if (isset($order['payment_cash_cents'])) {
            $cashCents = (int)$order['payment_cash_cents'];
            if ($cashCents < 0 || $cashCents > $sum) {
                throw new PayloadMismatch(
                    PayloadMismatch::TOTAL_MISMATCH,
                    'Cash payment ' . ($cashCents < 0 ? '-' . Money::format(-$cashCents) : Money::format($cashCents)) . ' is outside 0..' . Money::format($sum)
                );
            }
        } else {
            $cashCents = $order['payment_kind'] === 'cash' ? $sum : 0;
        }
        $cardCents = $sum - $cashCents;
        $payload = [
            'external_id' => (string)$order['external_id'],
            'currency' => (string)$order['currency'],
            'paid_at' => (string)$order['paid_at'],
            'payment' => [
                'card' => $cardCents === 0 ? '0' : Money::format($cardCents),
                'cash' => $cashCents === 0 ? '0' : Money::format($cashCents),
            ],
        ];
        if (isset($order['email']) && $order['email'] !== '') {
            $payload['customer'] = ['email' => (string)$order['email']];
        }
        $payload['items'] = $items;

        return ['payload' => $payload, 'line_map' => $lineMap];
    }

    private static function item(array $part, array $defaults, int $discount): array
    {
        $item = [
            'name' => $part['name'],
            'quantity' => Money::formatQty($part['quantity']),
            'price' => Money::format($part['price']),
        ];
        if ($discount > 0 && $discount <= self::DISCOUNT_MAX) {
            $item['discount'] = Money::format($discount);
        }
        $unit = self::val($defaults, 'unit');
        if ($unit !== null) {
            $item['unit'] = $unit;
        }
        $adg = self::val($part, 'adg_code');
        $adg = $adg !== null ? $adg : self::val($defaults, 'adg_code');
        if ($adg !== null) {
            $item['adg_code'] = $adg;
        }
        $good = self::val($part, 'good_code');
        if ($good !== null && self::len($good) > self::GOOD_CODE_MAX) {
            $good = null;
        }
        $good = $good !== null ? $good : self::val($defaults, 'good_code');
        if ($good !== null && self::len($good) > self::GOOD_CODE_MAX) {
            $good = null;
        }
        if ($good !== null) {
            $item['good_code'] = $good;
        }
        $dep = self::val($defaults, 'dep');
        if ($dep !== null) {
            $item['dep'] = (int)$dep;
        }
        return $item;
    }

    private static function len(string $s): int
    {
        return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
    }

    private static function val(array $a, string $k): ?string
    {
        if (!isset($a[$k]) || $a[$k] === '') {
            return null;
        }
        return (string)$a[$k];
    }
}
