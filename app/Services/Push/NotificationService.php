<?php

namespace App\Services\Push;

use App\Exceptions\Push\IdempotencyConflictException;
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

        // App-scoped idempotency bound to the request semantics: a repeat with the SAME key AND the
        // SAME normalized request (payload + target + schedule) is a safe replay and returns the
        // existing notification; the same key with a DIFFERENT request is a conflict (409), never a
        // silent return of an unrelated notification.
        $fingerprint = $this->fingerprint($payload, $target, $scheduledAt);
        if ($idempotencyKey !== null) {
            $existing = Notification::query()
                ->where('app_id', $app->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing !== null) {
                return $this->reconcileIdempotent($existing, $fingerprint);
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
            // the unique (app_id, idempotency_key). Return that winning notification if the request
            // matches; a different request with the same key is still a conflict.
            if ($idempotencyKey !== null) {
                $existing = Notification::query()->where('app_id', $app->id)->where('idempotency_key', $idempotencyKey)->first();
                if ($existing !== null) {
                    return $this->reconcileIdempotent($existing, $fingerprint);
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

    /**
     * A safe replay returns the existing notification; a key reused with a different request is a
     * conflict. The comparison is on the normalized request, not the raw bytes, so cosmetic
     * reordering of target ids or data keys still counts as the same request.
     */
    private function reconcileIdempotent(Notification $existing, string $fingerprint): Notification
    {
        if ($this->fingerprintOf($existing) !== $fingerprint) {
            throw new IdempotencyConflictException;
        }

        return $existing;
    }

    /**
     * @param  array{mode: string, installation_ids?: array<int>, app_user_ids?: array<int>, channels?: array<string>}  $target
     */
    private function fingerprint(PushPayload $payload, array $target, ?Carbon $scheduledAt): string
    {
        return $this->canonicalFingerprint(
            (string) $payload->title,
            (string) $payload->body,
            is_array($payload->data) ? $payload->data : [],
            $target,
            $scheduledAt?->getTimestamp(),
        );
    }

    private function fingerprintOf(Notification $notification): string
    {
        return $this->canonicalFingerprint(
            (string) $notification->title,
            (string) $notification->body,
            is_array($notification->data) ? $notification->data : [],
            is_array($notification->target) ? $notification->target : [],
            $notification->scheduled_at?->getTimestamp(),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $target
     */
    private function canonicalFingerprint(string $title, string $body, array $data, array $target, ?int $scheduledTs): string
    {
        $canonical = [
            'title' => $title,
            'body' => $body,
            'data' => $this->normalizeValue($data),
            'target' => $this->normalizeTarget($target),
            'scheduled_ts' => $scheduledTs,
        ];

        return hash('sha256', (string) json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  array<string, mixed>  $target
     * @return array<string, mixed>
     */
    private function normalizeTarget(array $target): array
    {
        $out = ['mode' => (string) ($target['mode'] ?? '')];

        if (! empty($target['installation_ids'])) {
            $ids = array_values(array_unique(array_map('intval', $target['installation_ids'])));
            sort($ids);
            $out['installation_ids'] = $ids;
        }
        if (! empty($target['app_user_ids'])) {
            $ids = array_values(array_unique(array_map('intval', $target['app_user_ids'])));
            sort($ids);
            $out['app_user_ids'] = $ids;
        }
        if (! empty($target['channels'])) {
            $ch = array_values(array_unique(array_map('strval', $target['channels'])));
            sort($ch);
            $out['channels'] = $ch;
        }

        return $out;
    }

    /**
     * Recursively key-sort associative arrays so a reordered data payload hashes the same; lists
     * keep their order (position is meaningful in a list).
     */
    private function normalizeValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $isList = array_is_list($value);
        $out = [];
        foreach ($value as $key => $inner) {
            $out[$key] = $this->normalizeValue($inner);
        }
        if (! $isList) {
            ksort($out);
        }

        return $out;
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
