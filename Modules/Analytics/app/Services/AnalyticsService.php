<?php

namespace Modules\Analytics\app\Services;

use App\Support\Database\Dialect\DialectResolver;
use Modules\Analytics\app\Models\Analytic;
use Modules\Apps\app\Models\App;

class AnalyticsService
{
    public const DEFAULT_LIST_LIMIT = 20;

    /**
     * The largest page the event list returns: the records listing's maximum
     * (RecordQueryParser::MAX_LIMIT). Bulk reads beyond it are the export plugin's job,
     * which has its own cap (5000).
     */
    public const MAX_LIST_LIMIT = 1000;

    /**
     * The page size actually applied for a requested one.
     *
     * The caller's `limit` used to reach take() as sent. A negative value makes the query
     * builder drop the LIMIT clause altogether, so `?limit=-1` returned every event of
     * the app in one response, as did any very large value.
     */
    public static function clampListLimit(int $limit): int
    {
        return max(1, min($limit, self::MAX_LIST_LIMIT));
    }

    /**
     * List paginated analytics for an app with optional event filter.
     *
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int}
     */
    public function listForApp(App $app, int $limit = self::DEFAULT_LIST_LIMIT, int $skip = 0, ?string $event = null): array
    {
        $limit = self::clampListLimit($limit);
        $skip = max(0, $skip);

        $query = Analytic::query()
            ->where('app_id', $app->id);

        if ($event) {
            $query->where('event', $event);
        }

        $total = $query->count();

        $items = (clone $query)
            ->latest()
            ->skip($skip)
            ->take($limit)
            ->get();

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Whether analytics can be recorded: the Analytics module is installed and enabled.
     *
     * This reads the in-memory module registry (modules_statuses.json), never the database,
     * so it adds no query to the write path. It intentionally does not probe for the table:
     * a present-but-unmigrated table is handled by the caller isolating the failure, so a
     * misconfiguration is logged rather than silently masked on every write.
     */
    public function isAvailable(): bool
    {
        try {
            $module = app('modules')->find('Analytics');

            return $module !== null && $module->isEnabled();
        } catch (\Throwable) {
            // No module registry available (e.g. a minimal context): treat as unavailable.
            return false;
        }
    }

    /**
     * Track an analytics event for an app.
     *
     * @param  array{event: string, payload?: array<string, mixed>}  $data
     */
    public function track(App $app, array $data): Analytic
    {
        return Analytic::query()->create([
            'app_id' => $app->id,
            'event' => $data['event'],
            'payload' => $data['payload'] ?? null,
        ]);
    }

    /**
     * Get event counts grouped by event name for an app.
     *
     * @return array<string, int>
     */
    public function getEventCounts(App $app): array
    {
        return Analytic::query()
            ->where('app_id', $app->id)
            ->selectRaw('event, count(*) as count')
            ->groupBy('event')
            ->pluck('count', 'event')
            ->toArray();
    }

    /**
     * Get event counts grouped by day for the last N days.
     *
     * @return array<string, int> Date string (Y-m-d) => count
     */
    public function getEventsOverTime(App $app, int $days = 7): array
    {
        $since = now()->subDays($days)->startOfDay();

        $query = Analytic::query();
        $dateExpr = app(DialectResolver::class)->for($query->getConnection())->json()->calendarDate('created_at');

        $results = $query
            ->where('app_id', $app->id)
            ->where('created_at', '>=', $since)
            ->selectRaw("{$dateExpr} as date, count(*) as count")
            ->groupBy('date')
            ->orderBy('date')
            ->pluck('count', 'date')
            ->toArray();

        $filled = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = now()->subDays($i)->format('Y-m-d');
            $filled[$date] = $results[$date] ?? 0;
        }

        return $filled;
    }
}
