<?php

namespace App\Exceptions\Push;

use RuntimeException;

/**
 * REL-06: push delivery is not part of Mozia Core 1.0.
 *
 * The bundled providers cannot deliver: FcmProvider speaks the legacy FCM HTTP API
 * (`fcm/send` with a server key), which Google shut down, and ApnsProvider posts to
 * APNs without the provider token APNs requires. Answering "queued" for work that can
 * never arrive was the defect, so sending is refused before anything is queued.
 */
class PushUnavailableException extends RuntimeException
{
    public const ERROR_CODE = 'PUSH_UNAVAILABLE';

    public const MESSAGE = 'Push delivery is not available in Mozia Core 1.0. No notification was queued.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
