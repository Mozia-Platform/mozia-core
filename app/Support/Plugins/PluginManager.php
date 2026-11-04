<?php

namespace App\Support\Plugins;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

class PluginManager
{
    /** @var array<string, PluginInterface> */
    protected array $plugins = [];

    protected bool $booted = false;

    public function __construct(
        protected Application $app,
    ) {}

    /**
     * Discover and register all enabled plugins.
     */
    public function discover(): void
    {
        $path = config('mozia.plugins.path', base_path('plugins'));
        $enabled = config('mozia.plugins.enabled', []);

        if (! is_dir($path)) {
            return;
        }

        foreach ($enabled as $pluginClass) {
            if (! class_exists($pluginClass)) {
                continue;
            }

            $plugin = $this->app->make($pluginClass);

            if (! $plugin instanceof PluginInterface) {
                continue;
            }

            $this->plugins[$plugin->id()] = $plugin;
        }
    }

    /**
     * Boot all discovered plugins.
     */
    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        foreach ($this->plugins as $plugin) {
            $plugin->boot($this->app);
            $this->registerEvents($plugin);
            $this->registerRoutes($plugin);
        }

        $this->booted = true;
    }

    /**
     * @return array<string, PluginInterface>
     */
    public function all(): array
    {
        return $this->plugins;
    }

    public function get(string $id): ?PluginInterface
    {
        return $this->plugins[$id] ?? null;
    }

    public function isLoaded(string $id): bool
    {
        return isset($this->plugins[$id]);
    }

    protected function registerEvents(PluginInterface $plugin): void
    {
        foreach ($plugin->events() as $event => $listeners) {
            $listeners = is_array($listeners) ? $listeners : [$listeners];
            foreach ($listeners as $listener) {
                Event::listen($event, $listener);
            }
        }
    }

    protected function registerRoutes(PluginInterface $plugin): void
    {
        Route::middleware('api')->group(function () use ($plugin): void {
            $plugin->routes();
        });
    }
}
