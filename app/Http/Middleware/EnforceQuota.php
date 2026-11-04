<?php

namespace App\Http\Middleware;

use App\Contracts\QuotaServiceInterface;
use Closure;
use Illuminate\Http\Request;
use Modules\Apps\app\Models\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces app-level quotas using the active quota service binding.
 * In OSS mode the null quota service always allows the request.
 */
class EnforceQuota
{
    public function __construct(
        protected QuotaServiceInterface $quotaService,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $app = $this->resolveApp($request);

        if (! $app instanceof App) {
            return $next($request);
        }

        $operation = $this->resolveOperation($request);
        if ($operation === null) {
            return $next($request);
        }

        $quotaError = $this->quotaService->checkQuota($app, $operation);
        if ($quotaError !== null) {
            return response()->json([
                'success' => false,
                'message' => 'Quota exceeded',
                'code' => 'QUOTA_EXCEEDED',
                'metric' => $quotaError['metric'],
                'limit' => $quotaError['limit'],
                'current' => $quotaError['current'],
            ], 429);
        }

        return $next($request);
    }

    protected function resolveApp(Request $request): ?App
    {
        $app = $request->route('app');

        if ($app instanceof App) {
            return $app;
        }

        if (is_numeric($app)) {
            return App::find((int) $app);
        }

        return null;
    }

    protected function resolveOperation(Request $request): ?string
    {
        $method = strtoupper($request->method());
        $routeName = (string) $request->route()?->getName();
        $path = '/'.ltrim($request->path(), '/');

        if ($routeName === 'api.realtime.subscribe') {
            return 'realtime_connect';
        }

        if ($method === 'POST' && (str_contains($routeName, 'api.records.store') || str_contains($path, '/records'))) {
            return 'record_create';
        }

        if ($method === 'POST' && (str_contains($routeName, 'api.files.store') || str_contains($path, '/files'))) {
            return 'file_upload';
        }

        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return 'request';
        }

        return 'request';
    }
}
