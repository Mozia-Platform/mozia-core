<?php

namespace App\Services\Push;

use Modules\Apps\app\Models\Installation;

interface PushProviderInterface
{
    /**
     * Send a push notification to a single installation.
     *
     * @return bool Whether the send was successful.
     */
    public function send(Installation $installation, PushPayload $payload): bool;

    /**
     * The push type this provider handles (e.g. 'fcm', 'apns').
     */
    public function supports(): string;
}
