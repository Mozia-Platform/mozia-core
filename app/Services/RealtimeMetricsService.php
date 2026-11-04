<?php

namespace App\Services;

use App\Realtime\RealtimeSubscriptionManager;
use Illuminate\Support\Facades\Redis;
use Modules\Apps\app\Models\App;

/**
 * Aggregates realtime metrics for an app: connections, subscriptions, events/sec.
 */
class RealtimeMetricsService
{
    protected const EVENTS_KEY_PREFIX = 'mozia:realtime:events';

    protected const EVENTS_TTL_SECONDS = 120;

    public function __construct(
        protected RealtimeSubscriptionManager $subscriptionManager,
    ) {}

    /**
     * Get realtime metrics for an app.
     *
     * @return array{
     *   connections_count: int,
     *   subscriptions_count: int,
     *   subscriptions_by_collection: array<int, array{collection_id: int, collection_name: string, count: int}>,
     *   events_per_second: float,
     * }
     */
    public function getMetrics(App $app): array
    {
        $subscriptionsByCollection = [];
        $allConnectionIds = [];

        foreach ($app->collections as $collection) {
            $subscriptions = $this->subscriptionManager->findForCollection(
                $app->id,
                $collection->id,
            );

            $count = count($subscriptions);
            $subscriptionsByCollection[] = [
                'collection_id' => $collection->id,
                'collection_name' => $collection->name,
                'count' => $count,
            ];

            foreach ($subscriptions as $sub) {
                $allConnectionIds[] = $sub->connectionId;
            }
        }

        $connectionsCount = count(array_unique($allConnectionIds));
        $subscriptionsCount = array_sum(array_column($subscriptionsByCollection, 'count'));
        $eventsPerSecond = $this->getEventsPerSecond($app->id);

        return [
            'connections_count' => $connectionsCount,
            'subscriptions_count' => $subscriptionsCount,
            'subscriptions_by_collection' => $subscriptionsByCollection,
            'events_per_second' => round($eventsPerSecond, 2),
        ];
    }

    /**
     * Record a realtime broadcast event (called from RealtimeEventBroadcaster).
     */
    public function recordEvent(int $appId): void
    {
        try {
            $minute = now()->format('Y-m-d-H-i');
            $key = self::EVENTS_KEY_PREFIX.":app:{$appId}:{$minute}";
            Redis::incr($key);
            Redis::expire($key, self::EVENTS_TTL_SECONDS);
        } catch (\Throwable) {
            // Redis unavailable — skip
        }
    }

    protected function getEventsPerSecond(int $appId): float
    {
        try {
            $pattern = self::EVENTS_KEY_PREFIX.":app:{$appId}:*";
            $keys = Redis::keys($pattern);

            if (empty($keys)) {
                return 0.0;
            }

            $prefix = (string) config('database.redis.options.prefix', '');
            $total = 0;
            $now = now();

            foreach ($keys as $key) {
                $keyStr = is_string($key) ? $key : (string) $key;
                $keyForGet = $prefix && str_starts_with($keyStr, $prefix)
                    ? substr($keyStr, strlen($prefix))
                    : $keyStr;

                $parts = explode(':', $keyStr);
                $minutePart = end($parts);
                $minuteDate = \Carbon\Carbon::createFromFormat('Y-m-d-H-i', $minutePart);

                if ($minuteDate && $minuteDate->diffInMinutes($now) <= 1) {
                    $val = Redis::get($keyForGet);

                    $total += (int) $val;
                }
            }

            return $total > 0 ? $total / 60.0 : 0.0;
        } catch (\Throwable) {
            return 0.0;
        }
    }
}
