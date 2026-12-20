<?php

namespace BobFinances\Hdm\Sdk;

/** A read request (me, receipt, findSale, findRefund) failed; $result says why and whether a retry makes sense. */
final class ApiException extends \RuntimeException
{
    /** @var Result */
    public $result;

    public function __construct(Result $result)
    {
        parent::__construct($result->message !== '' ? $result->message : 'Request failed');
        $this->result = $result;
    }
}
