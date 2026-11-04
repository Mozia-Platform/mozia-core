<?php

namespace App\Services;

use App\Models\ApiRequestLog;
use Modules\Apps\app\Models\App;

class MonitoringService
{
    /**
     * Get aggregated metrics for an app.
     *
     * @return array{
     *   requests_per_minute: array<int, float>,
     *   error_rate: float,
     *   p95_latency_ms: float,
     *   slow_queries: array<int, array<string, mixed>>,
     *   total_requests: int,
     *   total_errors: int,
     * }
     */
    public function getMetrics(App $app, int $hours = 24): array
    {
        $since = now()->subHours($hours);

        $logs = ApiRequestLog::where('app_id', $app->id)
            ->where('created_at', '>=', $since)
            ->get(['status_code', 'duration_ms', 'endpoint', 'method', 'created_at']);

        $total = $logs->count();
        $errors = $logs->filter(fn ($l) => $l->status_code >= 400)->count();
        $errorRate = $total > 0 ? round(($errors / $total) * 100, 2) : 0.0;

        $durations = $logs->pluck('duration_ms')->filter()->values()->all();
        $p95 = $this->percentile($durations, 95);

        $requestsPerMinute = $this->aggregateRequestsPerMinute($logs);

        $slowThreshold = 500;
        $slowQueries = $logs
            ->filter(fn ($l) => $l->duration_ms >= $slowThreshold)
            ->sortByDesc('duration_ms')
            ->take(20)
            ->map(fn ($l) => [
                'endpoint' => $l->endpoint,
                'method' => $l->method,
                'duration_ms' => round($l->duration_ms, 2),
                'status_code' => $l->status_code,
                'created_at' => $l->created_at?->toISOString(),
            ])
            ->values()
            ->all();

        return [
            'requests_per_minute' => $requestsPerMinute,
            'error_rate' => $errorRate,
            'p95_latency_ms' => round($p95, 2),
            'slow_queries' => $slowQueries,
            'total_requests' => $total,
            'total_errors' => $errors,
        ];
    }

    /**
     * @param  array<int, float>  $values
     */
    protected function percentile(array $values, int $p): float
    {
        if (empty($values)) {
            return 0.0;
        }

        sort($values);
        $index = (int) ceil(($p / 100) * count($values)) - 1;
        $index = max(0, $index);

        return $values[$index];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ApiRequestLog>  $logs
     * @return array<int, float> Minute timestamp => request count
     */
    protected function aggregateRequestsPerMinute($logs): array
    {
        $byMinute = $logs->groupBy(fn ($l) => $l->created_at?->format('Y-m-d H:i'));

        return $byMinute->mapWithKeys(function ($group, $minute) {
            $ts = $minute ? strtotime($minute) * 1000 : 0;

            return [$ts => $group->count()];
        })->sortKeys()->all();
    }
}
