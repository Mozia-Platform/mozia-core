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
     * @param  array{id: int, collection_id: int, data: array, acl: array|null, created_by?: int|null, created_at: string|null, updated_at: string|null}  $recordSnapshot
     * @param  array{id: int, collection_id: int, data: array, acl: array|null, created_by?: int|null, created_at: string|null, updated_at: string|null}|null  $previousRecordSnapshot
     * @param  string|null  $eventId  the domain event's identity (N3); null for a job queued without one
     */
    public function __construct(
        public readonly int $appId,
        public readonly int $collectionId,
        public readonly string $eventType,
        public readonly array $recordSnapshot,
        public readonly ?array $previousRecordSnapshot = null,
        public readonly ?string $eventId = null,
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

        if ($subscriptions === [] || $app === null) {
            return;
        }

        // N3: one delivery per event. A second job for the same event -- the event raised
        // twice, the broadcaster registered twice, the queue handing the job out again --
        // finds the claim taken and sends nothing.
        $claim = $this->deliveryClaimKey();
        if (! $this->claimDelivery($claim)) {
            return;
        }

        $sent = 0;

        try {
            $this->fanOut($subscriptions, $app, $subscriptionManager, $queryMatcher, $principalResolver, $metricsService, $sent);
        } catch (\Throwable $exception) {
            if ($sent === 0) {
                // Nobody has this event yet: give the claim back, so the queue's retry
                // delivers it instead of finding it already claimed.
                Cache::forget($claim);

                throw $exception;
            }

            // Some subscribers already have it. A retry would send it to them again, so the
            // rest are skipped -- the same trade as a transport outage (REL-09B): realtime
            // is at most once, and a client resynchronises with a query when it reconnects.
            Log::warning('Realtime fan-out interrupted; event dropped for the remaining recipients.', [
                'app_id' => $this->appId,
                'collection_id' => $this->collectionId,
                'event' => $this->eventType,
                'sent' => $sent,
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * @param  array<int, RealtimeSubscription>  $subscriptions
     * @param  int  $sent  incremented for every recipient a send was attempted for
     */
    protected function fanOut(
        array $subscriptions,
        App $app,
        RealtimeSubscriptionManager $subscriptionManager,
        RealtimeQueryMatcher $queryMatcher,
        RealtimePrincipalResolver $principalResolver,
        RealtimeMetricsService $metricsService,
        int &$sent,
    ): void {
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
        $storedRecord = $this->storedRecord();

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
                $storedRecord,
            );

            if ($payload === null) {
                continue;
            }

            $sent++;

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
        ?Record $storedRecord = null,
    ): ?array {
        // N3: the write is announced only to a recipient who may see it both as written and
        // as the record stands now. A job that runs after a later write -- or ahead of an
        // earlier one, with several workers -- must not hand a member that later write shut
        // out the content it can no longer read; such a member gets record.removed instead,
        // perhaps once per queued update. A repeated removal is harmless; a lost one is not.
        $currentVisible = $this->isVisible($subscription, $principal, $app, $currentRecord, $queryMatcher, $openToAppUsers, $openToPublicKeys)
            && ($storedRecord === null || $this->isVisible($subscription, $principal, $app, $storedRecord, $queryMatcher, $openToAppUsers, $openToPublicKeys));
        $previousVisible = $previousRecord !== null
            ? $this->isVisible($subscription, $principal, $app, $previousRecord, $queryMatcher, $openToAppUsers, $openToPublicKeys)
            : $currentVisible;

        if ($this->eventType === 'record.updated') {
            if ($previousVisible && ! $currentVisible) {
                return $this->removalPayload($currentRecord);
            }

            if (! $previousVisible && $currentVisible) {
                return $this->recordPayload('record.created', $currentRecord, $principal, $app, $storedRecord);
            }

            if (! $currentVisible) {
                return null;
            }

            return $this->recordPayload('record.updated', $currentRecord, $principal, $app, $storedRecord);
        }

        if (! $currentVisible) {
            return null;
        }

        return $this->recordPayload($this->eventType, $currentRecord, $principal, $app, $storedRecord);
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

        // ADR 0001 §3.8 — on an inheriting collection an app user's delivery is decided against the
        // parent's CURRENT ACL (loaded at dispatch time via a job-local cache), so a member removed
        // before this job runs stops receiving events, with no per-child rewrite. A malformed policy
        // fails closed.
        // §F8 — public keys are gated by the parent here too (anonymous, so the mandatory parent term
        // decides); otherwise a null/public child under child_read_acl: narrow would be delivered.
        $policy = $this->policyCollection()?->accessPolicy();
        if (($principal->isAppUser() || $principal->isPublicKey()) && $policy !== null && ! $policy->isNone()) {
            if ($policy->isDeny()) {
                return false;
            }
            if ($policy->hasParent()) {
                return app(\App\Support\Access\RecordAccess::class)
                    ->canRead($record, $this->policyCollection(), $principal, $app, $this->jobParentCache());
            }
        }

        return $record->canPrincipalRead($principal, $app);
    }

    /** Memoized collection for this job (current access_policy), loaded once per run. */
    private ?Collection $policyCollectionMemo = null;

    private bool $policyCollectionLoaded = false;

    private ?\App\Support\Access\ParentAccessCache $parentCacheMemo = null;

    private function policyCollection(): ?Collection
    {
        if (! $this->policyCollectionLoaded) {
            $this->policyCollectionMemo = Collection::query()
                ->where('app_id', $this->appId)
                ->whereKey($this->collectionId)
                ->first();
            $this->policyCollectionLoaded = true;
        }

        return $this->policyCollectionMemo;
    }

    /** Job-local parent cache (ADR §3.1): current parent ACLs, never shared across jobs. */
    private function jobParentCache(): \App\Support\Access\ParentAccessCache
    {
        return $this->parentCacheMemo ??= new \App\Support\Access\ParentAccessCache;
    }

    /** @return array<string, mixed> */
    protected function recordPayload(string $type, Record $record, PrincipalDTO $principal, App $app, ?Record $storedRecord = null): array
    {
        $data = $record->getFilteredDataForPrincipal($principal, $app);

        if ($storedRecord !== null) {
            // A field hidden from this recipient since the write stays hidden: the snapshot's
            // data is redacted by the record's current field ACL as well as its own.
            $redactor = new Record;
            $redactor->app_id = $this->appId;
            $redactor->collection_id = $this->collectionId;
            $redactor->acl = $storedRecord->acl;
            $redactor->created_by = $storedRecord->created_by;
            $redactor->data = $data;

            $data = $redactor->getFilteredDataForPrincipal($principal, $app);
        }

        $recordPayload = [
            'id' => $record->id,
            'data' => $data,
            'created_at' => $record->created_at?->toISOString(),
            'updated_at' => $record->updated_at?->toISOString(),
        ];

        // ADR 0001 — realtime carries the same AUTHORITATIVE author the REST read exposes
        // (RecordResource), so a subscriber sees the server-assigned author, not a client-forgeable
        // field. Exposed only when the collection's policy opts in (authorExposed).
        $policy = $this->policyCollection()?->accessPolicy();
        if ($policy !== null && $policy->authorExposed()) {
            $recordPayload['author'] = $record->created_by === null
                ? null
                : ['id' => $record->created_by, 'name' => \Modules\Apps\app\Models\AppUser::find($record->created_by)?->name];
        }

        return [
            'type' => $type,
            'collection_id' => $this->collectionId,
            'record' => $recordPayload,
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

    /**
     * N3: the cache key that names this event's single delivery.
     *
     * It used to be `app:collection:type:record:updated_at`. updated_at has whole-second
     * precision, so two updates of one record in the same second shared it and the second
     * was suppressed as a duplicate: every subscriber missed it, including the member it
     * shut out, who never got record.removed (RT-DEDUP-01). The key is now the domain
     * event's own identity, minted once per write, so only a repeat of the SAME event
     * collides. A job without one (built directly, or queued before the upgrade) falls back
     * to a fingerprint of everything it would announce: two different writes still differ,
     * and replaying the same job is still caught.
     *
     * Hashed, so the key has a fixed length whatever the snapshot holds.
     */
    protected function deliveryClaimKey(): string
    {
        // isset(), not a null check: a job serialized before $eventId existed is restored
        // with the property uninitialised, and reading it would throw.
        $identity = isset($this->eventId) && $this->eventId !== ''
            ? 'event|'.$this->eventId
            : 'content|'.serialize([
                $this->appId,
                $this->collectionId,
                $this->eventType,
                $this->recordSnapshot,
                $this->previousRecordSnapshot,
            ]);

        return 'mozia:realtime:delivery:'.hash('sha256', $identity);
    }

    /**
     * Take the event's delivery claim; false when another run already holds it.
     *
     * Held for `mozia.realtime.event_dedup_ttl` (default 300 s): longer than the queue's
     * retry_after (90 s) plus this job's backoff (30 s), so a job the queue hands out again
     * is still caught. The key is one event's own id, so a long window cannot swallow a
     * different write. Once it expires, a redelivered job is sent again. At least one
     * second: the cache refuses an add with a TTL of zero or less, which would have made
     * every event a "duplicate".
     */
    protected function claimDelivery(string $key): bool
    {
        $ttl = max(1, (int) config('mozia.realtime.event_dedup_ttl', 300));

        return Cache::add($key, 1, $ttl);
    }

    /**
     * The record as it stands now, for an event that announces a live record. Null for a
     * delete (the snapshot is the last state anyone may be told about) and for a record
     * that has since been deleted, whose own record.deleted follows.
     */
    protected function storedRecord(): ?Record
    {
        if ($this->eventType === 'record.deleted') {
            return null;
        }

        return Record::query()
            ->where('app_id', $this->appId)
            ->where('collection_id', $this->collectionId)
            ->whereKey($this->recordSnapshot['id'])
            ->first();
    }

    /**
     * @param  array{id: int, collection_id: int, data: array, acl: array|null, created_by?: int|null, created_at: string|null, updated_at: string|null}  $snapshot
     */
    protected function recordFromSnapshot(array $snapshot): Record
    {
        $record = new Record;
        $record->id = $snapshot['id'];
        $record->app_id = $this->appId;
        $record->collection_id = $snapshot['collection_id'];
        $record->data = $snapshot['data'] ?? [];
        $record->acl = $snapshot['acl'] ?? [];
        // The creator never changes, and the previous snapshot is built without it, so both
        // take it from the current one.
        $record->created_by = $snapshot['created_by'] ?? $this->recordSnapshot['created_by'] ?? null;
        $record->created_at = isset($snapshot['created_at']) ? \Carbon\Carbon::parse($snapshot['created_at']) : null;
        $record->updated_at = isset($snapshot['updated_at']) ? \Carbon\Carbon::parse($snapshot['updated_at']) : null;
        $record->exists = true;

        return $record;
    }
}
