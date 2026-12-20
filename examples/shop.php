<?php
/**
 * A complete small example: an order table, a receipt issued from a background job, a partial refund.
 *
 *   HDM_API_KEY=hdm_test_... php examples/shop.php
 *
 * HDM_BASE_URL overrides the API address. Use a test key: every run issues test receipts.
 */
require is_file(__DIR__ . '/../vendor/autoload.php') ? __DIR__ . '/../vendor/autoload.php' : __DIR__ . '/../autoload.php';

use BobFinances\Hdm\Sdk\ApiException;
use BobFinances\Hdm\Sdk\HdmClient;
use BobFinances\Hdm\Sdk\PreparedRequest;
use BobFinances\Hdm\Sdk\Result;

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
// One row per operation: the sale of an order, or one refund. The primary key is what stops a second receipt.
$db->exec("CREATE TABLE hdm_jobs (id TEXT PRIMARY KEY, request TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'new',
    receipt_id TEXT, receipt_url TEXT, error TEXT, attempts INTEGER NOT NULL DEFAULT 0, next_at INTEGER NOT NULL DEFAULT 0)");

$hdm = new HdmClient((string) getenv('HDM_API_KEY'), array_filter(['base_url' => getenv('HDM_BASE_URL')]) + [
    'defaults' => ['adg_code' => '6311', 'unit' => 'pc'],
]);

/**
 * Call it when the order is paid (and for a refund). It only stores the request, so the checkout stays fast.
 * A stored request is never replaced, except after "fatal": then the corrected one, with the same number, takes its place.
 */
function enqueue(PDO $db, string $id, PreparedRequest $request): void
{
    $db->prepare("INSERT INTO hdm_jobs (id, request) VALUES (?, ?) ON CONFLICT (id) DO UPDATE
        SET request = excluded.request, status = 'new', attempts = 0, next_at = 0 WHERE status = 'fatal'")->execute([$id, $request->toJson()]);
}

/** Run it from cron every minute. Two runs at once are harmless: the same request gives the same receipt. */
function run_jobs(PDO $db, HdmClient $hdm): void
{
    $jobs = $db->prepare("SELECT * FROM hdm_jobs WHERE status NOT IN ('issued', 'fatal') AND next_at <= ?");
    $jobs->execute([time()]);
    foreach ($jobs->fetchAll(PDO::FETCH_ASSOC) as $job) {
        // Always the stored text: the same body and the same key, however many times it is sent.
        $request = PreparedRequest::fromJson($job['request']);
        $status = $job['status'];
        $receipt = null;
        $error = null;
        $wait = min(3600, 60 * 2 ** min(6, (int) $job['attempts']));
        if ($status === Result::PENDING || $status === Result::UNCONFIRMED) {
            try {
                $receipt = $hdm->find($request);
            } catch (ApiException $e) {
                $error = $e->getMessage();
            }
        }
        if ($receipt !== null && $receipt['status'] === 'issued') {
            $status = Result::ISSUED;
        } elseif ($status !== Result::PENDING && $error === null) {
            $result = $hdm->send($request);
            $status = $result->status === Result::DUPLICATE ? Result::ISSUED : $result->status;
            $receipt = $result->receipt;
            $error = $result->message;
            $wait = max($wait, $result->retryAfter ?? 0);
        }
        // "issued" is final: a slower run must not overwrite it.
        $db->prepare("UPDATE hdm_jobs SET status = ?, receipt_id = ?, receipt_url = ?, error = ?, attempts = attempts + 1, next_at = ? WHERE id = ? AND status <> 'issued'")
            ->execute([$status, $receipt['id'] ?? null, $receipt['url'] ?? null, $error, time() + $wait, $job['id']]);
        echo "{$job['id']}: $status " . ($receipt['url'] ?? $error) . "\n";
        // Show "blocked" and "fatal" jobs, and any job older than a day, to the shop's administrator.
    }
}

function job(PDO $db, string $id): array
{
    $q = $db->prepare('SELECT * FROM hdm_jobs WHERE id = ?');
    $q->execute([$id]);
    return $q->fetch(PDO::FETCH_ASSOC);
}

// --- an order is paid ---------------------------------------------------------------------------------------------
$orderId = 'demo-' . bin2hex(random_bytes(4));
enqueue($db, "sale-$orderId", $hdm->prepareSale([
    'external_id' => $orderId,
    'paid_at' => new DateTimeImmutable(),   // in a shop: the payment time saved with the order
    'lines' => [
        ['key' => 'tea', 'name' => 'Թեյ / Tea', 'quantity' => 3, 'total' => '4500.00', 'sku' => 'TEA-1'],
        ['key' => 'cup', 'name' => 'Բաժակ / Cup', 'quantity' => 1, 'unit_price' => '2000.00'],
        ['key' => 'delivery', 'name' => 'Առաքում / Delivery', 'quantity' => 1, 'total' => '1000.00'],
    ],
    'discount' => '500.00',
    'total' => '7000.00',
    'payment' => 'card',
]));
run_jobs($db, $hdm);

// --- the buyer returns one tea ------------------------------------------------------------------------------------
$sale = job($db, "sale-$orderId");
if ($sale['status'] === Result::ISSUED) {
    $lineMap = PreparedRequest::fromJson($sale['request'])->lineMap;
    enqueue($db, "refund-$orderId-1", $hdm->prepareRefund($hdm->receipt($sale['receipt_id']), $lineMap, "$orderId-r1", ['tea' => 1]));
    run_jobs($db, $hdm);

    // --- and later everything else ---
    enqueue($db, "refund-$orderId-2", $hdm->prepareFullRefund($sale['receipt_id'], "$orderId-r2"));
    run_jobs($db, $hdm);
}
