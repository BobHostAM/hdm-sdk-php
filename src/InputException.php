<?php

namespace BobFinances\Hdm\Sdk;

/** The order or refund data is wrong. Nothing was sent: fix the data, a retry will not help. */
final class InputException extends \InvalidArgumentException
{
    /**
     * @var string invalid_input | total_mismatch | zero_total | too_many_items | unknown_line | exceeds |
     *   collapsed_partial | second_partial
     */
    public $reason;

    public function __construct(string $reason, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->reason = $reason;
    }
}
