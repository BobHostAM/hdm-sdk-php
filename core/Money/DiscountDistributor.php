<?php

namespace BobFinances\Hdm\Core\Money;

/** Spreads a discount over order lines in proportion to their totals, in whole cents. */
final class DiscountDistributor
{
    /**
     * @param array[] $lines order lines with 'total_cents'
     * @return array[] the same lines with reduced 'total_cents' (none below 0)
     */
    public static function apply(array $lines, int $discountCents): array
    {
        if ($discountCents < 0) {
            throw new \InvalidArgumentException('Discount must not be negative');
        }
        if ($discountCents === 0) {
            return $lines;
        }
        $sum = 0;
        foreach ($lines as $l) {
            $sum += (int)$l['total_cents'];
        }
        if ($discountCents > $sum) {
            throw new \InvalidArgumentException('Discount is larger than the sum of the lines');
        }

        $shares = [];
        $given = 0;
        foreach ($lines as $i => $l) {
            $shares[$i] = intdiv((int)$l['total_cents'] * $discountCents, $sum);
            $given += $shares[$i];
        }
        $rest = $discountCents - $given;

        // The remainder goes to the most expensive line first (earlier line on ties), spilling over if it runs out.
        $order = array_keys($lines);
        usort($order, function ($a, $b) use ($lines) {
            $d = (int)$lines[$b]['total_cents'] - (int)$lines[$a]['total_cents'];
            return $d !== 0 ? $d : $a <=> $b;
        });
        foreach ($order as $i) {
            if ($rest <= 0) {
                break;
            }
            $room = (int)$lines[$i]['total_cents'] - $shares[$i];
            $take = min($rest, $room);
            $shares[$i] += $take;
            $rest -= $take;
        }

        foreach ($lines as $i => $l) {
            $lines[$i]['total_cents'] = (int)$l['total_cents'] - $shares[$i];
        }
        return $lines;
    }
}
