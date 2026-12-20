<?php

namespace BobFinances\Hdm\Core\Api;

interface Transport
{
    /**
     * On a network error returns an ApiResponse with status 0 and networkError set.
     *
     * @param array<string,string> $headers
     */
    public function request(string $method, string $url, array $headers, ?string $body): ApiResponse;
}
