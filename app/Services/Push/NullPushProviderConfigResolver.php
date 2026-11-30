<?php

namespace App\Services\Push;

use Modules\Apps\app\Models\App;

/**
 * Fail-closed default: no app has any configured provider. This is the binding until Push-02
 * replaces it with the database-backed resolver, and it keeps Push disabled-by-default: every
 * app resolves to "not configured", so nothing is ever sent.
 */
final class NullPushProviderConfigResolver implements PushProviderConfigResolverInterface
{
    public function resolve(App $app, string $provider): ?PushProviderCredentials
    {
        return null;
    }

    public function isProviderConfigured(App $app, string $provider): bool
    {
        return false;
    }
}
