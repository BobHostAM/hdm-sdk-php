# Bob Finances e-HDM SDK for PHP

Issue electronic HDM receipts (e-HDM, Armenia) from your own shop, CRM or admin panel. PHP 7.4+, no dependencies.

## Install

```bash
composer require bobhost/hdm-sdk
```

Without Composer: download the archive from https://finances.am/plugins, unpack it and
`require 'hdm-sdk-php/autoload.php';`

## Sale

```php
use BobFinances\Hdm\Sdk\HdmClient;
use BobFinances\Hdm\Sdk\PreparedRequest;

$hdm = new HdmClient($apiKey);

$sale = $hdm->prepareSale([
    'external_id' => '1042',                    // your order number
    'paid_at' => new DateTimeImmutable($order->paidAt),   // or an ISO 8601 string with a time zone
    'lines' => [
        ['key' => 'sku-1', 'name' => 'Tea', 'quantity' => 2, 'total' => '3000.00', 'adg_code' => '0902'],
    ],
    'total' => '3000.00',
    'payment' => 'card',                        // 'cash', or ['cash' => '1000.00'] for a split payment
]);
// INSERT only if this order has no row yet, then read the row back
$stored = $jobs->insertOnce('sale-1042', $sale->toJson());

$result = $hdm->send(PreparedRequest::fromJson($stored));
if ($result->status === 'issued' || $result->status === 'duplicate') {
    // save $result->receiptId() and show $result->receiptUrl()
}
```

## Refund

```php
$lineMap = PreparedRequest::fromJson($stored)->lineMap;

$refund = $hdm->prepareRefund($hdm->receipt($receiptId), $lineMap, '1042-r1', ['sku-1' => 1]);   // one unit
$refund = $hdm->prepareFullRefund($receiptId, '1042-r1');                                       // or everything left
// store it and send it exactly like the sale
```

A complete example with a job table: `examples/shop.php`.

## The one rule

Build the request, **store it before sending**, and send what is stored every time. Then timeouts, double clicks and two
workers still give one receipt.

- Insert the row only if the operation has none yet (a unique key on the order or refund number), then read the row back and
  send that. Never overwrite a stored request: the only exception is `fatal`.
- Take `paid_at` from the payment saved with the order, not from the clock at the moment of sending.
- Never invent a new order number to "try again": a new number is a new receipt. Numbers must differ in more than letter case.
- The column must hold the whole text: `MEDIUMTEXT` in MySQL, `TEXT` in PostgreSQL and SQLite.

## What the status means

| status | meaning | what the shop does |
|---|---|---|
| `issued` | the receipt is issued | save the receipt id and link; done |
| `duplicate` | it was already issued earlier, the receipt is in the answer | the same as `issued` |
| `pending` | automatic issuing is off in the cabinet, it waits there for a click | look it up from time to time with `find` |
| `unconfirmed` | the receipt may exist, there is no confirmation yet | look it up with `find`, or send the same stored request again later |
| `retry` | no answer, a limit or a temporary error | send the same stored request later (after `retryAfter` seconds) |
| `blocked` | the key, the account or a store setting | tell the administrator; the same stored request works once it is fixed |
| `fatal` | the data was refused | show `errorCode` and `message`; correct the data, build the request again with the **same** number and replace the stored one |

`find($request)` gives the receipt of a stored sale or refund request, or null. A found receipt is issued only when its own
`status` is `issued`; `unknown` is still not confirmed, `failed` means nothing was issued.

`send()` makes one HTTP request and does not throw on API or network errors. In a script without a queue pass
`attempts`: it repeats only on `retry`.

## Money

Amounts are decimal strings (`"1500.00"`); if you keep integer cents, use `Amount::cents(150000)`. Floats are refused on purpose. A line takes
`total` (what the buyer pays for the line after its own discount) or the unit price. The line's own `discount` (optional) is
only shown on the receipt, as the law asks from 1 January 2027. The order's `discount` is a discount on the whole
order; the SDK spreads it over the lines. Delivery is a line too. If the lines do not add up to `total` (more than 0.05
apart), you get `InputException` (`reason` is `total_mismatch`) and nothing is sent.

## Refunds

- The tax service allows **one partial refund per receipt line**; after it only the whole rest of that line. Different lines
  do not affect each other. The SDK picks receipt lines that allow the refund; when there are none, the reason is
  `second_partial`.
- Read the sale receipt right before building a refund: refunds made in the cabinet count too.
- A full refund returns everything that is left on the sale.
- Every refund needs its own number, unique in the store.

## Good to know

- Server side only. The API key must never reach a browser or a mobile application.
- Issue receipts from a background job, not inside the checkout: the tax service may need up to 30 seconds.
- Check a key with `me()`. Test keys issue test receipts.
- API reference and all error codes: https://finances.am/docs/api
