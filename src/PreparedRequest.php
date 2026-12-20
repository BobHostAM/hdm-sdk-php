<?php

namespace BobFinances\Hdm\Sdk;

/**
 * A request frozen once: the exact body and its Idempotency-Key. Store toJson() BEFORE the first send and send the stored
 * one every time: however often it is sent, there is one receipt.
 */
final class PreparedRequest
{
    const SALE = 'sale';
    const REFUND = 'refund';

    /** @var string sale | refund */
    public $kind;
    /** @var string path under the API base URL */
    public $path;
    /** @var string */
    public $externalId;
    /** @var string */
    public $idempotencyKey;
    /** @var string the JSON body, sent byte for byte */
    public $body;
    /** @var array [line key => [[receipt line, order quantity, receipt quantity], ...]]: keep it for partial refunds */
    public $lineMap;

    /** @internal use HdmClient::prepareSale(), prepareRefund(), prepareFullRefund() or fromJson() */
    public function __construct(string $kind, string $path, string $externalId, string $idempotencyKey, string $body, array $lineMap = [])
    {
        $this->kind = $kind;
        $this->path = $path;
        $this->externalId = $externalId;
        $this->idempotencyKey = $idempotencyKey;
        $this->body = $body;
        $this->lineMap = $lineMap;
    }

    public function toJson(): string
    {
        return Json::encode([
            'v' => 1,
            'kind' => $this->kind,
            'path' => $this->path,
            'external_id' => $this->externalId,
            'idempotency_key' => $this->idempotencyKey,
            'body' => $this->body,
            'line_map' => (object) $this->lineMap,
        ]);
    }

    public static function fromJson(string $json): self
    {
        $d = json_decode($json, true);
        $ok = is_array($d) && ($d['v'] ?? null) === 1 && is_array($d['line_map'] ?? null)
            && in_array($d['kind'] ?? null, [self::SALE, self::REFUND], true);
        foreach (['path', 'external_id', 'idempotency_key', 'body'] as $k) {
            $ok = $ok && is_string($d[$k] ?? null) && $d[$k] !== '';
        }
        if (!$ok || !preg_match('#^/receipts(/[A-Za-z0-9%._~-]+/refunds)?$#D', $d['path'])) {
            throw new InputException('invalid_input', 'Not a stored PreparedRequest (the text may be cut: use a large column, MEDIUMTEXT in MySQL)');
        }
        return new self($d['kind'], $d['path'], $d['external_id'], $d['idempotency_key'], $d['body'], $d['line_map']);
    }
}
