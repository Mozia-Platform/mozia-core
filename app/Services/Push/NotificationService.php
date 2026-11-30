<?php

namespace App\Services\Push;

use App\Exceptions\Push\PushUnavailableException;
use App\Jobs\SendPushNotificationJob;
use App\Models\Notification;
use App\Models\NotificationDelivery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\Installation;

/**
 * Create and fan out push notification requests (Push-04). Persists the request + per-installation
 * delivery rows in one transaction, and dispatches delivery jobs only AFTER that transaction
 * commits. No provider network call happens here (never inside a transaction / quota lock).
 */
class NotificationService
{
    public function __construct(
        private PushProviderConfigResolverInterface $configResolver,
    ) {}

    private const FAN_OUT_LIMIT = 10000;

    /**
     * @param  array{mode: string, installation_ids?: array<int>, app_user_ids?: array<int>, channels?: array<string>}  $target
     *
     * @throws PushUnavailableException  when no targeted installation has a configured provider
     */
    public function create(
        App $app,
        PushPayload $payload,
        array $target,
        ?string $idempotencyKey = null,
        ?Carbon $scheduledAt = null,
        ?string $createdByType = null,
        ?string $createdById = null,
    ): Notification {
        // Per-app send rate limit (Push-05): bound how many notification requests an app may create
        // per minute. Operator-configurable; abuse-resistant and tenant-isolated (keyed per app).
        $perMinute = (int) config('mozia.push.send_rate_per_minute', 120);
        if (RateLimiter::tooManyAttempts("push-send:{$app->id}", $perMinute)) {
            abort(429, 'Push send rate limit exceeded for this app.');
        }
        RateLimiter::hit("push-send:{$app->id}", 60);

        // App-scoped idempotency: a repeat request with the same key returns the existing one.
        if ($idempotencyKey !== null) {
            $existing = Notification::query()
                ->where('app_id', $app->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        $installations = $this->resolveTargets($app, $target);
        if ($installations->isEmpty()) {
            // Nothing to send: not an error oracle (another app's ids simply resolve empty), but
            // fail closed if the app has no provider configured at all.
            if (! $this->anyProviderConfigured($app)) {
                throw new PushUnavailableException;
            }
        }
        if ($installations->count() > self::FAN_OUT_LIMIT) {
            abort(422, 'Too many targets for a single notification.');
        }

        $deliverable = $installations->filter(
            fn (Installation $i): bool => $i->push_type !== null
                && $this->configResolver->isProviderConfigured($app, $i->push_type)
        );
        if ($deliverable->isEmpty() && $installations->isNotEmpty()) {
            throw new PushUnavailableException; // targets exist but no configured provider for them
        }

        $isScheduled = $scheduledAt !== null && $scheduledAt->isFuture();

        try {
            $notification = $this->persist($app, $payload, $target, $idempotencyKey, $scheduledAt, $isScheduled, $deliverable, $createdByType, $createdById);
        } catch (\Illuminate\Database\QueryException $e) {
            // Idempotency race: a concurrent request with the same key inserted first and tripped
            // the unique (app_id, idempotency_key). Return that winning notification; it already
            // owns the dispatch.
            if ($idempotencyKey !== null) {
                $existing = Notification::query()->where('app_id', $app->id)->where('idempotency_key', $idempotencyKey)->first();
                if ($existing !== null) {
                    return $existing;
                }
            }
            throw $e;
        }

        // Durable dispatch: only after commit, so a job never references an uncommitted row. If the
        // process dies between commit and dispatch the rows remain in 'queued'/'scheduled' with a
        // due next_attempt_at, and the reconcile command re-dispatches them (Push-05).
        if (! $isScheduled) {
            DB::afterCommit(function () use ($notification): void {
                $notification->deliveries()->pluck('id')->each(
                    fn ($id) => SendPushNotificationJob::dispatch((int) $id)
                );
            });
        }

        return $notification;
    }

    /**
     * @param  array{mode: string, installation_ids?: array<int>, app_user_ids?: array<int>, channels?: array<string>}  $target
     * @param  \Illuminate\Support\Collection<int, Installation>  $deliverable
     */
    private function persist(
        App $app,
        PushPayload $payload,
        array $target,
        ?string $idempotencyKey,
        ?Carbon $scheduledAt,
        bool $isScheduled,
        \Illuminate\Support\Collection $deliverable,
        ?string $createdByType,
        ?string $createdById,
    ): Notification {
        return DB::transaction(function () use ($app, $payload, $target, $idempotencyKey, $scheduledAt, $isScheduled, $deliverable, $createdByType, $createdById): Notification {
            $notification = Notification::query()->create([
                'app_id' => $app->id,
                'created_by_type' => $createdByType,
                'created_by_id' => $createdById,
                'title' => $payload->title,
                'body' => $payload->body,
                'data' => $payload->data,
                'target' => $target,
                'status' => $isScheduled ? PushDeliveryStatus::Scheduled->value : PushDeliveryStatus::Queued->value,
                'scheduled_at' => $scheduledAt,
                'idempotency_key' => $idempotencyKey,
            ]);

            foreach ($deliverable as $installation) {
                NotificationDelivery::query()->create([
                    'notification_id' => $notification->id,
                    'app_id' => $app->id,
                    'installation_id' => $installation->id,
                    'provider' => (string) $installation->push_type,
                    'device_token' => (string) $installation->device_token, // snapshot for conditional cleanup
                    'status' => $isScheduled ? PushDeliveryStatus::Scheduled->value : PushDeliveryStatus::Queued->value,
                    'next_attempt_at' => $scheduledAt,
                ]);
            }

            return $notification;
        });
    }

    /**
     * Cancel a notification: mark every non-terminal delivery (and the request) Cancelled. An
     * already-accepted provider message cannot be recalled, so terminal deliveries are left as-is.
     */
    public function cancel(Notification $notification): int
    {
        $cancelled = $notification->deliveries()
            ->whereIn('status', [
                PushDeliveryStatus::Scheduled->value,
                PushDeliveryStatus::Queued->value,
                PushDeliveryStatus::RetryPending->value,
                PushDeliveryStatus::OutcomeUnknown->value,
            ])
            ->update(['status' => PushDeliveryStatus::Cancelled->value, 'next_attempt_at' => null]);

        $notification->update(['status' => PushDeliveryStatus::Cancelled->value]);

        return $cancelled;
    }

    /**
     * Authorized manual retry: requeue the failed/ambiguous deliveries of a notification. Does not
     * reset the attempt counter (retries stay bounded); re-dispatches after commit.
     */
    public function retry(Notification $notification): int
    {
        $deliveries = $notification->deliveries()
            ->whereIn('status', [PushDeliveryStatus::Failed->value, PushDeliveryStatus::OutcomeUnknown->value])
            ->get();

        foreach ($deliveries as $delivery) {
            $delivery->update([
                'status' => PushDeliveryStatus::Queued->value,
                'next_attempt_at' => now(),
                'claimed_at' => null,
                'claimed_by' => null,
            ]);
        }

        DB::afterCommit(function () use ($deliveries): void {
            $deliveries->each(fn (NotificationDelivery $d) => SendPushNotificationJob::dispatch((int) $d->id));
        });

        return $deliveries->count();
    }

    private function anyProviderConfigured(App $app): bool
    {
        return $this->configResolver->isProviderConfigured($app, 'fcm')
            || $this->configResolver->isProviderConfigured($app, 'apns');
    }

    /**
     * Resolve the targeted installations, scoped to THIS app only.
     *
     * @param  array{mode: string, installation_ids?: array<int>, app_user_ids?: array<int>, channels?: array<string>}  $target
     * @return \Illuminate\Support\Collection<int, Installation>
     */
    private function resolveTargets(App $app, array $target): \Illuminate\Support\Collection
    {
        $query = Installation::query()->where('app_id', $app->id)->whereNotNull('device_token');

        match ($target['mode'] ?? '') {
            'installation' => $query->whereIn('id', array_map('intval', $target['installation_ids'] ?? [])),
            'app_user' => $query->whereIn('app_user_id', array_map('intval', $target['app_user_ids'] ?? [])),
            'channel' => $query->whereIn('device_type', array_values($target['channels'] ?? [])),
            'all' => null,
            default => $query->whereRaw('1 = 0'), // unknown mode targets nothing
        };

        return $query->limit(self::FAN_OUT_LIMIT + 1)->get();
    }
}
