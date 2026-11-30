<?php

namespace App\Services\Push;

use App\Exceptions\Push\PushUnavailableException;
use App\Jobs\SendPushNotificationJob;
use Illuminate\Support\Facades\Log;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\Installation;

class PushService
{
    /** @var array<string, PushProviderInterface> */
    protected array $providers = [];

    public function __construct(
        FcmProvider $fcm,
        ApnsProvider $apns,
        protected PushProviderConfigResolverInterface $configResolver,
    ) {
        $this->registerProvider($fcm);
        $this->registerProvider($apns);
    }

    /**
     * REL-06: no bundled provider can deliver (see PushUnavailableException), so Core 1.0
     * refuses to send rather than queueing jobs that cannot arrive. The providers stay
     * registered so stored installations and their push types keep their meaning.
     */
    public function isAvailable(): bool
    {
        return false;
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
     *
     * @throws PushUnavailableException
     */
    public function sendToUsers(App $app, PushPayload $payload, array $appUserIds, array $channels = []): int
    {
        if (! $this->isAvailable()) {
            throw new PushUnavailableException;
        }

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
     *
     * @throws PushUnavailableException
     */
    public function sendToAll(App $app, PushPayload $payload): int
    {
        if (! $this->isAvailable()) {
            throw new PushUnavailableException;
        }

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
     * Deliver one push to one installation using the app's resolved, per-provider credentials.
     * Returns a structured {@see PushResult} (never a bool) so the caller can classify the outcome
     * and decide on retry / invalid-token cleanup. Credentials are resolved here, at execution
     * time, from the encrypted store — never carried in a job payload.
     */
    public function deliver(Installation $installation, PushPayload $payload): PushResult
    {
        $pushType = $installation->push_type;
        if (! $pushType || ! isset($this->providers[$pushType])) {
            return PushResult::permanent(null, 'no_provider_for_installation');
        }

        $app = $installation->app;
        if ($app === null) {
            return PushResult::permanent(null, 'installation_without_app');
        }

        $credentials = $this->configResolver->resolve($app, $pushType);
        if ($credentials === null) {
            // Fail closed: the app has not configured (or has disabled) this provider. Never fall
            // back to global or another app's credentials.
            return PushResult::permanent(null, 'provider_not_configured');
        }

        return $this->providers[$pushType]->send($installation, $payload, $credentials);
    }

    public function getProvider(string $type): ?PushProviderInterface
    {
        return $this->providers[$type] ?? null;
    }
}
