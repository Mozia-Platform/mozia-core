<?php

namespace App\Jobs;

use App\Models\User;
use App\Realtime\RealtimePrincipalResolver;
use App\Realtime\RealtimeQueryMatcher;
use App\Realtime\RealtimeRecordEvent;
use App\Realtime\RealtimeSubscription;
use App\Realtime\RealtimeSubscriptionManager;
use App\Services\RealtimeMetricsService;
use App\Support\PrincipalDTO;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

class BroadcastRealtimeEventJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** @var array<int> */
    public array $backoff = [5, 10, 15];

    /**
     * @param  array{id: int, collection_id: int, data: array, acl: array|null, created_at: string|null, updated_at: string|null}  $recordSnapshot
     * @param  array{id: int, collection_id: int, data: array, acl: array|null, created_at: string|null, updated_at: string|null}|null  $previousRecordSnapshot
     */
    public function __construct(
        public readonly int $appId,
        public readonly int $collectionId,
        public readonly string $eventType,
        public readonly array $recordSnapshot,
        public readonly ?array $previousRecordSnapshot = null,
    ) {
        $this->connection = config('queue.realtime_connection', 'redis');
        $this->queue = config('queue.realtime_queue', 'realtime');
    }

    public function handle(
        RealtimeSubscriptionManager $subscriptionManager,
        RealtimeQueryMatcher $queryMatcher,
        RealtimePrincipalResolver $principalResolver,
        RealtimeMetricsService $metricsService,
    ): void {
        $subscriptions = $subscriptionManager->findForCollection($this->appId, $this->collectionId);
        $app = App::find($this->appId);

        if ($subscriptions === [] || $app === null || $this->isDuplicate($this->eventId())) {
            return;
        }

        // Re-read at emission, not just at subscribe: a collection closed to app users
        // after a subscription was opened must stop delivering to it.
        $collection = Collection::query()
            ->where('app_id', $this->appId)
            ->whereKey($this->collectionId)
            ->first();
        $openToAppUsers = $collection?->appUserCan('read') ?? false;
        $openToPublicKeys = $collection?->publicKeyCan('read') ?? false;

        $currentRecord = $this->recordFromSnapshot($this->recordSnapshot);
        $previousRecord = $this->previousRecordSnapshot === null
            ? null
            : $this->recordFromSnapshot($this->previousRecordSnapshot);

        $remaining = count($subscriptions);

        foreach ($subscriptions as $subscription) {
            $remaining--;
            $principal = $principalResolver->resolve($subscription);
            if ($principal === null) {
                $subscriptionManager->remove($subscription);

                continue;
            }

            $payload = $this->payloadForRecipient(
                $subscription,
                $principal,
                $app,
                $currentRecord,
                $previousRecord,
                $queryMatcher,
                $openToAppUsers,
                $openToPublicKeys,
            );

            if ($payload === null) {
                continue;
            }

            if (! $this->broadcast($subscription, $payload, $metricsService)) {
                // REL-09B: the transport is not answering. Each further recipient would wait
                // out the same connect or request timeout, so the event is dropped for them
                // too and the job ends normally: no retry, no failed job. Realtime is
                // best-effort (Beta); the write committed long before this ran.
                Log::warning('Realtime transport unreachable; event dropped.', [
                    'app_id' => $this->appId,
                    'collection_id' => $this->collectionId,
                    'event' => $this->eventType,
                    'skipped_recipients' => $remaining,
                ]);

                return;
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function payloadForRecipient(
        RealtimeSubscription $subscription,
        PrincipalDTO $principal,
        App $app,
        Record $currentRecord,
        ?Record $previousRecord,
        RealtimeQueryMatcher $queryMatcher,
        bool $openToAppUsers = false,
        bool $openToPublicKeys = false,
    ): ?array {
        $currentVisible = $this->isVisible($subscription, $principal, $app, $currentRecord, $queryMatcher, $openToAppUsers, $openToPublicKeys);
        $previousVisible = $previousRecord !== null
            ? $this->isVisible($subscription, $principal, $app, $previousRecord, $queryMatcher, $openToAppUsers, $openToPublicKeys)
            : $currentVisible;

        if ($this->eventType === 'record.updated') {
            if ($previousVisible && ! $currentVisible) {
                return $this->removalPayload($currentRecord);
            }

            if (! $previousVisible && $currentVisible) {
                return $this->recordPayload('record.created', $currentRecord, $principal, $app);
            }

            if (! $currentVisible) {
                return null;
            }

            return $this->recordPayload('record.updated', $currentRecord, $principal, $app);
        }

        if (! $currentVisible) {
            return null;
        }

        return $this->recordPayload($this->eventType, $currentRecord, $principal, $app);
    }

    protected function isVisible(
        RealtimeSubscription $subscription,
        PrincipalDTO $principal,
        App $app,
        Record $record,
        RealtimeQueryMatcher $queryMatcher,
        bool $openToAppUsers = false,
        bool $openToPublicKeys = false,
    ): bool {
        if ($principal->isAppUser() && ! $openToAppUsers) {
            return false;
        }

        // A public key's subscription stops delivering the moment the collection is
        // closed to it, the same way an app user's does.
        if ($principal->isPublicKey() && ! $openToPublicKeys) {
            return false;
        }

        $hiddenFields = $record->getHiddenFieldsForPrincipal($principal, $app);
        if ($queryMatcher->referencesAnyField($subscription->queryDto, $hiddenFields)) {
            return false;
        }

        if (! $queryMatcher->matches($record, $subscription->queryDto)) {
            return false;
        }

        if ($principal->isDashboardUser()) {
            $user = User::find($principal->dashboardUserId);

            return $user !== null && $record->canUserRead($user, $app);
        }

        return $record->canPrincipalRead($principal, $app);
    }

    /** @return array<string, mixed> */
    protected function recordPayload(string $type, Record $record, PrincipalDTO $principal, App $app): array
    {
        $data = $record->getFilteredDataForPrincipal($principal, $app);

        return [
            'type' => $type,
            'collection_id' => $this->collectionId,
            'record' => [
                'id' => $record->id,
                'data' => $data,
                'created_at' => $record->created_at?->toISOString(),
                'updated_at' => $record->updated_at?->toISOString(),
            ],
            'timestamp' => now()->toISOString(),
        ];
    }

    /** @return array<string, mixed> */
    protected function removalPayload(Record $record): array
    {
        return [
            'type' => 'record.removed',
            'collection_id' => $this->collectionId,
            'record' => ['id' => $record->id],
            'timestamp' => now()->toISOString(),
        ];
    }

    /**
     * Send one recipient's payload. False only when the transport itself could not be
     * reached; a failure about this payload is logged and the next recipient is still tried.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function broadcast(RealtimeSubscription $subscription, array $payload, RealtimeMetricsService $metricsService): bool
    {
        $payloadSize = strlen((string) json_encode($payload));
        $maxBytes = config('mozia.realtime.max_payload_bytes', 102400);

        if ($payloadSize > $maxBytes) {
            Log::warning('Realtime recipient payload exceeds threshold', [
                'app_id' => $subscription->appId,
                'collection_id' => $subscription->collectionId,
                'subscription_id' => $subscription->id,
                'size_bytes' => $payloadSize,
                'max_bytes' => $maxBytes,
            ]);
        }

        try {
            broadcast(new RealtimeRecordEvent($subscription->broadcastChannelName(), $payload, $subscription->id));
            $metricsService->recordEvent($subscription->appId);
        } catch (\Throwable $exception) {
            if (self::isTransportFailure($exception)) {
                return false;
            }

            Log::warning('Realtime subscription broadcast failed', [
                'subscription_id' => $subscription->id,
                'exception' => $exception::class,
            ]);
        }

        return true;
    }

    /**
     * The Pusher client reports a connection-level failure as a BroadcastException carrying
     * the cURL error: could not resolve (6), connect (7), timed out (28), TLS handshake (35),
     * empty reply (52), receive failure (56). Anything else -- a 4xx/5xx from the server
     * about this payload -- is not an outage.
     */
    protected static function isTransportFailure(\Throwable $exception): bool
    {
        return $exception instanceof BroadcastException
            && preg_match('/cURL error (6|7|28|35|52|56)\b/', $exception->getMessage()) === 1;
    }

    protected function eventId(): string
    {
        $timestamp = $this->recordSnapshot['updated_at']
            ?? $this->recordSnapshot['created_at']
            ?? now()->toISOString();

        return sprintf('%d:%d:%s:%d:%s', $this->appId, $this->collectionId, $this->eventType, $this->recordSnapshot['id'], $timestamp);
    }

    protected function isDuplicate(string $eventId): bool
    {
        $key = 'mozia:event:'.md5($eventId);

        return ! Cache::add($key, 1, config('mozia.realtime.event_dedup_ttl', 5));
    }

    /**
     * @param  array{id: int, collection_id: int, data: array, acl: array|null, created_at: string|null, updated_at: string|null}  $snapshot
     */
    protected function recordFromSnapshot(array $snapshot): Record
    {
        $record = new Record;
        $record->id = $snapshot['id'];
        $record->app_id = $this->appId;
        $record->collection_id = $snapshot['collection_id'];
        $record->data = $snapshot['data'] ?? [];
        $record->acl = $snapshot['acl'] ?? [];
        $record->created_at = isset($snapshot['created_at']) ? \Carbon\Carbon::parse($snapshot['created_at']) : null;
        $record->updated_at = isset($snapshot['updated_at']) ? \Carbon\Carbon::parse($snapshot['updated_at']) : null;
        $record->exists = true;

        return $record;
    }
}
