<?php

namespace BobFinances\Hdm\Sdk;

/** @internal the same bytes as JSON.stringify in the Node SDK; broken UTF-8 becomes U+FFFD */
final class Json
{
    public static function encode($value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            throw new InputException('invalid_input', 'The data could not be encoded: ' . json_last_error_msg());
        }
        return $json;
    }
}
