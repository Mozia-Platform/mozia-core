<?php

namespace App\Services\Push;

use Modules\Apps\app\Models\Installation;

interface PushProviderInterface
{
    /**
     * Send one push to one installation using the app's resolved credentials.
     *
     * Implementations must never throw for an ordinary provider/transport error: they classify
     * every outcome into a {@see PushResult}, including {@see PushProviderOutcome::Unknown} when
     * acceptance cannot be determined. They must not log token/credential material.
     */
    public function send(Installation $installation, PushPayload $payload, PushProviderCredentials $credentials): PushResult;

    /**
     * The push type this provider handles ('fcm' or 'apns'), matched against the installation's
     * push_type and the configured providers.
     */
    public function supports(): string;
}
