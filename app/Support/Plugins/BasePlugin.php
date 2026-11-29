<?php

namespace App\Support\Plugins;

use Illuminate\Foundation\Application;

abstract class BasePlugin implements PluginInterface
{
    public function description(): string
    {
        return '';
    }

    public function category(): string
    {
        return 'general';
    }

    /**
     * @return array<string, \App\Enums\PluginConfigVisibility>
     */
    public function configSchema(): array
    {
        return [];
    }

    /**
     * Validation rules for this plugin's settings, keyed by setting name, applied to the
     * `config` a request stores or updates. A setting the plugin enforces declares here
     * what it can enforce, so an out-of-range value is refused instead of being stored
     * with no effect.
     *
     * @return array<string, array<int, mixed>>
     */
    public function configRules(): array
    {
        return [];
    }

    public function boot(Application $app): void {}

    public function routes(): void {}

    /**
     * @return array<class-string, class-string|array<class-string>>
     */
    public function events(): array
    {
        return [];
    }

    /**
     * Get the base path of this plugin.
     */
    protected function basePath(): string
    {
        return dirname((new \ReflectionClass(static::class))->getFileName());
    }
}
