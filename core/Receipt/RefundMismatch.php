<?php

namespace BobFinances\Hdm\Core\Receipt;

/** A refund that cannot be mapped onto the sale receipt; the reason and the line key let callers word the note. */
final class RefundMismatch extends \InvalidArgumentException
{
    const UNKNOWN_LINE = 'unknown_line';
    const EXCEEDS = 'exceeds';
    const COLLAPSED_PARTIAL = 'collapsed_partial';

    /** @var string */
    private $reason;
    /** @var string */
    private $key;
    /** @var int */
    private $soldMilli;

    public function __construct(string $reason, string $key, string $message, int $soldMilli = 0)
    {
        parent::__construct($message);
        $this->reason = $reason;
        $this->key = $key;
        $this->soldMilli = $soldMilli;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    /** Order quantity of the collapsed line (COLLAPSED_PARTIAL), in thousandths. */
    public function getSoldMilli(): int
    {
        return $this->soldMilli;
    }
}
