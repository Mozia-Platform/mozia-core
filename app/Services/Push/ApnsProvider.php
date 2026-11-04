<?php

namespace App\Services\Push;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Apps\app\Models\Installation;

class ApnsProvider implements PushProviderInterface
{
    public function send(Installation $installation, PushPayload $payload): bool
    {
        $teamId = config('mozia.push.apns.team_id');
        $keyId = config('mozia.push.apns.key_id');
        $bundleId = config('mozia.push.apns.bundle_id');

        if (! $teamId || ! $keyId) {
            Log::warning('APNS credentials not configured.');

            return false;
        }

        $environment = config('mozia.push.apns.sandbox', true) ? 'sandbox' : 'production';
        $host = $environment === 'sandbox'
            ? 'https://api.sandbox.push.apple.com'
            : 'https://api.push.apple.com';

        try {
            $response = Http::withHeaders([
                'apns-topic' => $bundleId,
                'apns-push-type' => 'alert',
            ])->post("{$host}/3/device/{$installation->device_token}", [
                'aps' => [
                    'alert' => [
                        'title' => $payload->title,
                        'body' => $payload->body,
                    ],
                    'sound' => 'default',
                ],
                'data' => $payload->data,
            ]);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::error("APNS push failed: {$e->getMessage()}");

            return false;
        }
    }

    public function supports(): string
    {
        return 'apns';
    }
}
