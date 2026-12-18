<?php

namespace App\Support\Security;

use App\Enums\AppKeyType;
use Modules\Apps\app\Models\AppKey;

class AppKeyCapabilityRegistry
{
    /** @var array<string, array<string, string>> */
    private const ROUTE_CAPABILITIES = [
        'api.apps.index' => ['GET' => 'account.apps.manage'],
        'api.apps.store' => ['POST' => 'account.apps.manage'],
        'api.apps.show' => ['GET' => 'app.read'],
        'api.apps.update' => ['PUT' => 'app.update'],
        'api.apps.destroy' => ['DELETE' => 'app.delete'],
        'api.collections.index' => ['GET' => 'collections.read'],
        'api.collections.store' => ['POST' => 'collections.create'],
        'api.collections.show' => ['GET' => 'collections.read'],
        'api.collections.update' => ['PUT' => 'collections.update'],
        'api.collections.destroy' => ['DELETE' => 'collections.delete'],
        'api.collections.migrations.index' => ['GET' => 'collections.read'],
        'api.collections.migrations.rollback' => ['POST' => 'collections.update'],
        'api.records.index' => ['GET' => 'records.read'],
        'api.records.store' => ['POST' => 'records.create'],
        'api.records.show' => ['GET' => 'records.read'],
        'api.records.update' => ['PUT' => 'records.update'],
        'api.records.patch' => ['PATCH' => 'records.update'],
        'api.records.destroy' => ['DELETE' => 'records.delete'],
        'api.files.index' => ['GET' => 'files.read'],
        'api.files.store' => ['POST' => 'files.upload'],
        'api.files.show' => ['GET' => 'files.read'],
        'api.files.destroy' => ['DELETE' => 'files.delete'],
        'api.analytics.index' => ['GET' => 'analytics.read'],
        'api.analytics.store' => ['POST' => 'analytics.write'],
        'api.analytics.summary' => ['GET' => 'analytics.read'],
        'api.analytics.export' => ['GET' => 'analytics.read'],
        'api.roles.index' => ['GET' => 'roles.manage'],
        'api.roles.store' => ['POST' => 'roles.manage'],
        'api.roles.show' => ['GET' => 'roles.manage'],
        'api.roles.update' => ['PUT' => 'roles.manage'],
        'api.roles.destroy' => ['DELETE' => 'roles.manage'],
        'api.app-keys.index' => ['GET' => 'keys.manage'],
        'api.app-keys.store' => ['POST' => 'keys.manage'],
        'api.app-keys.revoke' => ['POST' => 'keys.manage'],
        'api.app-keys.regenerate' => ['POST' => 'keys.manage'],
        'api.app-sessions.index' => ['GET' => 'sessions.read'],
        'api.app-sessions.store' => ['POST' => 'sessions.revoke'],
        'api.app-sessions.revoke' => ['POST' => 'sessions.revoke'],
        'api.app-users.sessions.revoke' => ['POST' => 'sessions.revoke'],
        'api.installations.index' => ['GET' => 'installations.read'],
        'api.installations.store' => ['POST' => 'installations.write'],
        'api.installations.destroy' => ['DELETE' => 'installations.delete'],
        'api.realtime.subscribe' => ['POST' => 'realtime.subscribe'],
        'api.realtime.unsubscribe' => ['POST' => 'realtime.subscribe'],
        'api.realtime.heartbeat' => ['POST' => 'realtime.subscribe'],
        'api.realtime.disconnect' => ['POST' => 'realtime.subscribe'],
        'api.broadcasting.auth' => ['POST' => 'realtime.subscribe'],
        'api.push.send' => ['POST' => 'push.send'],
        'api.push.notifications.index' => ['GET' => 'push.send'],
        'api.push.notifications.show' => ['GET' => 'push.send'],
        'api.push.notifications.cancel' => ['DELETE' => 'push.send'],
        'api.push.notifications.retry' => ['POST' => 'push.send'],
        'api.push.providers.index' => ['GET' => 'push.manage'],
        'api.push.providers.store' => ['POST' => 'push.manage'],
        'api.push.providers.update' => ['PUT' => 'push.manage'],
        'api.push.providers.validate' => ['POST' => 'push.manage'],
        'api.push.providers.destroy' => ['DELETE' => 'push.manage'],
        'api.webhooks.index' => ['GET' => 'webhooks.read'],
        'api.webhooks.store' => ['POST' => 'webhooks.manage'],
        'api.webhooks.show' => ['GET' => 'webhooks.read'],
        'api.webhooks.update' => ['PATCH' => 'webhooks.manage'],
        'api.webhooks.enable' => ['POST' => 'webhooks.manage'],
        'api.webhooks.disable' => ['POST' => 'webhooks.manage'],
        'api.webhooks.rotate' => ['POST' => 'webhooks.manage'],
        'api.webhooks.destroy' => ['DELETE' => 'webhooks.manage'],
        'api.webhooks.deliveries' => ['GET' => 'webhooks.read'],
        'api.webhooks.deliveries.show' => ['GET' => 'webhooks.read'],
        'api.webhooks.deliveries.retry' => ['POST' => 'webhooks.manage'],
        'api.webhooks.test' => ['POST' => 'webhooks.manage'],
        'api.lifecycle-hooks.index' => ['GET' => 'lifecycle_hooks.read'],
        'api.lifecycle-hooks.store' => ['POST' => 'lifecycle_hooks.manage'],
        'api.lifecycle-hooks.show' => ['GET' => 'lifecycle_hooks.read'],
        'api.lifecycle-hooks.update' => ['PATCH' => 'lifecycle_hooks.manage'],
        'api.lifecycle-hooks.activate' => ['POST' => 'lifecycle_hooks.manage'],
        'api.lifecycle-hooks.deactivate' => ['POST' => 'lifecycle_hooks.manage'],
        'api.lifecycle-hooks.rotate' => ['POST' => 'lifecycle_hooks.manage'],
        'api.lifecycle-hooks.destroy' => ['DELETE' => 'lifecycle_hooks.manage'],
        'api.lifecycle-hooks.executions' => ['GET' => 'lifecycle_hooks.read'],
        'api.lifecycle-hooks.test' => ['POST' => 'lifecycle_hooks.manage'],
        // OSS Functions Runtime (Core 1.6.0). functions.read for listing/inspection, functions.manage
        // for definition/revision/secret writes, functions.invoke for running. (The legacy
        // cloud-code.* capabilities now cover only the disabled api.hooks.* surface below.)
        'api.functions.index' => ['GET' => 'functions.read'],
        'api.functions.store' => ['POST' => 'functions.manage'],
        'api.functions.show' => ['GET' => 'functions.read'],
        'api.functions.update' => ['PATCH' => 'functions.manage'],
        'api.functions.destroy' => ['DELETE' => 'functions.manage'],
        'api.functions.revisions.deploy' => ['POST' => 'functions.manage'],
        'api.functions.revisions.index' => ['GET' => 'functions.read'],
        'api.functions.activate' => ['POST' => 'functions.manage'],
        'api.functions.deactivate' => ['POST' => 'functions.manage'],
        'api.functions.secrets.set' => ['PUT' => 'functions.manage'],
        'api.functions.secrets.delete' => ['DELETE' => 'functions.manage'],
        'api.functions.invoke' => ['POST' => 'functions.invoke'],
        'api.functions.invocations.index' => ['GET' => 'functions.read'],
        'api.functions.invocations.show' => ['GET' => 'functions.read'],
        'api.hooks.index' => ['GET' => 'cloud-code.manage'],
        'api.hooks.store' => ['POST' => 'cloud-code.manage'],
        'api.hooks.update' => ['PUT' => 'cloud-code.manage'],
        'api.hooks.destroy' => ['DELETE' => 'cloud-code.manage'],
        'api.plugins.index-for-app' => ['GET' => 'plugin.read'],
        'api.plugins.store' => ['POST' => 'plugin.manage'],
        'api.plugins.update' => ['PUT' => 'plugin.manage'],
        'api.plugins.destroy' => ['DELETE' => 'plugin.manage'],
        'api.devtools.record-versions' => ['GET' => 'devtools.read'],
        'api.devtools.records-by-collection' => ['GET' => 'devtools.read'],
        'api.devtools.query-explain' => ['POST' => 'devtools.read'],
        'api.devtools.api-logs' => ['GET' => 'devtools.read'],
        'api.devtools.replay' => ['POST' => 'devtools.replay'],
        'api.app-auth.logout' => ['POST' => 'app-user.session'],
        'api.app-auth.me' => ['GET' => 'app-user.session'],
        'api.billing.usage' => ['GET' => 'billing.read'],
        'api.billing.checkout' => ['POST' => 'billing.manage'],
        'api.billing.portal' => ['POST' => 'billing.manage'],
        'api.search' => ['GET' => 'records.read'],
        'api.payments.config' => ['GET' => 'payments.read'],
        'api.payments.create-intent' => ['POST' => 'payments.create'],
        'api.rate-limit.config' => ['GET' => 'app.read'],
    ];

    /** @var array<string, array<int, string>> */
    private const TYPE_CAPABILITIES = [
        AppKeyType::ApplicationId->value => [],
        AppKeyType::ClientKey->value => [
            'collections.read', 'records.read', 'analytics.write',
            'realtime.subscribe', 'payments.read', 'payments.create',
        ],
        AppKeyType::JavascriptKey->value => [
            'collections.read', 'records.read', 'analytics.write',
            'realtime.subscribe', 'payments.read', 'payments.create',
        ],
        AppKeyType::DotnetKey->value => [
            'collections.read', 'records.read', 'analytics.write',
            'realtime.subscribe', 'payments.read', 'payments.create',
        ],
        AppKeyType::RestApiKey->value => [
            'app.read',
            'collections.read', 'collections.create', 'collections.update', 'collections.delete',
            'records.read', 'records.create', 'records.update', 'records.delete',
            'files.read', 'files.upload', 'files.delete',
            'analytics.read', 'analytics.write',
            'installations.read', 'installations.write', 'installations.delete',
            'realtime.subscribe', 'push.send',
            'webhooks.manage', 'webhooks.read',
            'lifecycle_hooks.manage', 'lifecycle_hooks.read',
            'functions.manage', 'functions.read', 'functions.invoke',
            'payments.read', 'payments.create',
        ],
        AppKeyType::WebhookKey->value => [],
        AppKeyType::FileKey->value => ['files.read', 'files.upload', 'files.delete'],
        AppKeyType::MasterKey->value => [
            'app.read', 'app.update', 'app.delete',
            'collections.read', 'collections.create', 'collections.update', 'collections.delete',
            'records.read', 'records.create', 'records.update', 'records.delete',
            'files.read', 'files.upload', 'files.delete',
            'analytics.read', 'analytics.write', 'roles.manage', 'keys.manage',
            'sessions.read', 'sessions.revoke',
            'installations.read', 'installations.write', 'installations.delete',
            'realtime.subscribe', 'push.send',
            'webhooks.manage', 'webhooks.read',
            'lifecycle_hooks.manage', 'lifecycle_hooks.read',
            'functions.manage', 'functions.read', 'functions.invoke',
            'billing.read', 'billing.manage', 'payments.read', 'payments.create',
        ],
        AppKeyType::Admin->value => [
            'app.read', 'app.update', 'app.delete',
            'collections.read', 'collections.create', 'collections.update', 'collections.delete',
            'records.read', 'records.create', 'records.update', 'records.delete',
            'files.read', 'files.upload', 'files.delete',
            'analytics.read', 'analytics.write', 'roles.manage', 'keys.manage',
            'sessions.read', 'sessions.revoke',
            'installations.read', 'installations.write', 'installations.delete',
            'realtime.subscribe', 'push.send',
            'webhooks.manage', 'webhooks.read',
            'lifecycle_hooks.manage', 'lifecycle_hooks.read',
            'functions.manage', 'functions.read', 'functions.invoke',
            'billing.read', 'billing.manage', 'payments.read', 'payments.create',
        ],
        AppKeyType::Read->value => [
            'app.read', 'collections.read', 'records.read', 'files.read',
            'analytics.read', 'installations.read', 'realtime.subscribe',
            'webhooks.read',
            'lifecycle_hooks.read',
            'functions.read',
            'billing.read', 'payments.read',
        ],
        AppKeyType::Write->value => [
            'app.read',
            'collections.read', 'collections.create', 'collections.update',
            'records.read', 'records.create', 'records.update', 'records.delete',
            'files.read', 'files.upload', 'files.delete',
            'analytics.read', 'analytics.write',
            'installations.read', 'installations.write', 'installations.delete',
            'realtime.subscribe', 'payments.read', 'payments.create',
        ],
    ];

    public function isCredentialType(AppKeyType $type): bool
    {
        return $type !== AppKeyType::ApplicationId;
    }

    public function requiredCapability(?string $routeName, string $method): ?string
    {
        if ($routeName === null || ! isset(self::ROUTE_CAPABILITIES[$routeName])) {
            return null;
        }

        return self::ROUTE_CAPABILITIES[$routeName][strtoupper($method)] ?? null;
    }

    public function allows(AppKey $appKey, ?string $routeName, string $method): bool
    {
        if (! $this->isCredentialType($appKey->key_type)) {
            return false;
        }

        $requiredCapability = $this->requiredCapability($routeName, $method);
        if ($requiredCapability === null) {
            return false;
        }

        return $this->allowsCapability($appKey, $requiredCapability);
    }

    public function allowsCapability(AppKey $appKey, string $requiredCapability): bool
    {
        if (! $this->isCredentialType($appKey->key_type) || ! $appKey->isActive()) {
            return false;
        }

        $typeCapabilities = self::TYPE_CAPABILITIES[$appKey->key_type->value] ?? [];
        if (! in_array($requiredCapability, $typeCapabilities, true)) {
            return false;
        }

        if ($appKey->isMasterKey()) {
            return true;
        }

        $scopes = $appKey->scopes;

        return ! is_array($scopes) || $scopes === [] || in_array($requiredCapability, $scopes, true);
    }

    public function denialMessage(AppKey $appKey, ?string $routeName, string $method): string
    {
        $requiredCapability = $this->requiredCapability($routeName, $method);
        if ($requiredCapability === null) {
            return 'API keys are not authorized for this route.';
        }

        $readOnlyMethods = ['GET', 'HEAD', 'OPTIONS'];
        if (($appKey->key_type === AppKeyType::Read || ! $appKey->isSecret())
            && ! in_array(strtoupper($method), $readOnlyMethods, true)) {
            return 'This API key only has read access.';
        }

        if (is_array($appKey->scopes) && $appKey->scopes !== []) {
            return "This API key does not have the required scope: {$requiredCapability}.";
        }

        return "This API key does not have the required capability: {$requiredCapability}.";
    }

    /**
     * @return array<string, array<string, string>>
     */
    public function routeInventory(): array
    {
        return self::ROUTE_CAPABILITIES;
    }

    /**
     * @return array<int, string>
     */
    public function capabilitiesFor(AppKeyType $type): array
    {
        return self::TYPE_CAPABILITIES[$type->value] ?? [];
    }

    /**
     * What a key of this type and scope list may do, by the rule allowsCapability()
     * applies: the type's capabilities, narrowed to the scopes when the list is
     * non-empty. A master key ignores its scopes.
     *
     * @param  array<int, string>|null  $scopes
     * @return array<int, string>
     */
    public function effectiveCapabilities(AppKeyType $type, ?array $scopes): array
    {
        if (! $this->isCredentialType($type)) {
            return [];
        }

        $typeCapabilities = $this->capabilitiesFor($type);

        if ($type->bypassesAcl() || ! is_array($scopes) || $scopes === []) {
            return $typeCapabilities;
        }

        return array_values(array_intersect($typeCapabilities, $scopes));
    }

    /**
     * Why an API key may not issue a key of this type, scope list and expiry -- by
     * creating it, or by rotating a key that has them -- or null when it may.
     *
     * A key never hands out more than it holds (MZ-2026-009):
     * - a key that expires issues only keys that expire no later than it does (this
     *   applies to a master key too: a time-limited credential cannot mint a lasting one);
     * - only a master key issues a master key, which ignores scopes and bypasses ACLs;
     * - otherwise the new key's effective capabilities must be a subset of the caller's.
     *
     * Dashboard members are not key principals and are not decided here.
     *
     * @param  array<int, string>|null  $scopes
     */
    public function issuanceDenial(
        AppKey $caller,
        AppKeyType $type,
        ?array $scopes,
        ?\DateTimeInterface $expiresAt,
        string $verb = 'create',
    ): ?string {
        if ($caller->expires_at !== null
            && ($expiresAt === null || $expiresAt->getTimestamp() > $caller->expires_at->getTimestamp())) {
            return "This API key expires, so it cannot {$verb} a key that outlives it.";
        }

        return $this->privilegeDenial($caller, $type, $scopes, $verb);
    }

    /**
     * Why an API key may not revoke $target, or null when it may. Revoking is limited
     * like issuing: a key revokes only keys whose every capability it holds, so a lesser
     * key cannot cut off a master key or a wider key. Expiry is not compared: revoking
     * hands the caller no credential.
     */
    public function revocationDenial(AppKey $caller, AppKey $target): ?string
    {
        return $this->privilegeDenial($caller, $target->key_type, $target->scopes, 'revoke');
    }

    /**
     * @param  array<int, string>|null  $scopes
     */
    private function privilegeDenial(AppKey $caller, AppKeyType $type, ?array $scopes, string $verb): ?string
    {
        if (! $this->allowsCapability($caller, 'keys.manage')) {
            return 'This API key cannot manage keys.';
        }

        if ($caller->isMasterKey()) {
            return null;
        }

        if ($type->bypassesAcl()) {
            return "Only a master key can {$verb} a master key.";
        }

        if ($type->isSecret() && ! $caller->isSecret()) {
            return "A public key cannot {$verb} a secret key.";
        }

        $missing = array_values(array_diff(
            $this->effectiveCapabilities($type, $scopes),
            $this->effectiveCapabilities($caller->key_type, $caller->scopes),
        ));

        if ($missing !== []) {
            return "This API key cannot {$verb} a key with capabilities it does not hold: ".implode(', ', $missing).'.';
        }

        return null;
    }
}
