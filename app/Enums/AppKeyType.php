<?php

namespace App\Enums;

/**
 * Unified app key types.
 *
 * Includes both Parse-style SDK keys and dashboard API key types.
 */
enum AppKeyType: string
{
    // Parse-style SDK keys
    case ApplicationId = 'application_id';
    case ClientKey = 'client_key';
    case JavascriptKey = 'javascript_key';
    case DotnetKey = 'dotnet_key';
    case RestApiKey = 'rest_api_key';
    case WebhookKey = 'webhook_key';
    case FileKey = 'file_key';
    case MasterKey = 'master_key';

    // Dashboard API keys (formerly api_keys table)
    case Admin = 'admin';
    case Read = 'read';
    case Write = 'write';

    public function isSecret(): bool
    {
        return match ($this) {
            self::RestApiKey, self::WebhookKey, self::FileKey, self::MasterKey,
            self::Admin, self::Read, self::Write => true,
            default => false,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::ApplicationId => 'Application ID',
            self::ClientKey => 'Client Key',
            self::JavascriptKey => 'JavaScript Key',
            self::DotnetKey => '.NET Key',
            self::RestApiKey => 'REST API Key',
            self::WebhookKey => 'Webhook Key',
            self::FileKey => 'File Key',
            self::MasterKey => 'Master Key',
            self::Admin => 'Admin API Key',
            self::Read => 'Read-Only API Key',
            self::Write => 'Read/Write API Key',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::ApplicationId => 'Public identifier for your application',
            // client_key, javascript_key and dotnet_key carry identical capabilities
            // (AppKeyCapabilityRegistry); the type is a label, not a restriction.
            self::ClientKey => 'Public key for client apps, such as the JavaScript and React Native SDKs',
            self::JavascriptKey => 'Public key for browser apps; same access as a client key',
            self::DotnetKey => 'Public key for .NET client apps; same access as a client key',
            self::RestApiKey => 'Used for direct REST API access (keep secret)',
            self::WebhookKey => 'Used to verify webhook signatures (keep secret)',
            self::FileKey => 'Used for file upload/download operations (keep secret)',
            self::MasterKey => 'Full access, bypasses all ACL (keep secret!)',
            self::Admin => 'Dashboard API key with full management access',
            self::Read => 'Dashboard API key with read-only access',
            self::Write => 'Dashboard API key with read/write access',
        };
    }

    public function bypassesAcl(): bool
    {
        return $this === self::MasterKey;
    }

    /**
     * Whether this key type is for dashboard/management API (formerly api_keys).
     */
    public function isDashboardKey(): bool
    {
        return in_array($this, [self::Admin, self::Read, self::Write]);
    }

    /**
     * Whether this key type is for SDK/Parse-style access.
     */
    public function isSdkKey(): bool
    {
        return ! $this->isDashboardKey();
    }

    /**
     * @return array<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * @return array<self>
     */
    public static function secretTypes(): array
    {
        return array_filter(self::cases(), fn (self $type) => $type->isSecret());
    }

    /**
     * @return array<self>
     */
    public static function publicTypes(): array
    {
        return array_filter(self::cases(), fn (self $type) => ! $type->isSecret());
    }

    /**
     * @return array<self>
     */
    public static function sdkTypes(): array
    {
        return array_filter(self::cases(), fn (self $type) => $type->isSdkKey());
    }

    /**
     * @return array<self>
     */
    public static function dashboardTypes(): array
    {
        return array_filter(self::cases(), fn (self $type) => $type->isDashboardKey());
    }
}
