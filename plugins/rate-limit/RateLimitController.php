<?php

namespace Plugins\RateLimit;

use App\Http\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Models\App;

class RateLimitController extends Controller
{
    use ApiResponse;

    /**
     * GET /api/apps/{app}/rate-limit/config
     *
     * `requests_per_minute` is the per-principal SDK limit this app's requests are held to:
     * the plugin's setting where it lowers the server's limit, the server's otherwise. It
     * used to echo the stored setting (or a fixed 120), which nothing enforced.
     */
    public function config(App $app, RateLimitPlugin $plugin): JsonResponse
    {
        $enabled = $app->plugins()->where('plugin_id', $plugin->id())->where('enabled', true)->exists();

        return $this->successResponse([
            'enabled' => $enabled,
            'requests_per_minute' => $plugin->perPrincipalLimit($app->id, $plugin->serverLimit()),
        ]);
    }
}
