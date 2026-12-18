<?php

namespace App\Services\Functions;

use RuntimeException;

/** A control-plane error in the Functions Runtime, carrying a stable error code + HTTP status. */
final class FunctionException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
    ) {
        parent::__construct($message);
    }

    public static function isolationUnavailable(string $reason): self
    {
        return new self('FUNCTIONS_ISOLATION_UNAVAILABLE', $reason, 503);
    }
}
