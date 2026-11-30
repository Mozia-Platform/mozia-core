<?php

namespace App\Services\Push;

use App\Models\PushProviderConfig;
use Modules\Apps\app\Models\App;

/**
 * The open-source default resolver (Push-02): reads the app's own enabled configuration from the
 * encrypted `push_provider_configs` store and decrypts it at execution time. It never returns
 * another app's configuration and never falls back to a global key — an unconfigured or disabled
 * provider resolves to null (fail closed).
 */
final class DatabasePushProviderConfigResolver implements PushProviderConfigResolverInterface
{
    public function resolve(App $app, string $provider): ?PushProviderCredentials
    {
        return $this->enabledConfig($app, $provider)?->toCredentials();
    }

    public function isProviderConfigured(App $app, string $provider): bool
    {
        return $this->enabledConfig($app, $provider) !== null;
    }

    private function enabledConfig(App $app, string $provider): ?PushProviderConfig
    {
        // Scoped to THIS app only. Both environments may be enabled; prefer production. The set is
        // at most two rows, so the preference is resolved in PHP (no engine-specific ORDER BY).
        $configs = PushProviderConfig::query()
            ->where('app_id', $app->id)
            ->where('provider', $provider)
            ->where('enabled', true)
            ->get();

        if ($configs->isEmpty()) {
            return null;
        }

        return $configs->firstWhere('environment', 'production') ?? $configs->first();
    }
}
