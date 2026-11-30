<?php

namespace App\Services\Push;

use Modules\Apps\app\Models\App;

/**
 * Resolves a single app's provider credentials at execution time from the encrypted store.
 *
 * This is the extension seam between the open-source Core (which ships the default,
 * database-backed implementation in Push-02) and a future private secret-provider backend:
 * a Cloud or operator implementation can replace this binding without a Core code change and
 * without any network dependency in the default path.
 *
 * Implementations never return another app's credentials and never fall back to a global key.
 */
interface PushProviderConfigResolverInterface
{
    /**
     * The decrypted credentials for this app + provider, or null when the provider is not
     * configured, not enabled, or invalid (fail closed — never a fallback).
     */
    public function resolve(App $app, string $provider): ?PushProviderCredentials;

    /**
     * Whether this app has a valid, enabled configuration for the given provider. This reflects
     * CONFIGURATION availability only — not provider health or worker availability.
     */
    public function isProviderConfigured(App $app, string $provider): bool;
}
