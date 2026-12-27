<?php

namespace BobFinances\Hdm\Sdk;

/** @internal checks the developer's order and turns it into the core's neutral order */
final class OrderInput
{
    const FIELDS = ['external_id', 'currency', 'paid_at', 'lines', 'discount', 'total', 'payment', 'email', 'tin'];
    const LINE_FIELDS = ['key', 'name', 'quantity', 'total', 'unit_price', 'discount', 'sku', 'adg_code'];
    const DEFAULTS = ['adg_code', 'good_code', 'unit', 'dep'];
    const PAID_AT = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/D';

    public static function order(array $o): array
    {
        self::known($o, self::FIELDS, 'order');
        $lines = $o['lines'] ?? null;
        if (!is_array($lines) || count($lines) === 0) {
            throw self::bad('lines must be a non-empty list');
        }
        $neutral = [];
        $keys = [];
        $max = 0;
        foreach (array_values($lines) as $i => $line) {
            if (!is_array($line)) {
                throw self::bad("lines[$i] must be an array");
            }
            $neutral[] = $n = self::line($line, "lines[$i]");
            if (isset($keys[$n['key']])) {
                throw self::bad("lines[$i].key \"{$n['key']}\" is used twice: every line needs its own key");
            }
            $keys[$n['key']] = true;
            $max = max($max, $n['total_cents']);
        }
        $discount = isset($o['discount']) ? Amount::money($o['discount'], 'discount') : 0;
        if ((float) $max * $discount > Amount::MAX_PRODUCT) {
            throw self::bad('discount is too large');
        }
        $order = [
            'external_id' => self::id($o['external_id'] ?? null, 'external_id'),
            'currency' => self::currency($o['currency'] ?? 'AMD'),
            'paid_at' => self::paidAt($o['paid_at'] ?? null),
            'email' => self::optional($o, 'email', 255),
            'lines' => $neutral,
            'negative_fees_cents' => $discount,
            'order_total_cents' => Amount::money($o['total'] ?? null, 'total'),
        ];
        $payment = $o['payment'] ?? null;
        if ($payment === 'card' || $payment === 'cash') {
            $order['payment_kind'] = $payment;
        } elseif (is_array($payment) && array_keys($payment) === ['cash']) {
            $order['payment_kind'] = 'card';
            $order['payment_cash_cents'] = Amount::money($payment['cash'], 'payment.cash');
        } else {
            throw self::bad('payment must be "card", "cash" or the cash part of a split payment: {cash: "1000.00"}');
        }
        return $order;
    }

    public static function tin(array $o): ?string
    {
        $tin = self::optional($o, 'tin', 8);
        if ($tin !== null && !preg_match('/^\d{8}$/D', $tin)) {
            throw self::bad('tin must be 8 digits');
        }
        return $tin;
    }

    public static function defaults(array $d): array
    {
        self::known($d, self::DEFAULTS, 'defaults');
        $dep = $d['dep'] ?? null;
        if ($dep !== null && (!is_int($dep) || $dep < 1 || $dep > 255)) {
            throw self::bad('defaults.dep must be an integer from 1 to 255');
        }
        return [
            'adg_code' => self::adg($d, 'defaults.adg_code'),
            'good_code' => self::optional($d, 'good_code', 50),
            'unit' => self::optional($d, 'unit', 20),
            'dep' => $dep,
        ];
    }

    /** @param mixed $v an order or refund number: a string or an integer, 1-64 characters */
    public static function id($v, string $field): string
    {
        $s = is_int($v) ? (string) $v : (is_string($v) ? self::trim($v) : '');
        if ($s === '' || mb_strlen($s, 'UTF-8') > 64) {
            throw self::bad($field . ' must be a string of 1 to 64 characters');
        }
        return $s;
    }

    private static function line(array $l, string $at): array
    {
        self::known($l, self::LINE_FIELDS, $at);
        $qty = Amount::quantity($l['quantity'] ?? null, $at . '.quantity');
        if ($qty === 0) {
            throw self::bad($at . '.quantity must be above 0');
        }
        if (isset($l['total']) === isset($l['unit_price'])) {
            throw self::bad($at . ' needs either total (what the buyer pays for the line) or unit_price');
        }
        if (isset($l['total'])) {
            $total = Amount::money($l['total'], $at . '.total');
        } else {
            $price = Amount::money($l['unit_price'], $at . '.unit_price');
            if ((float) $price * $qty > Amount::MAX_PRODUCT) {
                throw self::bad($at . ' is too large');
            }
            $total = intdiv($price * $qty + 500, 1000);
        }
        if (strlen((string) $total) > 12) {
            throw self::bad($at . ' is too large');
        }
        $name = $l['name'] ?? null;
        if (!is_string($name) || self::trim($name) === '') {
            throw self::bad($at . '.name is required');
        }
        $key = $l['key'] ?? null;
        $key = is_int($key) ? (string) $key : $key;
        if (!is_string($key) || $key === '' || strlen($key) > 255) {
            throw self::bad($at . '.key is required: your id of the order line, used for partial refunds');
        }
        return [
            'key' => self::utf8($key),
            'name' => self::trim($name),
            'qty_milli' => $qty,
            'total_cents' => $total,
            'discount_cents' => isset($l['discount']) ? Amount::money($l['discount'], $at . '.discount') : 0,
            'sku' => self::optional($l, 'sku', 1000),
            'adg_code' => self::adg($l, $at . '.adg_code'),
        ];
    }

    private static function adg(array $a, string $field): ?string
    {
        $v = self::optional($a, 'adg_code', 100);
        if ($v !== null && !preg_match('/^(\d{4}|\d{2}\.\d{2})$/D', $v)) {
            throw self::bad($field . ' must be 4 digits (goods) or a service code with a dot (63.11)');
        }
        return $v;
    }

    private static function optional(array $a, string $k, int $max): ?string
    {
        $v = $a[$k] ?? null;
        if ($v === null) {
            return null;
        }
        if (!is_string($v)) {
            throw self::bad($k . ' must be a string');
        }
        $v = self::trim($v);
        if (mb_strlen($v, 'UTF-8') > $max) {
            throw self::bad($k . ' is longer than ' . $max . ' characters');
        }
        return $v === '' ? null : $v;
    }

    private static function currency($v): string
    {
        $v = is_string($v) ? strtoupper(self::trim($v)) : '';
        if (!preg_match('/^[A-Z]{3}$/D', $v)) {
            throw self::bad('currency must be a 3-letter code such as AMD');
        }
        return $v;
    }

    private static function paidAt($v): string
    {
        if ($v instanceof \DateTimeInterface) {
            return $v->format('Y-m-d\TH:i:sP');
        }
        if (!is_string($v) || !preg_match(self::PAID_AT, $v)) {
            throw self::bad('paid_at must be a date object or ISO 8601 with a time zone, e.g. 2026-12-17T14:05:00+04:00');
        }
        return $v;
    }

    private static function known(array $a, array $allowed, string $at): void
    {
        foreach ($a as $k => $_) {
            if (!in_array($k, $allowed, true)) {
                throw self::bad("Unknown field \"$k\" in $at; known fields: " . implode(', ', $allowed));
            }
        }
    }

    private static function trim(string $s): string
    {
        return trim(self::utf8($s), " \t\r\n");
    }

    /** Broken UTF-8 becomes U+FFFD, so lengths and bytes are well defined. */
    private static function utf8(string $s): string
    {
        return json_decode(json_encode($s, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private static function bad(string $message): InputException
    {
        return new InputException('invalid_input', $message);
    }
}
