<?php

namespace App\Jobs;

use App\Services\Push\PushPayload;
use App\Services\Push\PushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\Apps\app\Models\Installation;

class SendPushNotificationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $backoff = 10;

    /**
     * @param  array<string, mixed>  $payloadData
     */
    public function __construct(
        public int $installationId,
        public array $payloadData,
    ) {}

    public function handle(PushService $pushService): void
    {
        $installation = Installation::query()->find($this->installationId);

        if (! $installation) {
            Log::warning("Push job: installation {$this->installationId} not found, skipping.");

            return;
        }

        $payload = new PushPayload(
            title: $this->payloadData['title'] ?? '',
            body: $this->payloadData['body'] ?? '',
            data: $this->payloadData['data'] ?? [],
        );

        $pushService->deliver($installation, $payload);
    }
}
