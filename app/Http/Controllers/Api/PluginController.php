<?php

namespace App\Http\Controllers\Api;

use App\Events\PluginConfigurationChanged;
use App\Http\Controllers\Controller;
use App\Http\Requests\StorePluginRequest;
use App\Http\Requests\UpdatePluginRequest;
use App\Http\Traits\ApiResponse;
use App\Support\Plugins\PluginConfigurationService;
use App\Support\Plugins\PluginManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Modules\Apps\app\Models\App;

class PluginController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected PluginManager $pluginManager,
        protected PluginConfigurationService $configuration,
    ) {}

    /**
     * List all available plugins (marketplace catalog).
     *
     * GET /api/plugins
     */
    public function index(): JsonResponse
    {
        $plugins = collect($this->pluginManager->all())->map(fn ($plugin) => [
            'id' => $plugin->id(),
            'name' => $plugin->name(),
            'version' => $plugin->version(),
            'description' => $plugin->description(),
            'category' => $plugin->category(),
        ])->values();

        return $this->successResponse($plugins);
    }

    /**
     * List plugins enabled for an app.
     *
     * GET /api/apps/{app}/plugins
     */
    public function indexForApp(App $app): JsonResponse
    {
        Gate::authorize('viewPlugins', $app);

        $enabled = $app->plugins()->where('enabled', true)->get();
        $available = $this->pluginManager->all();

        $result = collect($available)->map(function ($plugin) use ($enabled): array {
            $appPlugin = $enabled->firstWhere('plugin_id', $plugin->id());

            $metadata = [
                'id' => $plugin->id(),
                'name' => $plugin->name(),
                'version' => $plugin->version(),
                'description' => $plugin->description(),
                'category' => $plugin->category(),
                'enabled' => $appPlugin !== null,
            ];

            if ($appPlugin === null) {
                return array_merge($metadata, [
                    'config' => [],
                    'config_fields' => collect($plugin->configSchema())->map(fn ($visibility): array => [
                        'visibility' => $visibility->value,
                        'configured' => false,
                    ])->all(),
                    'secret_fields' => collect($plugin->configSchema())
                        ->filter(fn ($visibility): bool => $visibility === \App\Enums\PluginConfigVisibility::Secret)
                        ->map(fn (): array => ['configured' => false])
                        ->all(),
                ]);
            }

            return array_merge($metadata, $this->configuration->managementPayload($appPlugin));
        })->values();

        return $this->successResponse($result);
    }

    /**
     * Enable a plugin for an app.
     *
     * POST /api/apps/{app}/plugins
     */
    public function store(StorePluginRequest $request, App $app): JsonResponse
    {
        Gate::authorize('managePlugins', $app);

        $validated = $request->validated();
        $pluginId = $validated['plugin_id'];
        if (! $this->pluginManager->isLoaded($pluginId)) {
            return $this->errorResponse('Plugin is not available.', status: 404);
        }

        $existing = $app->plugins()->where('plugin_id', $pluginId)->first();
        $config = $this->configuration->merge(
            $pluginId,
            $existing?->config ?? [],
            $validated['config'] ?? [],
            $validated['remove_secret_fields'] ?? [],
        );

        $appPlugin = $app->plugins()->updateOrCreate(
            ['plugin_id' => $pluginId],
            [
                'config' => $config,
                'enabled' => true,
            ]
        );

        PluginConfigurationChanged::dispatch(
            $app->id,
            $pluginId,
            $existing ? 'updated' : 'enabled',
            array_keys($validated['config'] ?? []),
            $validated['remove_secret_fields'] ?? [],
        );

        return $this->successResponse($this->configuration->managementPayload($appPlugin), status: 201);
    }

    /**
     * Update plugin config for an app.
     *
     * PUT /api/apps/{app}/plugins/{pluginId}
     */
    public function update(UpdatePluginRequest $request, App $app, string $pluginId): JsonResponse
    {
        Gate::authorize('managePlugins', $app);

        $appPlugin = $app->plugins()->where('plugin_id', $pluginId)->first();
        if (! $appPlugin) {
            return $this->notFoundResponse('Plugin not enabled for this app.');
        }

        $validated = $request->validated();

        if (array_key_exists('config', $validated) || isset($validated['remove_secret_fields'])) {
            $appPlugin->config = $this->configuration->merge(
                $pluginId,
                $appPlugin->config ?? [],
                $validated['config'] ?? [],
                $validated['remove_secret_fields'] ?? [],
            );
        }
        if (array_key_exists('enabled', $validated)) {
            $appPlugin->enabled = $validated['enabled'];
        }
        $appPlugin->save();

        PluginConfigurationChanged::dispatch(
            $app->id,
            $pluginId,
            'updated',
            array_keys($validated['config'] ?? []),
            $validated['remove_secret_fields'] ?? [],
        );

        return $this->successResponse($this->configuration->managementPayload($appPlugin));
    }

    /**
     * Disable a plugin for an app.
     *
     * DELETE /api/apps/{app}/plugins/{pluginId}
     */
    public function destroy(App $app, string $pluginId): JsonResponse
    {
        Gate::authorize('managePlugins', $app);

        $deleted = $app->plugins()->where('plugin_id', $pluginId)->delete();

        if (! $deleted) {
            return $this->notFoundResponse('Plugin not enabled for this app.');
        }

        PluginConfigurationChanged::dispatch($app->id, $pluginId, 'disabled');

        return $this->deletedResponse('Plugin disabled.');
    }
}
