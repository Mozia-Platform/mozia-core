<?php

namespace Plugins\RateLimit;

use App\Http\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Models\App;

class RateLimitController extends Controller
{
    use ApiResponse;

    public function config(App $app): JsonResponse
    {
        $plugin = $app->plugins()->where('plugin_id', 'rate-limit')->where('enabled', true)->first();

        return $this->successResponse([
            'enabled' => $plugin !== null,
            'requests_per_minute' => $plugin?->config['requests_per_minute'] ?? 120,
        ]);
    }
}
