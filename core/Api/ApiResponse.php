<?php

namespace BobFinances\Hdm\Core\Api;

final class ApiResponse
{
    /** @var int */
    public $status;
    /** @var array<string,string> keys lower-case */
    public $headers;
    /** @var array|null */
    public $json;
    /** @var string */
    public $raw;
    /** @var string|null */
    public $networkError;
    /** @var string|null set when the request was never sent (the body could not be built): not retried */
    public $clientError;

    public function __construct(int $status, array $headers = [], string $raw = '', ?string $networkError = null)
    {
        $this->status = $status;
        $this->headers = array_change_key_case($headers, CASE_LOWER);
        $this->raw = $raw;
        $this->networkError = $networkError;
        $decoded = $raw === '' ? null : json_decode($raw, true);
        $this->json = is_array($decoded) ? $decoded : null;
    }

    public static function networkError(string $message): self
    {
        return new self(0, [], '', $message);
    }

    public static function clientError(string $message): self
    {
        $r = new self(0, [], '', null);
        $r->clientError = $message;
        return $r;
    }
}
