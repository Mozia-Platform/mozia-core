<?php

namespace Modules\Apps\app\Exceptions;

use RuntimeException;

/**
 * Thrown when a device-token registration would bind a token that is already owned by a DIFFERENT
 * app user to the caller. A push token is proof of possession of a device, NOT proof of ownership
 * of someone else's installation: presenting a token that still belongs to another, un-logged-out
 * user must never transfer that installation. Callers resolve this explicitly — the self-service
 * route answers 409, and the login/signup path proceeds without binding the device — so a conflict
 * can never silently steal an installation or leave authentication partially committed.
 */
class InstallationOwnershipConflictException extends RuntimeException
{
    public const ERROR_CODE = 'INSTALLATION_OWNERSHIP_CONFLICT';

    public function __construct(string $message = 'This device token is already registered to another user.')
    {
        parent::__construct($message);
    }
}
