<?php

namespace Modules\Apps\app\Exceptions;

use RuntimeException;

/**
 * A key operation that the key's current state does not allow. Carries the HTTP status
 * the API answers with; the message is safe to show (it never contains a key).
 */
class AppKeyStateException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }

    public static function identifier(): self
    {
        return new self('The application ID identifies the app; it is not a credential and cannot be revoked or rotated.', 422);
    }

    public static function alreadyRevoked(): self
    {
        return new self('This key has already been revoked or rotated.', 409);
    }
}
