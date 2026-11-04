<?php

namespace App\Support\Plugins;

use App\Enums\PluginConfigVisibility;
use App\Models\AppPlugin;

class PluginConfigurationService
{
    public function __construct(private readonly PluginManager $pluginManager) {}

    /**
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $incoming
     * @param  array<int, string>  $removeSecretFields
     * @return array<string, mixed>
     */
    public function merge(string $pluginId, array $existing, array $incoming, array $removeSecretFields = []): array
    {
        $config = array_replace($existing, $incoming);
        $secretFields = $this->secretFields($pluginId);

        foreach ($removeSecretFields as $field) {
            if (in_array($field, $secretFields, true)) {
                unset($config[$field]);
            }
        }

        return $config;
    }

    /**
     * @return array{plugin_id: string, enabled: bool, config: array<string, mixed>, config_fields: array<string, array{visibility: string, configured: bool}>, secret_fields: array<string, array{configured: bool}>}
     */
    public function managementPayload(AppPlugin $appPlugin): array
    {
        $config = $appPlugin->config ?? [];
        $schema = $this->schema($appPlugin->plugin_id);
        $publicConfig = [];
        $fieldMetadata = [];
        $secretMetadata = [];

        foreach ($schema as $field => $visibility) {
            $configured = array_key_exists($field, $config) && $config[$field] !== null && $config[$field] !== '';
            $fieldMetadata[$field] = [
                'visibility' => $visibility->value,
                'configured' => $configured,
            ];

            if ($visibility === PluginConfigVisibility::Public && array_key_exists($field, $config)) {
                $publicConfig[$field] = $config[$field];
            }

            if ($visibility === PluginConfigVisibility::Secret) {
                $secretMetadata[$field] = ['configured' => $configured];
            }
        }

        return [
            'plugin_id' => $appPlugin->plugin_id,
            'enabled' => $appPlugin->enabled,
            'config' => $publicConfig,
            'config_fields' => $fieldMetadata,
            'secret_fields' => $secretMetadata,
        ];
    }

    /**
     * @return array<string, PluginConfigVisibility>
     */
    public function schema(string $pluginId): array
    {
        return $this->pluginManager->get($pluginId)?->configSchema() ?? [];
    }

    /**
     * @return array<int, string>
     */
    public function secretFields(string $pluginId): array
    {
        return collect($this->schema($pluginId))
            ->filter(fn (PluginConfigVisibility $visibility): bool => $visibility === PluginConfigVisibility::Secret)
            ->keys()
            ->values()
            ->all();
    }
}
