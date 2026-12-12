<?php

namespace App\Services\Webhooks\Transport;

use RuntimeException;

/**
 * Thrown when a webhook destination URL is rejected by the SSRF/network policy (bad scheme,
 * port, embedded credentials, or a host that resolves to a blocked address). The message is a
 * short safe reason code suitable for surfacing to an operator; it never contains a secret.
 */
final class WebhookDestinationException extends RuntimeException
{
    public function __construct(public readonly string $reasonCode, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reasonCode);
    }
}
