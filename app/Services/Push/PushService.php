<?php

namespace App\Services\Push;

use App\Exceptions\Push\PushUnavailableException;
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
     * Whether THIS deployment can deliver push at all. Since Core 1.3.0 the bundled FCM HTTP v1 and
     * APNs providers can deliver, so this is true by default and acts only as a deployment-wide
     * kill switch (MOZIA_PUSH_AVAILABLE=false). It is NOT per-app availability: an app with no
     * enabled, configured provider still gets 501 PUSH_UNAVAILABLE from NotificationService::create,
     * which is where per-app gating belongs. The flag keeps the Dashboard and nav honest about a
     * deployment that has deliberately turned push off.
     */
    public function isAvailable(): bool
    {
        return (bool) config('mozia.push.available', true);
    }

    public function registerProvider(PushProviderInterface $provider): void
    {
        $this->providers[$provider->supports()] = $provider;
    }

    // Fan-out (targeting specific users / channels / all) moved to NotificationService in Push-04,
    // which persists a notification request + per-installation delivery rows and dispatches after
    // commit. PushService now owns only single-installation delivery (the worker path) and provider
    // registration; it never queues provider calls itself.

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
