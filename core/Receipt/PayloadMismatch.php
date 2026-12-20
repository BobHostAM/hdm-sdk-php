<?php

namespace BobFinances\Hdm\Core\Receipt;

final class PayloadMismatch extends \RuntimeException
{
    const TOTAL_MISMATCH = 'total_mismatch';
    const ZERO_TOTAL = 'zero_total';
    const TOO_MANY_ITEMS = 'too_many_items';

    /** @var string */
    private $reason;

    public function __construct(string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
        $this->reason = $reason;
    }

    /** 'total_mismatch', 'zero_total' or 'too_many_items' */
    public function getReason(): string
    {
        return $this->reason;
    }
}
