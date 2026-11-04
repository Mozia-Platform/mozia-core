<?php

namespace App\Services\Push;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Apps\app\Models\Installation;

class FcmProvider implements PushProviderInterface
{
    public function send(Installation $installation, PushPayload $payload): bool
    {
        $serverKey = config('mozia.push.fcm.server_key');

        if (! $serverKey) {
            Log::warning('FCM server key not configured.');

            return false;
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => "key={$serverKey}",
                'Content-Type' => 'application/json',
            ])->post('https://fcm.googleapis.com/fcm/send', [
                'to' => $installation->device_token,
                'notification' => [
                    'title' => $payload->title,
                    'body' => $payload->body,
                ],
                'data' => $payload->data,
            ]);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::error("FCM push failed: {$e->getMessage()}");

            return false;
        }
    }

    public function supports(): string
    {
        return 'fcm';
    }
}
