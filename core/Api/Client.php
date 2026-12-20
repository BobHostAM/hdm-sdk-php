<?php

namespace BobFinances\Hdm\Core\Api;

final class Client
{
    /** @var Transport */
    private $transport;
    /** @var string */
    private $baseUrl;
    /** @var string */
    private $apiKey;
    /** @var string */
    private $userAgent;

    public function __construct(Transport $transport, string $baseUrl, string $apiKey, string $userAgent)
    {
        $this->transport = $transport;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->apiKey = $apiKey;
        $this->userAgent = $userAgent;
    }

    public function me(): ApiResponse
    {
        return $this->send('GET', '/me', null, null);
    }

    public function createSale(array $payload, string $idemKey): ApiResponse
    {
        return $this->send('POST', '/receipts', $payload, $idemKey);
    }

    public function createRefund(string $saleId, array $payload, string $idemKey): ApiResponse
    {
        return $this->send('POST', '/receipts/' . rawurlencode($saleId) . '/refunds', $payload, $idemKey);
    }

    public function findByExternalId(string $externalId, string $type): ApiResponse
    {
        $path = '/receipts?external_id=' . rawurlencode($externalId) . '&type=' . rawurlencode($type);
        return $this->send('GET', $path, null, null);
    }

    private function send(string $method, string $path, ?array $payload, ?string $idemKey): ApiResponse
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => $this->userAgent,
        ];
        $body = null;
        if ($method === 'POST') {
            $headers['Content-Type'] = 'application/json';
            if ($idemKey !== null) {
                $headers['Idempotency-Key'] = $idemKey;
            }
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($body === false) {
                return ApiResponse::clientError('The request body could not be encoded: ' . json_last_error_msg());
            }
        }
        return $this->transport->request($method, $this->baseUrl . $path, $headers, $body);
    }
}
