<?php

namespace BobFinances\Hdm\Core\Api;

final class Outcome
{
    const ISSUED = 'issued';
    const DUPLICATE = 'duplicate';
    const RETRY = 'retry';
    const FATAL = 'fatal';
    /** The store has automatic issuing off: the server queued the request for manual issuing (HTTP 202). Not an error. */
    const PENDING = 'pending';

    /** Receipt statuses (receiptStatus()): only "issued" counts as issued. */
    const RECEIPT_ISSUED = 'issued';
    const RECEIPT_FAILED = 'failed';
    const RECEIPT_UNKNOWN = 'unknown';

    /** @var string */
    public $kind;
    /** @var array|null */
    public $receipt;
    /** @var string|null */
    public $errorCode;
    /** @var string */
    public $message;
    /** @var int|null */
    public $retryAfter;

    private function __construct(string $kind, ?array $receipt, ?string $errorCode, string $message, ?int $retryAfter)
    {
        $this->kind = $kind;
        $this->receipt = $receipt;
        $this->errorCode = $errorCode;
        $this->message = $message;
        $this->retryAfter = $retryAfter;
    }

    public static function classify(ApiResponse $r): Outcome
    {
        if ($r->clientError !== null) {
            return new self(self::FATAL, null, null, $r->clientError, null);
        }
        $status = $r->status;
        if ($status === 0) {
            return new self(self::RETRY, null, null, (string) $r->networkError, null);
        }

        $json = $r->json;
        $code = null;
        $message = 'HTTP ' . $status;
        if (is_array($json) && isset($json['error']) && is_array($json['error'])) {
            $err = $json['error'];
            $code = isset($err['code']) && is_string($err['code']) ? $err['code'] : null;
            if ($code !== null) {
                $text = isset($err['message']) && is_string($err['message']) ? $err['message'] : '';
                $message = $code . ': ' . $text;
            }
        }

        if (($status === 200 || $status === 201) && is_array($json) && self::hasId($json)) {
            return new self(self::ISSUED, $json, null, '', null);
        }

        // 202: the store's auto-issue is off, the server queued the request for manual issuing in the cabinet.
        if ($status === 202 && is_array($json) && isset($json['status']) && $json['status'] === 'pending') {
            return new self(self::PENDING, null, null, (string) ($json['message'] ?? ''), null);
        }

        if ($status === 409 && $code === 'duplicate_external_id') {
            $receipt = isset($json['error']['receipt']) && is_array($json['error']['receipt'])
                ? $json['error']['receipt'] : null;
            if ($receipt !== null && self::hasId($receipt)) {
                return new self(self::DUPLICATE, $receipt, $code, $message, null);
            }
            return new self(self::FATAL, null, $code, $message, null);
        }

        if ($status === 429) {
            $retryAfter = null;
            if (isset($r->headers['retry-after']) && ctype_digit(trim((string) $r->headers['retry-after']))) {
                $retryAfter = (int) trim((string) $r->headers['retry-after']);
            }
            return new self(self::RETRY, null, $code, $message, $retryAfter);
        }

        if ($status >= 500 || ($status === 409 && $code === 'request_in_progress')) {
            return new self(self::RETRY, null, $code, $message, null);
        }

        return new self(self::FATAL, null, $code, $message, null);
    }

    /** issued | failed | unknown (anything else, a missing status included). */
    public static function receiptStatus(array $receipt): string
    {
        $status = isset($receipt['status']) && is_string($receipt['status']) ? $receipt['status'] : '';
        if ($status === self::RECEIPT_ISSUED || $status === self::RECEIPT_FAILED) {
            return $status;
        }
        return self::RECEIPT_UNKNOWN;
    }

    private static function hasId(array $receipt): bool
    {
        return isset($receipt['id']) && (is_string($receipt['id']) || is_int($receipt['id'])) && (string) $receipt['id'] !== '';
    }
}
