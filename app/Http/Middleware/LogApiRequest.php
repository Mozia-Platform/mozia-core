<?php

namespace App\Http\Middleware;

use App\Contracts\QuotaUsageTrackerInterface;
use App\Models\ApiRequestLog;
use App\Support\Security\SensitiveDataRedactor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LogApiRequest
{
    public function __construct(
        protected QuotaUsageTrackerInterface $usageTracker,
        protected SensitiveDataRedactor $redactor,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $start = microtime(true);

        $response = $next($request);

        $this->log($request, $response, $start);

        return $response;
    }

    protected function log(Request $request, Response $response, float $start): void
    {
        $app = $request->route('app');

        if (! $app) {
            return;
        }

        $appId = is_object($app) && method_exists($app, 'getKey') ? $app->getKey() : $app;

        $durationMs = round((microtime(true) - $start) * 1000, 2);

        $safeHeaders = collect($request->headers->all())
            ->except(['cookie', 'authorization', 'x-xsrf-token'])
            ->map(fn ($v) => is_array($v) ? implode(', ', $v) : $v)
            ->toArray();
        $safeHeaders = $this->redactor->redact($safeHeaders);

        $requestBody = $this->getLoggableRequestBody($request);

        $responseBody = null;
        if (str_contains($response->headers->get('Content-Type', ''), 'json')) {
            $decoded = json_decode($response->getContent(), true);
            $responseBody = $this->truncatePayload($this->redactor->redact($decoded ?? []));
        }

        ApiRequestLog::create([
            'app_id' => (int) $appId,
            'method' => $request->method(),
            'endpoint' => $request->path(),
            'status_code' => $response->getStatusCode(),
            'duration_ms' => $durationMs,
            'request_headers' => $safeHeaders,
            'request_body' => $requestBody,
            'response_body' => $responseBody,
            'ip_address' => $request->ip(),
            'created_at' => now(),
        ]);

        $appModel = $app instanceof \Modules\Apps\app\Models\App ? $app : \Modules\Apps\app\Models\App::find((int) $appId);
        if ($appModel) {
            $this->usageTracker->incrementRequestCount($appModel);
        }
    }

    /**
     * Extract request body for logging. Sanitizes non-JSON-serializable values
     * (e.g. UploadedFile) to avoid JsonEncodingException.
     */
    protected function getLoggableRequestBody(Request $request): ?array
    {
        $data = $request->all();
        if (empty($data)) {
            return null;
        }

        $sanitized = $this->redactor->redact($this->sanitizeForJson($data));
        $truncated = $this->truncatePayload($sanitized);

        return is_array($truncated) ? $truncated : null;
    }

    /**
     * Recursively replace non-JSON-serializable values (e.g. UploadedFile).
     */
    protected function sanitizeForJson(mixed $data): mixed
    {
        if ($data instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
            return ['_file' => $data->getClientOriginalName()];
        }

        if (is_array($data)) {
            return array_map(fn ($v) => $this->sanitizeForJson($v), $data);
        }

        return $data;
    }

    protected function truncatePayload(mixed $data, int $maxSize = 4096): mixed
    {
        $json = json_encode($data);

        if ($json === false || strlen($json) <= $maxSize) {
            return $data;
        }

        return ['_truncated' => true, '_size' => strlen($json)];
    }
}
