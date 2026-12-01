<?php

namespace App\Exceptions\Push;

use RuntimeException;

/**
 * Push-04 idempotency: an idempotency key was reused with a DIFFERENT request (a different
 * payload, target or schedule). Returning the earlier, unrelated notification would be a silent,
 * surprising mis-send, so the reuse is rejected with 409 instead.
 *
 * A repeat with the SAME normalized request is still a safe replay and returns the existing
 * notification unchanged -- only a changed request conflicts.
 */
class IdempotencyConflictException extends RuntimeException
{
    public const ERROR_CODE = 'PUSH_IDEMPOTENCY_CONFLICT';

    public const MESSAGE = 'This idempotency key was already used for a different notification. Use a new key or resend the identical request.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
