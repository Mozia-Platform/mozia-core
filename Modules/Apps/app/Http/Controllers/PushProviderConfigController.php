<?php

namespace Modules\Apps\app\Http\Controllers;

use App\Http\Traits\ApiResponse;
use App\Models\PushProviderConfig;
use App\Services\Push\PushProviderConfigService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Http\Requests\StorePushProviderConfigRequest;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Transformers\PushProviderConfigResource;

/**
 * Push-02: manage per-app push provider configuration. Credential management is an
 * administrative action — authorized by the App's `update` policy for dashboard principals and
 * the `push.manage` capability for key principals (see AppKeyCapabilityRegistry). Responses carry
 * presence + non-secret metadata only; credentials are write-only.
 */
class PushProviderConfigController extends Controller
{
    use ApiResponse;
    use AuthorizesRequests;

    public function __construct(
        protected PushProviderConfigService $service,
    ) {}

    /** GET /api/apps/{app}/push/providers */
    public function index(App $app): JsonResponse
    {
        $this->authorize('update', $app);

        $configs = PushProviderConfig::query()->where('app_id', $app->id)->get();

        return $this->successResponse(PushProviderConfigResource::collection($configs));
    }

    /** POST /api/apps/{app}/push/providers */
    public function store(StorePushProviderConfigRequest $request, App $app): JsonResponse
    {
        $this->authorize('update', $app);

        $config = $this->service->put(
            app: $app,
            provider: (string) $request->input('provider'),
            environment: (string) ($request->input('environment', 'production')),
            secret: (array) $request->input('credentials', []),
            metadata: (array) $request->input('metadata', []),
        );

        return $this->successResponse(new PushProviderConfigResource($config), null, 201);
    }

    /** POST /api/apps/{app}/push/providers/{config}/validate */
    public function validateConfig(App $app, PushProviderConfig $config): JsonResponse
    {
        $this->authorize('update', $app);
        $this->assertBelongs($app, $config);

        $ok = $this->service->validate($config);

        return $this->successResponse([
            'validated' => $ok,
            'config' => new PushProviderConfigResource($config->fresh()),
        ]);
    }

    /** POST /api/apps/{app}/push/providers/{config}/enable|disable via PUT */
    public function setEnabled(App $app, PushProviderConfig $config): JsonResponse
    {
        $this->authorize('update', $app);
        $this->assertBelongs($app, $config);

        $enabled = (bool) request()->boolean('enabled');
        $this->service->setEnabled($config, $enabled);

        return $this->successResponse(new PushProviderConfigResource($config->fresh()));
    }

    /** DELETE /api/apps/{app}/push/providers/{config} */
    public function destroy(App $app, PushProviderConfig $config): JsonResponse
    {
        $this->authorize('update', $app);
        $this->assertBelongs($app, $config);

        $this->service->delete($config);

        return $this->successResponse(['deleted' => true]);
    }

    /**
     * Cross-app isolation: a config id from another app is treated as not found, never acted on.
     */
    private function assertBelongs(App $app, PushProviderConfig $config): void
    {
        abort_if((int) $config->app_id !== (int) $app->id, 404);
    }
}
