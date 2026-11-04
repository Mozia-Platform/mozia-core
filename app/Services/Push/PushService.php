<?php

namespace App\Services\Push;

use App\Jobs\SendPushNotificationJob;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\Installation;

class PushService
{
    /** @var array<string, PushProviderInterface> */
    protected array $providers = [];

    public function __construct(FcmProvider $fcm, ApnsProvider $apns)
    {
        $this->registerProvider($fcm);
        $this->registerProvider($apns);
    }

    public function registerProvider(PushProviderInterface $provider): void
    {
        $this->providers[$provider->supports()] = $provider;
    }

    /**
     * Queue push notifications to specific app users.
     *
     * @param  array<int>  $appUserIds
     * @param  array<string>  $channels  Optional channel/topic filter
     */
    public function sendToUsers(App $app, PushPayload $payload, array $appUserIds, array $channels = []): int
    {
        $query = Installation::query()
            ->where('app_id', $app->id)
            ->whereIn('app_user_id', $appUserIds);

        if (! empty($channels)) {
            $query->whereIn('device_type', $channels);
        }

        $count = 0;
        $query->chunk(100, function ($installations) use ($payload, &$count): void {
            foreach ($installations as $installation) {
                SendPushNotificationJob::dispatch($installation->id, $payload->toArray());
                $count++;
            }
        });

        return $count;
    }

    /**
     * Queue push notification to all installations for an app.
     */
    public function sendToAll(App $app, PushPayload $payload): int
    {
        $count = 0;

        Installation::query()
            ->where('app_id', $app->id)
            ->whereNotNull('device_token')
            ->chunk(100, function ($installations) use ($payload, &$count): void {
                foreach ($installations as $installation) {
                    SendPushNotificationJob::dispatch($installation->id, $payload->toArray());
                    $count++;
                }
            });

        return $count;
    }

    /**
     * Send a push notification directly (synchronous, used by the job).
     */
    public function deliver(Installation $installation, PushPayload $payload): bool
    {
        $pushType = $installation->push_type;

        if (! $pushType || ! isset($this->providers[$pushType])) {
            return false;
        }

        return $this->providers[$pushType]->send($installation, $payload);
    }

    public function getProvider(string $type): ?PushProviderInterface
    {
        return $this->providers[$type] ?? null;
    }
}
