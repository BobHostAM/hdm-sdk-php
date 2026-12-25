<?php

namespace BobFinances\Hdm\Sdk;

use BobFinances\Hdm\Core\Api\Transport;
use BobFinances\Hdm\Core\Receipt\PayloadBuilder;
use BobFinances\Hdm\Core\Receipt\PayloadMismatch;

/**
 * Electronic HDM receipts through the Bob Finances API. Server side only: never ship the API key to a browser.
 *
 *   $sale = $hdm->prepareSale($order);      // 1. build
 *   insert_once($orderId, $sale->toJson()); // 2. store BEFORE sending; a stored request is never replaced
 *   $result = $hdm->send($stored);          // 3. send what is stored; on "retry" send it again later
 */
final class HdmClient
{
    const VERSION = '1.0.1';
    const BASE_URL = 'https://finances.am/api/hdm/v1';
    /** In-process retries never wait longer than this many seconds at once. */
    const MAX_WAIT = 60;

    /** @var string */
    private $apiKey;
    /** @var string */
    private $baseUrl;
    /** @var array */
    private $defaults;
    /** @var Transport */
    private $transport;
    /** @var string */
    private $userAgent;

    /**
     * @param array $options base_url; timeout (seconds, 30); defaults: adg_code, good_code, unit, dep for lines without
     *   their own; transport: your own Core\Api\Transport; user_agent: your application's name
     */
    public function __construct(
        #[\SensitiveParameter]
        string $apiKey,
        array $options = []
    )
    {
        $apiKey = trim($apiKey);
        if (!preg_match('/^[\x21-\x7e]+$/D', $apiKey)) {
            throw new InputException('invalid_input', 'The API key is empty or has unexpected characters');
        }
        foreach ($options as $k => $_) {
            if (!in_array($k, ['base_url', 'timeout', 'defaults', 'transport', 'user_agent'], true)) {
                throw new InputException('invalid_input', "Unknown option \"$k\"");
            }
        }
        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim((string) ($options['base_url'] ?? self::BASE_URL), '/');
        if (!preg_match('#^(https://|http://(localhost|127\.0\.0\.1)(:\d+)?(/|$))#', $this->baseUrl)) {
            throw new InputException('invalid_input', 'base_url must start with https://');
        }
        $this->defaults = OrderInput::defaults($options['defaults'] ?? []);
        $this->transport = $options['transport'] ?? new HttpTransport((int) ($options['timeout'] ?? 30));
        $app = preg_replace('/[^\x20-\x7e]/', '', (string) ($options['user_agent'] ?? ''));
        $this->userAgent = trim('bob-hdm-sdk-php/' . self::VERSION . ' ' . $app);
    }

    /**
     * Builds the sale request of a paid order. Nothing is sent.
     *
     * @param array $order external_id; paid_at; lines: [key, name, quantity, total or unit_price, sku, adg_code];
     *   total (what the buyer paid); payment: "card", "cash" or ["cash" => "1000.00"] for a split; optional currency
     *   (AMD), discount (on the whole order), email, tin. Money is always a decimal string.
     * @throws InputException
     */
    public function prepareSale(array $order, ?string $idempotencyKey = null): PreparedRequest
    {
        $neutral = OrderInput::order($order);
        $tin = OrderInput::tin($order);
        try {
            $built = PayloadBuilder::build($neutral, $this->defaults);
        } catch (PayloadMismatch $e) {
            throw new InputException($e->getReason(), $e->getMessage(), $e);
        }
        $payload = $built['payload'];
        if ($tin !== null) {
            $items = $payload['items'];
            unset($payload['items']);
            $payload['customer'] = ($payload['customer'] ?? []) + ['tin' => $tin];
            $payload['items'] = $items;
        }
        return new PreparedRequest(PreparedRequest::SALE, '/receipts', $neutral['external_id'],
            self::key('sale', $neutral['external_id'], $idempotencyKey), Json::encode($payload), $built['line_map']);
    }

    /**
     * Builds a partial refund. $refundId is your number of this refund, unique in the store.
     *
     * The tax service allows ONE partial refund per receipt line; after it only the whole rest of that line.
     * The SDK picks receipt lines that allow it, and throws reason "second_partial" when there are none.
     *
     * @param array $saleReceipt the FRESH sale receipt: receipt() or findSale(), read right before this call
     * @param array $lineMap lineMap of the stored sale request
     * @param array $lines [line key => quantity to refund now]
     * @throws InputException
     */
    public function prepareRefund(array $saleReceipt, array $lineMap, string $refundId, array $lines, ?string $idempotencyKey = null): PreparedRequest
    {
        $quantities = [];
        foreach ($lines as $key => $q) {
            $quantities[$key] = Amount::quantity($q, 'lines.' . $key);
        }
        $items = RefundPlan::items($saleReceipt, $lineMap, $quantities);
        return $this->refund((string) ($saleReceipt['id'] ?? ''), $refundId, ['items' => $items], $idempotencyKey);
    }

    /** Builds a refund of everything not refunded yet on the sale. */
    public function prepareFullRefund(string $saleReceiptId, string $refundId, ?string $idempotencyKey = null): PreparedRequest
    {
        return $this->refund($saleReceiptId, $refundId, [], $idempotencyKey);
    }

    /**
     * Sends a prepared request once. Safe to repeat with the same stored request; never throws on an API or network error.
     *
     * @param array $options attempts: more than 1 repeats on "retry" inside this call (for scripts without a queue)
     */
    public function send(PreparedRequest $request, array $options = []): Result
    {
        $attempts = max(1, (int) ($options['attempts'] ?? 1));
        for ($n = 1; ; $n++) {
            $result = $this->request('POST', $request->path, $request->body, $request->idempotencyKey)->expecting($request->externalId);
            $wait = $result->retryAfter !== null ? $result->retryAfter : 2 ** ($n - 1);
            if ($result->status !== Result::RETRY || $n >= $attempts || $wait > self::MAX_WAIT) {
                return $result;
            }
            sleep($wait);
        }
    }

    /** The organization, store and limits of the key: use it to check the key. @throws ApiException */
    public function me(): array
    {
        return $this->read('/me');
    }

    /** A receipt by its id, null when there is none. @throws ApiException */
    public function receipt(string $id): ?array
    {
        return $this->read('/receipts/' . rawurlencode($id), true);
    }

    /**
     * The receipt of a stored request (sale or refund), null when there is none yet. It is issued only when its "status"
     * is "issued"; "unknown" is not confirmed yet, "failed" means nothing was issued.
     *
     * @throws ApiException
     */
    public function find(PreparedRequest $request): ?array
    {
        return $this->lookup($request->externalId, $request->kind);
    }

    /** The sale receipt of your order, null when there is none. Check its "status". @throws ApiException */
    public function findSale(string $externalId): ?array
    {
        return $this->lookup($externalId, PreparedRequest::SALE);
    }

    /** The refund receipt with your refund number, null when there is none. @throws ApiException */
    public function findRefund(string $refundId): ?array
    {
        return $this->lookup($refundId, PreparedRequest::REFUND);
    }

    /**
     * Quantities already refunded per order line, e.g. to show what is left to refund.
     *
     * @param array $saleReceipt the fresh sale receipt: receipt() or findSale()
     */
    public static function refunded(array $saleReceipt, array $lineMap): array
    {
        return RefundPlan::refunded($saleReceipt, $lineMap);
    }

    /** Keeps the API key out of var_dump(), print_r() and error trackers. */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'apiKey' => '***'];
    }

    private function refund(string $saleReceiptId, string $refundId, array $extra, ?string $idempotencyKey): PreparedRequest
    {
        $saleReceiptId = trim($saleReceiptId);
        if (!preg_match('/^[A-Za-z0-9_-]+$/D', $saleReceiptId)) {
            throw new InputException('invalid_input', 'saleReceiptId must be the id of the sale receipt (Result::receiptId())');
        }
        $refundId = OrderInput::id($refundId, 'refundId');
        return new PreparedRequest(PreparedRequest::REFUND, '/receipts/' . $saleReceiptId . '/refunds', $refundId,
            self::key('refund', $refundId, $idempotencyKey), Json::encode(['external_id' => $refundId] + $extra));
    }

    /** One constant key per operation. Characters that are not safe in a header are replaced by a hash of the id. */
    private static function key(string $kind, string $id, ?string $own): string
    {
        if ($own !== null) {
            if (!preg_match('/^[\x21-\x7e]{1,255}$/D', $own)) {
                throw new InputException('invalid_input', 'The idempotency key must be 1-255 printable ASCII characters without spaces');
            }
            return $own;
        }
        return 'sdk-' . $kind . '-' . (preg_match('/^[A-Za-z0-9._:#\/-]+$/D', $id) ? $id : 'h-' . hash('sha256', $id));
    }

    private function lookup(string $externalId, string $type): ?array
    {
        $id = OrderInput::id($externalId, 'external_id');
        $first = $this->read('/receipts?external_id=' . rawurlencode($id) . '&type=' . $type)['data'][0] ?? null;
        // The API compares numbers without regard to case: "ab-1" would give the receipt of "AB-1".
        return is_array($first) && ($first['external_id'] ?? $id) === $id ? $first : null;
    }

    private function read(string $path, bool $nullOn404 = false): ?array
    {
        $response = $this->transport->request('GET', $this->baseUrl . $path, $this->headers(), null);
        if ($response->status === 200 && $response->json !== null) {
            return $response->json;
        }
        $result = Result::fromResponse($response);
        if ($nullOn404 && $result->httpStatus === 404 && $result->errorCode === 'not_found') {
            return null;
        }
        throw new ApiException($result);
    }

    private function request(string $method, string $path, string $body, string $idempotencyKey): Result
    {
        $headers = $this->headers() + ['Content-Type' => 'application/json', 'Idempotency-Key' => $idempotencyKey];
        return Result::fromResponse($this->transport->request($method, $this->baseUrl . $path, $headers, $body));
    }

    private function headers(): array
    {
        return ['Authorization' => 'Bearer ' . $this->apiKey, 'Accept' => 'application/json', 'User-Agent' => $this->userAgent];
    }
}
