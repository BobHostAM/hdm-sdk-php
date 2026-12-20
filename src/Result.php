<?php

namespace BobFinances\Hdm\Sdk;

use BobFinances\Hdm\Core\Api\ApiResponse;
use BobFinances\Hdm\Core\Api\Outcome;

/** What happened to a sent request. Look at $status first. */
final class Result
{
    /** The receipt is issued: save receiptId() and show receiptUrl(). */
    const ISSUED = 'issued';
    /** It was already issued earlier; $receipt is that receipt. Handle like ISSUED. */
    const DUPLICATE = 'duplicate';
    /** Automatic issuing is off in the cabinet: the request waits there for a click. Look it up later with HdmClient::find(). */
    const PENDING = 'pending';
    /** The receipt may exist. Never build a new request: send the same stored one later, or look it up with HdmClient::find(). */
    const UNCONFIRMED = 'unconfirmed';
    /** Nothing certain yet: send the SAME stored request again later (after $retryAfter seconds when set). */
    const RETRY = 'retry';
    /** The key, the account or a store setting: tell the administrator, and send the SAME stored request again later. */
    const BLOCKED = 'blocked';
    /** The data was refused (see $errorCode, $message, $details): correct it and build the request again with the SAME number. */
    const FATAL = 'fatal';

    private const BLOCKED_CODES = ['unauthenticated', 'account_suspended', 'live_disabled', 'issuing_mode_not_implemented', 'currency_not_allowed'];

    /** @var string */
    public $status;
    /** @var array|null */
    public $receipt;
    /** @var string|null */
    public $errorCode;
    /** @var string for developers, in English */
    public $message;
    /** @var array field errors of validation_failed */
    public $details;
    /** @var int|null seconds */
    public $retryAfter;
    /** @var int 0 when there was no HTTP answer */
    public $httpStatus;

    private function __construct()
    {
    }

    public function receiptId(): ?string
    {
        return isset($this->receipt['id']) ? (string) $this->receipt['id'] : null;
    }

    /** The public receipt page, for the buyer. */
    public function receiptUrl(): ?string
    {
        return isset($this->receipt['url']) && is_string($this->receipt['url']) ? $this->receipt['url'] : null;
    }

    /** @internal */
    public static function fromResponse(ApiResponse $response): self
    {
        $o = Outcome::classify($response);
        $error = isset($response->json['error']) && is_array($response->json['error']) ? $response->json['error'] : [];

        $r = new self();
        $r->status = $o->kind;
        $r->receipt = $o->receipt;
        $r->errorCode = $o->errorCode;
        $r->message = $o->message;
        $r->details = isset($error['details']) && is_array($error['details']) ? $error['details'] : [];
        $r->retryAfter = $o->retryAfter;
        $r->httpStatus = $response->status;

        if ($r->errorCode === 'receipt_pending' || $r->errorCode === 'tax_unknown') {
            $r->status = self::UNCONFIRMED;
            $r->receipt = isset($error['receipt']) && is_array($error['receipt']) ? $error['receipt'] : null;
        } elseif ($r->status === self::FATAL && ($r->errorCode === 'duplicate_external_id' || ($r->httpStatus >= 200 && $r->httpStatus < 300))) {
            // A success whose body was cut or replaced on the way: the receipt may well exist.
            $r->status = self::UNCONFIRMED;
            $r->message = 'The answer could not be read (HTTP ' . $r->httpStatus . ')';
        } elseif ($r->errorCode === 'idempotency_conflict') {
            // Another request with this key was sent before: its receipt may well exist.
            $r->status = self::UNCONFIRMED;
            $r->message .= ' Look the receipt up with find().';
        } elseif (in_array($r->errorCode, self::BLOCKED_CODES, true)) {
            $r->status = self::BLOCKED;
        } elseif ($r->errorCode === 'sale_unresolved' || ($r->status === self::FATAL && $r->errorCode === null)) {
            // The sale or an earlier refund is not confirmed yet; or the answer is not from the API (proxy, firewall).
            $r->status = self::RETRY;
        } elseif ($r->receipt !== null) {
            $receiptStatus = Outcome::receiptStatus($r->receipt);
            if ($receiptStatus === Outcome::RECEIPT_FAILED) {
                $r->status = self::FATAL;
                $r->errorCode = 'receipt_failed';
                $r->message = 'receipt_failed: the tax service refused this receipt';
            } elseif ($receiptStatus !== Outcome::RECEIPT_ISSUED) {
                $r->status = self::UNCONFIRMED;
            }
        }
        return $r;
    }

    /** The API compares numbers without regard to case: the receipt of order "AB-1" is not the receipt of "ab-1". @internal */
    public function expecting(string $externalId): self
    {
        if ($this->receipt !== null && ($this->receipt['external_id'] ?? $externalId) !== $externalId) {
            $this->status = self::FATAL;
            $this->errorCode = 'external_id_conflict';
            $this->message = 'external_id_conflict: this number belongs to the receipt of "' . $this->receipt['external_id'] . '"; numbers must differ in more than case';
            $this->receipt = null;
        }
        return $this;
    }
}
