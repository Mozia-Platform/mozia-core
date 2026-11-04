<?php

namespace App\Support\Plugins;

use Illuminate\Foundation\Application;

interface PluginInterface
{
    public function id(): string;

    public function name(): string;

    public function version(): string;

    /**
     * Short description for marketplace listing.
     */
    public function description(): string;

    /**
     * Category for marketplace (e.g. search, rate-limit, analytics, payments).
     */
    public function category(): string;

    /**
     * @return array<string, \App\Enums\PluginConfigVisibility>
     */
    public function configSchema(): array;

    /**
     * Boot the plugin: register services, bindings, etc.
     */
    public function boot(Application $app): void;

    /**
     * Register plugin routes.
     */
    public function routes(): void;

    /**
     * Return event => listener class mappings.
     *
     * @return array<class-string, class-string|array<class-string>>
     */
    public function events(): array;
}
