<?php

namespace App\Services\Functions\Broker;

use RuntimeException;

/** A broker op that must be answered to the function as a structured error (never a 500). */
final class FunctionBrokerException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
