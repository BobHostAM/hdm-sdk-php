<?php

namespace BobFinances\Hdm\Core\Receipt;

use BobFinances\Hdm\Core\Money\Money;

/** Maps refunded order lines onto the lines of the sale receipt (using the line_map saved at sale time). */
final class RefundMapper
{
    /**
     * All quantities in and out are ORDER quantities (milli) except the returned 'quantity', which is the API quantity.
     *
     * @param array $lineMap [key => [[index, order_qty_milli, api_qty_milli], ...]] (a 2-element entry means api = order);
     *   an empty list is a zero-amount line that has no receipt line
     * @param array $refundLines [key => order qty_milli] to refund now
     * @param array $alreadyRefunded [key => order qty_milli] refunded earlier; consumed from the first (larger)
     *   split line first, so repeated partial refunds land on the right API lines
     * @return array[] [['index' => int, 'quantity' => string], ...]
     * @throws RefundMismatch unknown key, more than what is left to refund, or a partial refund
     *   of a collapsed "1 x total" line (only the whole order quantity can be refunded there)
     */
    public static function map(array $lineMap, array $refundLines, array $alreadyRefunded = []): array
    {
        $out = [];
        foreach ($refundLines as $key => $qty) {
            $qty = (int)$qty;
            if (!isset($lineMap[$key])) {
                throw new RefundMismatch(RefundMismatch::UNKNOWN_LINE, (string)$key, 'Unknown line key: ' . $key);
            }
            if ($qty <= 0 || count($lineMap[$key]) === 0) {
                continue;
            }
            $skip = isset($alreadyRefunded[$key]) ? (int)$alreadyRefunded[$key] : 0;
            $left = $qty;
            foreach ($lineMap[$key] as $entry) {
                $sold = (int)$entry[1];
                $api = isset($entry[2]) ? (int)$entry[2] : $sold;
                $used = min($skip, $sold);
                $skip -= $used;
                $room = $sold - $used;
                if ($room <= 0) {
                    continue;
                }
                if ($api !== $sold) {
                    // Collapsed line: the receipt line is "1 x total", so only the whole quantity can go back.
                    if ($used > 0 || $left < $sold) {
                        throw new RefundMismatch(
                            RefundMismatch::COLLAPSED_PARTIAL,
                            (string)$key,
                            'Line ' . $key . ' was sold as a single receipt line for ' . Money::formatQty($sold)
                            . ' units; only the whole quantity can be refunded',
                            $sold
                        );
                    }
                    $out[] = ['index' => (int)$entry[0], 'quantity' => Money::formatQty($api)];
                    $left -= $sold;
                } else {
                    $take = min($left, $room);
                    $out[] = ['index' => (int)$entry[0], 'quantity' => Money::formatQty($take)];
                    $left -= $take;
                }
                if ($left === 0) {
                    break;
                }
            }
            if ($left > 0) {
                throw new RefundMismatch(RefundMismatch::EXCEEDS, (string)$key, 'Refund of line ' . $key . ' exceeds the quantity sold');
            }
        }
        return $out;
    }
}
