<?php

namespace BobFinances\Hdm\Sdk;

use BobFinances\Hdm\Core\Api\ApiResponse;
use BobFinances\Hdm\Core\Api\Transport;

/** cURL, or PHP streams without it. TLS is always verified; redirects are not followed. */
final class HttpTransport implements Transport
{
    /** @var int seconds */
    private $timeout;
    /** @var bool */
    private $curl;

    public function __construct(int $timeout = 30, ?bool $useCurl = null)
    {
        $this->timeout = max(1, $timeout);
        $this->curl = $useCurl !== null ? $useCurl : function_exists('curl_init');
    }

    public function request(string $method, string $url, array $headers, ?string $body): ApiResponse
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        return $this->curl ? $this->viaCurl($method, $url, $lines, $body) : $this->viaStream($method, $url, $lines, $body);
    }

    private function viaCurl(string $method, string $url, array $lines, ?string $body): ApiResponse
    {
        $received = [];
        $ch = curl_init();
        $lines[] = 'Expect:';
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$received): int {
                $received[] = rtrim($line, "\r\n");
                return strlen($line);
            },
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $options);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $error = curl_error($ch);
            return ApiResponse::networkError($error !== '' ? $error : 'The request failed');
        }
        [$status, $parsed] = self::parse($received);
        return new ApiResponse($status, $parsed, (string) $raw);
    }

    private function viaStream(string $method, string $url, array $lines, ?string $body): ApiResponse
    {
        $http = [
            'method' => $method,
            'header' => $lines,
            'timeout' => $this->timeout,
            'ignore_errors' => true,
            'follow_location' => 0,
            'protocol_version' => 1.1,
        ];
        $http['header'][] = 'Connection: close';
        if ($body !== null) {
            $http['content'] = $body;
        }
        $context = stream_context_create(['http' => $http, 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            $e = error_get_last();
            return ApiResponse::networkError($e !== null ? $e['message'] : 'The request failed');
        }
        $raw = stream_get_contents($stream);
        $meta = stream_get_meta_data($stream);
        fclose($stream);
        if ($raw === false || !empty($meta['timed_out'])) {
            return ApiResponse::networkError('The request timed out');
        }
        [$status, $parsed] = self::parse(isset($meta['wrapper_data']) && is_array($meta['wrapper_data']) ? $meta['wrapper_data'] : []);
        return $status === 0 ? ApiResponse::networkError('No HTTP answer') : new ApiResponse($status, $parsed, $raw);
    }

    /** Status and headers of the last header block (a "100 Continue" may come first). */
    private static function parse(array $lines): array
    {
        $status = 0;
        $headers = [];
        foreach ($lines as $line) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m)) {
                $status = (int) $m[1];
                $headers = [];
            } elseif (($p = strpos($line, ':')) !== false) {
                $headers[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
            }
        }
        return [$status, $headers];
    }
}
