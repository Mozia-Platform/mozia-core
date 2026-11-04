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
