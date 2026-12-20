<?php

namespace Modules\Records\app\Services;

use App\Contracts\DomainEventOutbox;
use App\Contracts\QuotaServiceInterface;
use App\Contracts\QuotaUsageTrackerInterface;
use App\Enums\WebhookEventType;
use App\Events\RecordCreated;
use App\Events\RecordDeleted;
use App\Events\RecordUpdated;
use App\Exceptions\CloudCode\CloudCodeDisabledException;
use App\Exceptions\QuotaExceededException;
use App\Models\CloudHook;
use App\Models\User;
use App\Services\CloudCode\HookExecutor;
use App\Support\Access\CollectionAccessPolicy;
use App\Support\Access\ParentAccessCache;
use App\Support\Access\RecordAccess;
use App\Support\AppContext;
use App\Support\PrincipalDTO;
use App\Support\Query\QueryDTO;
use App\Support\Query\RecordReadScope;
use App\Support\Schema\LegacyRelationDeleteRules;
use App\Support\Schema\RecordRelationResolver;
use App\Support\Schema\RecordSchemaValidator;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Repositories\RecordRepository;
use Modules\Records\app\Support\RelationWriteLocks;

class RecordService
{
    /**
     * How many times a record write's transaction runs when the database reports a
     * deadlock or a serialization failure (Laravel's concurrency-error detection:
     * PostgreSQL 40001 / "deadlock detected", MySQL and MariaDB 1213 / 40001 and lock
     * wait timeouts). The write takes row locks in one global order (RelationWriteLocks),
     * so a deadlock needs a lock taken outside that order -- InnoDB gap locks, DDL in a
     * collection delete. The rolled-back attempt left nothing behind; the next one
     * re-reads and re-checks everything under fresh locks.
     */
    public const WRITE_ATTEMPTS = 3;

    public function __construct(
        protected RecordRepository $repository,
        protected RecordSchemaValidator $schemaValidator,
        protected RecordRelationResolver $relationResolver,
        protected HookExecutor $hookExecutor,
        protected QuotaUsageTrackerInterface $usageTracker,
        protected QuotaServiceInterface $quotaService,
        protected LegacyRelationDeleteRules $legacyDeleteRules,
        protected RelationWriteLocks $relationLocks,
        protected DomainEventOutbox $outbox,
        protected \App\Services\LifecycleHooks\BeforeHookRunner $lifecycleBefore,
        protected \App\Services\LifecycleHooks\AfterHookDispatcher $lifecycleAfter,
    ) {}

    /**
     * When set, seeds the lifecycle-hook recursion depth for writes driven OFF the HTTP request path
     * (Core 1.6.0 — the Functions broker: a function at depth D writing a record must start any hook it
     * triggers at depth D, so a function -> write -> hook -> function loop stays bounded by max_depth).
     * Null = derive depth from the request's signed Mozia-Hook-Depth header, as before.
     */
    public ?int $hookDepthOverride = null;

    /**
     * Build the per-write lifecycle-hook context (Core 1.5.0). The recursion depth is taken from the
     * inbound Mozia-Hook-Depth header — a record write driven by a hook endpoint echoes it — so the
     * engine can refuse unbounded hook→write→hook loops. The actor is a compact, non-sensitive
     * descriptor; never a token or secret.
     */
    protected function makeHookContext(?PrincipalDTO $principal): \App\Services\LifecycleHooks\HookContext
    {
        // A broker-driven write (no HTTP request) seeds depth explicitly; trust it (server-set, not client).
        if ($this->hookDepthOverride !== null) {
            $actor = [];
            if ($principal !== null) {
                $actor = array_filter([
                    'type' => $principal->isAppUser() ? 'app_user' : 'key',
                    'id' => $principal->isAppUser() ? $principal->appUserId : null,
                ], static fn ($v) => $v !== null);
            }

            return \App\Services\LifecycleHooks\HookContext::fresh($actor, max(0, $this->hookDepthOverride));
        }

        $depth = 0;
        try {
            $header = request()?->header(\App\Services\LifecycleHooks\LifecycleHookRequest::HEADER_DEPTH);
            // Trust the inbound depth ONLY when it is a valid server-signed token — a plaintext or
            // forged value is ignored (treated as a fresh request at depth 0), so a client cannot
            // inflate the depth to self-DoS and a hook cannot forge a lower value.
            $verified = \App\Services\LifecycleHooks\HookDepthToken::verify(is_string($header) ? $header : null);
            if ($verified !== null) {
                $depth = $verified;
            }
        } catch (\Throwable) {
            // no request context (console/queue) — depth 0
        }

        $actor = [];
        if ($principal !== null) {
            $actor = array_filter([
                'type' => $principal->isAppUser() ? 'app_user' : 'key',
                'id' => $principal->isAppUser() ? $principal->appUserId : null,
            ], static fn ($v) => $v !== null);
        }

        return \App\Services\LifecycleHooks\HookContext::fresh($actor, $depth);
    }

    /**
     * Capture a record domain event into the transactional outbox, on the SAME connection as the
     * mutation (so it commits atomically). A dedicated ULID per write is the idempotency key; a
     * rolled-back attempt discards its row, and the Null binding makes this a no-op when webhooks
     * are unavailable. Payload is metadata-first (empty this release) — never the record body.
     */
    protected function recordToOutbox(WebhookEventType $type, App $app, Record $record): void
    {
        $this->outbox->record(
            (string) \Illuminate\Support\Str::ulid(),
            $type->value,
            (int) $app->id,
            'record',
            (int) $record->id,
            $record->collection_id !== null ? (int) $record->collection_id : null,
            \Illuminate\Support\Carbon::now(),
            [],
        );
    }

    /**
     * Query records for a collection using the Parse-style query engine.
     *
     * @return array{items: EloquentCollection, total: int}
     */
    public function query(Collection $collection, QueryDTO $queryDTO, ?RecordReadScope $scope = null): array
    {
        return $this->repository->query($collection, $queryDTO, $scope);
    }

    /**
     * List records for a collection (simple list, no cursor).
     *
     * @return array{items: EloquentCollection, total: int}
     */
    public function listForCollection(Collection $collection, int $limit = 25, ?RecordReadScope $scope = null): array
    {
        $queryDTO = new QueryDTO(
            conditions: [],
            orders: [['field' => 'created_at', 'direction' => 'desc']],
            limit: $limit,
            skip: 0,
        );

        return $this->repository->query($collection, $queryDTO, $scope);
    }

    /**
     * Filter records by ACL for a principal or dashboard user.
     * Preserves cursor pagination metadata when present.
     *
     * PrincipalDTO (API key / session token): master key → full access; app user → ACL by user_id; key → public only.
     * User (dashboard): uses canUserRead (roles, users, owner).
     *
     * @param  array{items: EloquentCollection, total: int, next_cursor?: string|null, prev_cursor?: string|null}  $result
     * @return array{items: EloquentCollection, total: int, next_cursor?: string|null, prev_cursor?: string|null}
     */
    public function filterByAcl(array $result, ?User $user, App $app, ?PrincipalDTO $principal = null, ?Collection $collection = null): array
    {
        if ($user !== null) {
            $filtered = $result['items']->filter(fn (Record $record) => $record->canUserRead($user, $app));

            return $this->buildFilteredResult($result, $filtered);
        }

        if ($principal !== null) {
            if ($principal->isMasterKey) {
                return $result;
            }

            // ADR 0001 — on an inheriting collection a child's read derives from its parent's CURRENT
            // ACL (so a removed member loses access with no child rewrite). This model filter is the
            // engine-independent backstop. It governs app users AND public keys (§F8): a public key is
            // anonymous, so the mandatory parent term denies it any child whose parent is not
            // public/unrestricted-readable — never a bypass under child_read_acl: narrow.
            $policy = $collection?->accessPolicy();
            $inheriting = $collection !== null && $policy !== null && $policy->isActive() && $policy->hasParent();
            if ($inheriting && ($principal->isAppUser() || $principal->isPublicKey())) {
                $access = app(RecordAccess::class);
                $parents = new ParentAccessCache;
                $parentIds = [];
                foreach ($result['items'] as $record) {
                    $pid = CollectionAccessPolicy::canonicalParentId(($record->data[$policy->parentField()] ?? null));
                    if ($pid !== null) {
                        $parentIds[] = $pid;
                    }
                }
                $parents->prefetch($app->id, (int) $policy->parentCollectionId(), $parentIds);

                $filtered = $result['items']->filter(
                    fn (Record $record) => $access->canRead($record, $collection, $principal, $app, $parents)
                );

                return $this->buildFilteredResult($result, $filtered);
            }

            if ($principal->isAppUser()) {
                $filtered = $result['items']->filter(fn (Record $record) => $record->canPrincipalRead($principal, $app));

                return $this->buildFilteredResult($result, $filtered);
            }

            if ($principal->isKey()) {
                $filtered = $result['items']->filter(function (Record $record): bool {
                    $acl = $record->acl;

                    return empty($acl) || ! isset($acl['read']);
                });

                return $this->buildFilteredResult($result, $filtered);
            }

            if ($principal->isDashboardUser()) {
                $dashboardUser = User::find($principal->dashboardUserId);
                if ($dashboardUser) {
                    $filtered = $result['items']->filter(fn (Record $record) => $record->canUserRead($dashboardUser, $app));

                    return $this->buildFilteredResult($result, $filtered);
                }
            }
        }

        $filtered = $result['items']->filter(function (Record $record): bool {
            $acl = $record->acl;

            return empty($acl) || ! isset($acl['read']);
        });

        return $this->buildFilteredResult($result, $filtered);
    }

    /**
     * @return array{items: EloquentCollection, total?: int|null, next_cursor?: string|null, prev_cursor?: string|null}
     */
    protected function buildFilteredResult(array $original, EloquentCollection $filtered): array
    {
        $out = [
            'items' => $filtered->values(),
        ];

        // REL-03: a scoped result was authorized in the query, so its total counts the
        // authorized matches and its cursors were built from authorized rows. This filter
        // is then defence in depth and should drop nothing. If it does, the query and the
        // model disagree: the row is still withheld, the cursors are withheld too because
        // either may name that row, and the disagreement is logged by count, never content.
        //
        // REL-04: the total is withheld as well. "The query's count minus what this page
        // dropped" still counts every refused row outside the window, so it can report
        // more records than the caller may read. No total is the only answer that is
        // never wrong; the response simply omits meta.total.
        if (! empty($original['acl_scoped'])) {
            $dropped = $original['items']->count() - $filtered->count();

            if ($dropped > 0) {
                Log::error('REL-03: record ACL query scope admitted rows the model ACL refused.', ['dropped' => $dropped]);
                $original['next_cursor'] = $original['prev_cursor'] = null;
            } elseif (array_key_exists('total', $original) && $original['total'] !== null) {
                $out['total'] = $original['total'];
            }
        } elseif (array_key_exists('total', $original) && $original['total'] !== null) {
            $out['total'] = $filtered->count();
        }

        if (array_key_exists('next_cursor', $original)) {
            $out['next_cursor'] = $original['next_cursor'];
        }
        if (array_key_exists('prev_cursor', $original)) {
            $out['prev_cursor'] = $original['prev_cursor'];
        }

        return $out;
    }

    /**
     * Create a new record.
     *
     * $nameableAppUserIds come from RelationAccessGuard::nameableAppUserIds() and are
     * passed to every schema validation (R4).
     *
     * $authorize is the caller's own create authorization (5.7). It already ran before
     * this was called; it runs again inside the transaction, on the collection as locked
     * (RelationWriteLocks), so a permission revoked in between refuses the write exactly
     * as the first check would have. Null for callers that authorize nothing.
     *
     * @param  array{data: array<string, mixed>, acl?: array<string, mixed>}  $input
     * @param  array<int, int>  $nameableAppUserIds
     * @param  (Closure(Collection, Record|null): mixed)|null  $authorize
     */
    public function create(
        App $app,
        Collection $collection,
        array $input,
        ?AppContext $context = null,
        ?PrincipalDTO $principal = null,
        array $nameableAppUserIds = [],
        ?Closure $authorize = null,
    ): Record {
        $this->schemaValidator->validateForCreate($input['data'], $collection, $nameableAppUserIds);

        $createdBy = $principal?->isAppUser() ? $principal->appUserId : null;
        $acl = $input['acl'] ?? null;

        // ADR 0001 — on an inheriting collection the child's read is derived from its parent, so
        // the F4 owner-only default does NOT apply ("no read grant" means the parent decides). The
        // client may not choose the child's read ACL under `reject`, and a server-assigned author
        // field (F2) is filled by Core and may never be forged.
        $policy = $collection->accessPolicy();
        $inheriting = $policy->hasParent() && $createdBy !== null;

        if ($inheriting && $policy->childReadAclRejects()) {
            $clientRead = is_array($acl) ? ($acl['read'] ?? null) : null;
            if (is_array($clientRead) && self::readGrantNamesSomeone($clientRead)) {
                throw ValidationException::withMessages([
                    'acl.read' => ['This collection inherits read access from its parent; acl.read may not be set here (ACL_INHERITED).'],
                ]);
            }
            // Store the fail-closed marker: if inheritance is ever switched off the plain rule
            // makes this owner-only, never public.
            $rest = is_array($acl) ? array_diff_key($acl, ['read' => true]) : [];
            $acl = ['read' => ['parent' => true]] + $rest;
        } elseif ($createdBy !== null && ($acl === null || $acl === [])) {
            $acl = [
                'read' => ['app_users' => [$createdBy]],
                'write' => ['app_users' => [$createdBy]],
            ];
        } elseif ($createdBy !== null && self::aclReadsAsPublicByOmission($acl)) {
            // F4: the same applies to an ACL that names no reader -- `write` only,
            // `field_access` only, or `read: null`. It gets the owner-only read grant the
            // default would have written, and the rest is kept as sent: `write` never
            // widens a read, and `field_access` can only redact. Public stays available,
            // but only by asking for it with `read.public: true`.
            $acl = ['read' => ['app_users' => [$createdBy]]] + $acl;
        } elseif ($createdBy !== null && is_array($acl['read']) && self::readGrantNamesNobody($acl['read'])) {
            // F4: a `read` map that is present but grants nobody -- empty lists only,
            // `public: false` -- is what validated() leaves of `read: {app_users: []}`.
            // It is owner-only through created_by, but the stored ACL should say so:
            // it gets the same owner read grant. `write` and `field_access` are kept.
            $acl['read'] = ['app_users' => [$createdBy]];
        }

        // ADR 0001 — server-assigned authorship. Whenever the policy names an author field and the
        // creator is an app user, Core fills it from the authoritative created_by and refuses a forged
        // value (FIELD_SERVER_ASSIGNED). This applies to an author-only policy, not just an inheriting
        // one, so a collection can pin authorship without parent derivation. (The record's AUTHORITATIVE
        // author is created_by, exposed by RecordResource; this keeps the denormalised data field honest.)
        $authorField = $policy->authorField();
        if ($authorField !== null && $createdBy !== null) {
            $sent = $input['data'][$authorField] ?? null;
            if ($sent !== null && CollectionAccessPolicy::canonicalParentId($sent) !== $createdBy) {
                throw ValidationException::withMessages([
                    "data.{$authorField}" => ["The {$authorField} field is assigned by the server and may not be set by the client (FIELD_SERVER_ASSIGNED)."],
                ]);
            }
            $input['data'][$authorField] = $createdBy;
        }

        $this->assertNoActiveHooks($app, $collection, [
            CloudHook::EVENT_BEFORE_SAVE,
            CloudHook::EVENT_AFTER_SAVE,
        ]);

        // Lifecycle Hooks (Core 1.5.0): run BEFORE hooks OUTSIDE the transaction — no lock is held
        // while an external HTTP hook is awaited. A hook may reject (fail-closed) or transform the
        // data; the transformed data is re-validated below before it is written.
        $hookCtx = $this->makeHookContext($principal);
        $input['data'] = $this->lifecycleBefore->run(
            $app, $collection, 'create', $input['data'], null, null, $hookCtx,
        );
        $this->schemaValidator->validateForCreate($input['data'], $collection, $nameableAppUserIds);

        $record = DB::transaction(function () use ($app, $collection, $input, $context, $acl, $createdBy, $principal, $nameableAppUserIds, $authorize, $hookCtx, $policy): Record {
            // Inside the transaction, before the insert. The quota used to be asked by
            // middleware and answered from a cached count, which left a window the width
            // of a request: eight concurrent creates each read a total that did not yet
            // include the other seven, and all eight were admitted. This re-asks under a
            // per-app lock, so the second caller waits and then counts the first
            // caller's row.
            $denial = $this->quotaService->guardRecordCreation($app);

            if ($denial !== null) {
                throw new QuotaExceededException(
                    $denial['metric'],
                    $denial['limit'],
                    $denial['current'],
                );
            }

            // A.6 / A2: lock the relation targets FOR SHARE (and, for an app user, their
            // collections) and re-check them on the locked rows: a target whose read
            // access was revoked since the first check (F6), or a target of a field with
            // a stored delete rule that was deleted since validation, is refused exactly
            // like a missing one. A revoke or delete that comes later waits for this write.
            // R4's nameable app users go with it, so that refusal answers as the guard's.
            // 5.7: for an app user the collection itself is locked too, and the caller's
            // create authorization runs again on it, before the relation checks.
            $this->relationLocks->lockForWrite(
                $app,
                $collection,
                $input['data'],
                $input['data'],
                null,
                $principal,
                $nameableAppUserIds,
                authorize: $authorize,
            );

            // ADR 0001 §3.5 — enforce membership on create for an inheriting collection INDEPENDENTLY
            // of the 1.1.1 relation-readability override (the override must never reopen F3 here). The
            // parent is FOR SHARE-locked by lockForWrite above, so this serialises with a concurrent
            // removal. An unreadable or missing parent → 422 (indistinguishable, F6); readable but
            // create_child not granted (a read-only member) → 403 PARENT_FORBIDDEN.
            if ($policy->hasParent() && $principal !== null && $principal->isAppUser()) {
                $parents = new ParentAccessCache;
                $parentId = CollectionAccessPolicy::canonicalParentId($input['data'][$policy->parentField()] ?? null);
                $parent = $parentId !== null ? $parents->get($app->id, (int) $policy->parentCollectionId(), $parentId) : null;
                if ($parent === null || ! $parent->canPrincipalRead($principal, $app)) {
                    throw ValidationException::withMessages([
                        "data.{$policy->parentField()}" => ["The {$policy->parentField()} relation references missing records."],
                    ]);
                }
                if (! app(RecordAccess::class)->canCreateChild($parent, $policy, $principal, $app)) {
                    abort(403, 'You are not allowed to create records under this parent (PARENT_FORBIDDEN).');
                }
            }

            $data = $this->hookExecutor->execute(
                $app, $collection, CloudHook::EVENT_BEFORE_SAVE, $input['data'], $context,
            );

            $record = $this->repository->create([
                'app_id' => $app->id,
                'collection_id' => $collection->id,
                'data' => $data,
                'acl' => $acl,
                'created_by' => $createdBy,
            ]);

            $this->hookExecutor->execute(
                $app, $collection, CloudHook::EVENT_AFTER_SAVE, $record->data ?? [], $context,
            );

            // Transactional outbox: commits atomically with the record write (REL 1.4.0 webhooks).
            $this->recordToOutbox(WebhookEventType::RecordCreated, $app, $record);

            // Lifecycle AFTER hooks (Core 1.5.0): enqueue durable deliveries inside the transaction so
            // a rolled-back write fires nothing; the worker sends only after commit.
            $this->lifecycleAfter->enqueue(
                $app, $collection, 'create', (string) $record->id, $record->data ?? [], $hookCtx,
            );

            return $record;
        }, self::WRITE_ATTEMPTS);

        $this->usageTracker->incrementRecordWriteCount($app);

        event(new RecordCreated($app, $record));

        return $record;
    }

    /**
     * Update a record's data, respecting readonly fields for the user.
     *
     * @param  array{data?: array<string, mixed>, acl?: array<string, mixed>}  $input
     * @param  array<int, int>  $nameableAppUserIds  see create()
     * @param  (Closure(Collection, Record|null): mixed)|null  $authorize  see create(); re-run
     *                                                                     on the record as locked FOR UPDATE
     */
    public function update(
        Record $record,
        array $input,
        ?User $user = null,
        ?App $app = null,
        ?Collection $collection = null,
        ?PrincipalDTO $principal = null,
        array $nameableAppUserIds = [],
        ?Closure $authorize = null,
    ): Record {
        // ADR 0001 §3.6 — on an inheriting collection an app user may NOT move a child to another
        // parent: the parent field is immutable (422 PARENT_IMMUTABLE). The same value is accepted.
        $updatePolicy = $collection?->accessPolicy();
        if ($updatePolicy !== null && $updatePolicy->hasParent() && $principal !== null && $principal->isAppUser()
            && is_array($input['data'] ?? null) && array_key_exists($updatePolicy->parentField(), $input['data'])) {
            $currentParent = CollectionAccessPolicy::canonicalParentId($record->data[$updatePolicy->parentField()] ?? null);
            $incomingParent = CollectionAccessPolicy::canonicalParentId($input['data'][$updatePolicy->parentField()] ?? null);
            if ($incomingParent !== $currentParent) {
                throw ValidationException::withMessages([
                    "data.{$updatePolicy->parentField()}" => ["The {$updatePolicy->parentField()} field cannot be changed (PARENT_IMMUTABLE)."],
                ]);
            }
        }

        // ADR 0001 — server-assigned authorship is immutable. An app user may not change the author
        // field on update (it stays pinned to created_by), exactly as a forged value is refused on
        // create (FIELD_SERVER_ASSIGNED). Keys/master bypass; the same value is accepted as a no-op.
        if ($updatePolicy !== null && $updatePolicy->authorField() !== null && $principal !== null && $principal->isAppUser()
            && is_array($input['data'] ?? null) && array_key_exists($updatePolicy->authorField(), $input['data'])) {
            $sentAuthor = CollectionAccessPolicy::canonicalParentId($input['data'][$updatePolicy->authorField()] ?? null);
            if ($sentAuthor !== $record->created_by) {
                throw ValidationException::withMessages([
                    "data.{$updatePolicy->authorField()}" => ["The {$updatePolicy->authorField()} field is assigned by the server and may not be changed (FIELD_SERVER_ASSIGNED)."],
                ]);
            }
        }

        $snapshot = fn (Record $record): array => [
            'id' => $record->id,
            'collection_id' => $record->collection_id,
            'data' => $record->data ?? [],
            'acl' => $record->acl,
            'created_at' => $record->created_at?->toISOString(),
            'updated_at' => $record->updated_at?->toISOString(),
        ];
        $previousRecordSnapshot = $snapshot($record);
        $updateData = [];
        $writtenData = [];
        $effectiveCollection = null;

        if (isset($input['data'])) {
            $effectiveCollection = $collection ?? $record->collection;

            if ($effectiveCollection) {
                $this->schemaValidator->validateForUpdate($input['data'], $effectiveCollection, $nameableAppUserIds);
            }

            $newData = $input['data'];

            // Enforce read-only fields: strip protected fields from the update
            $readonlyFields = [];

            if ($user && $app) {
                $readonlyFields = $record->getReadonlyFieldsForUser($user, $app);
            } elseif ($principal && $app) {
                $readonlyFields = $record->getReadonlyFieldsForPrincipal($principal, $app);
            }

            foreach ($readonlyFields as $field) {
                unset($newData[$field]);
            }

            // Merge with existing data, key by key. array_merge() renumbers integer keys,
            // and PHP turns a JSON key like "10" into one: `{"10": "a"}` updated with
            // `{"20": "b"}` was stored as `["a", "b"]`, and `{"name": "n", "7": "x"}` came
            // back with "7" renamed to "0". array_replace() treats every key alike, which
            // is what array_merge() already did for string keys.
            //
            // A.6: merged again inside the transaction, onto the row as locked there.
            $updateData['data'] = array_replace($record->data ?? [], $newData);
            $writtenData = $newData;
        }

        if (array_key_exists('acl', $input)) {
            // F4: an app user may not replace an ACL with one that reads as public by
            // omission. Refused rather than repaired as on create: the caller is changing
            // an ACL that exists, and quietly storing something other than what they sent
            // would hide the mistake. Key and dashboard writers are not principals here.
            if ($principal?->isAppUser() && self::aclReadsAsPublicByOmission($input['acl'])) {
                throw ValidationException::withMessages([
                    (empty($input['acl']) ? 'acl' : 'acl.read') => 'The ACL must include a read grant. Name the readers under read.app_users (the owner always keeps access), or set read.public to true to make the record public.',
                ]);
            }

            $acl = $input['acl'];

            // A `read` map that grants nobody (what `read: {}`, a map of unknown keys or
            // `read: {app_users: []}` validates to, or `public: false`) leaves the creator
            // reading only through created_by. Name the creator, as create does, so no
            // consumer of the stored ACL has to know that.
            if ($principal?->isAppUser() && $record->created_by !== null
                && is_array($acl['read'])
                && self::readGrantNamesNobody($acl['read'])) {
                $acl['read'] = ['app_users' => [$record->created_by]];
            }

            $updateData['acl'] = $acl;
        }

        // The record's own columns are authoritative for the guard tuple; the caller-supplied
        // $app / $collection are only a fallback for callers that already loaded them.
        $hookApp = $record->app ?? $app;
        $hookCollection = $record->collection ?? $collection;

        $saveEvents = [CloudHook::EVENT_BEFORE_SAVE, CloudHook::EVENT_AFTER_SAVE];

        if ($hookApp && $hookCollection) {
            $this->assertNoActiveHooks($hookApp, $hookCollection, $saveEvents);
        }

        // Lifecycle Hooks (Core 1.5.0): run BEFORE hooks OUTSIDE the transaction (no lock held during
        // the external call). A hook may reject (fail-closed) or transform the write payload; the
        // transformed data is re-validated here, and the record's version is captured so a concurrent
        // change between the hook's view and the commit is refused as stale inside the transaction.
        // Lifecycle before-update hooks run on EVERY update (gated identically to the after enqueue
        // below), not only data-changing ones — a before-hook gate/approval must not be bypassable by
        // an ACL-only update. When the update carries no data, the hooks see the stored data; a hook
        // that transforms it introduces a data write (and is re-validated before commit).
        $hookCtx = $this->makeHookContext($principal);
        $ranLifecycleBefore = false;
        $preHookVersion = $record->updated_at?->toISOString();
        if ($hookApp && $hookCollection && $this->lifecycleBefore->available()) {
            $proposed = $updateData['data'] ?? ($record->data ?? []);
            $transformed = $this->lifecycleBefore->run(
                $hookApp, $hookCollection, 'update', $proposed, (string) $record->id, $record->data ?? [], $hookCtx,
            );
            if ($transformed !== $proposed) {
                $effectiveCollection = $effectiveCollection ?? $collection ?? $record->collection;
                if ($effectiveCollection) {
                    $this->schemaValidator->validateForUpdate($transformed, $effectiveCollection, $nameableAppUserIds);
                }
                $updateData['data'] = $transformed;
                $writtenData = $transformed;
            }
            $ranLifecycleBefore = true;
        }

        $record = DB::transaction(function () use ($record, $input, $updateData, $writtenData, $effectiveCollection, $app, $principal, $nameableAppUserIds, $authorize, $hookApp, $hookCollection, $saveEvents, $snapshot, &$previousRecordSnapshot, $hookCtx, $ranLifecycleBefore, $preHookVersion): Record {
            // Re-checked inside the transaction, before the write, so a hook activated after the
            // pre-flight check neither persists a row nor leaves the caller's model mutated.
            if ($hookApp && $hookCollection) {
                $this->assertNoActiveHooks($hookApp, $hookCollection, $saveEvents);
            }

            // A.6 / A2: as on create, for the relation fields this update writes, and the
            // record itself FOR UPDATE at its place in the same id order -- whether or not
            // it carries relations, so an ACL change of a relation target holds its row
            // against the writers that check it. R4's nameable app users are worked out
            // again on the locked row, against the ACL the record will carry: the one
            // sent, or the stored one as locked. 5.7: the caller's update authorization
            // runs again on the locked record (and, for an app user, its locked
            // collection) before any of that, so a write grant or an `update` gate revoked
            // since the first check refuses the write as that check would have.
            $locked = $this->relationLocks->lockForWrite(
                $app ?? $hookApp,
                $effectiveCollection ?? $hookCollection,
                $writtenData,
                $input['data'] ?? [],
                $record,
                $principal,
                $nameableAppUserIds,
                array_intersect_key($input, ['acl' => true]),
                $authorize,
            );

            // The update starts from the row as committed, not from the copy loaded before
            // the transaction: a concurrent update of other keys (or of a ruled relation
            // that a delete has since relied on) is kept, not overwritten with stale data.
            if ($locked !== null) {
                // Lifecycle concurrency guard (Core 1.5.0): if a before-update hook evaluated this
                // write against a record that has since changed, the hook's decision/transform was
                // made on stale data. Fail-closed rather than apply it to a record it never saw.
                if ($ranLifecycleBefore && $preHookVersion !== $locked->updated_at?->toISOString()) {
                    throw new \App\Exceptions\LifecycleHooks\LifecycleStaleRecordException;
                }

                $record->setRawAttributes($locked->getAttributes(), true);
                $previousRecordSnapshot = $snapshot($record);

                if (array_key_exists('data', $updateData)) {
                    $updateData['data'] = array_replace($record->data ?? [], $writtenData);
                }
            }

            $updated = $this->repository->update($record, $updateData);

            // Transactional outbox: atomic with the update (REL 1.4.0 webhooks).
            if ($app) {
                $this->recordToOutbox(WebhookEventType::RecordUpdated, $app, $updated);
            }

            // Lifecycle AFTER hooks (Core 1.5.0): enqueue inside the transaction (atomic with commit).
            if ($hookApp && $hookCollection) {
                $this->lifecycleAfter->enqueue(
                    $hookApp, $hookCollection, 'update', (string) $updated->id, $updated->data ?? [], $hookCtx,
                );
            }

            return $updated;
        }, self::WRITE_ATTEMPTS);

        if ($app) {
            event(new RecordUpdated($app, $record, $previousRecordSnapshot));
        }

        return $record;
    }

    /**
     * Delete a record.
     *
     * $authorize is the caller's own delete authorization (5.7), as on create(): it runs
     * again inside the transaction, first thing, on the record locked FOR UPDATE and, for
     * an app-user $principal, the collection locked FOR SHARE.
     *
     * @param  (Closure(Collection, Record|null): mixed)|null  $authorize
     */
    public function delete(
        Record $record,
        ?AppContext $context = null,
        ?PrincipalDTO $principal = null,
        ?Closure $authorize = null,
    ): bool {
        $app = $record->app;
        $collection = $record->collection;

        if ($app && $collection) {
            $this->assertNoActiveHooks($app, $collection, [
                CloudHook::EVENT_BEFORE_DELETE,
                CloudHook::EVENT_AFTER_DELETE,
            ]);
        }

        // Lifecycle Hooks (Core 1.5.0): run BEFORE delete hooks OUTSIDE the transaction (no lock held
        // during the external call). A beforeDelete hook may reject the delete (fail-closed); there is
        // no payload to transform, so any returned data is ignored.
        $hookCtx = $this->makeHookContext($principal);
        if ($app && $collection && $this->lifecycleBefore->available()) {
            $this->lifecycleBefore->run(
                $app, $collection, 'delete', $record->data ?? [], (string) $record->id, $record->data ?? [], $hookCtx,
            );
        }

        $result = DB::transaction(function () use ($record, $app, $collection, $context, $principal, $authorize, $hookCtx): bool {
            // 5.7: the record is locked, and the caller may still delete it, before
            // anything else in this transaction reads.
            if ($authorize !== null && $collection) {
                $this->relationLocks->lockForDelete($record, $collection, $principal, $authorize);
            }

            // A2: a relation `on_delete` rule stored before 1.1.2 that targets this
            // collection is enforced as restrict: the record is locked and, while a live
            // record still references it through such a field, the delete is refused (409).
            if ($collection) {
                $this->legacyDeleteRules->guardRecordDelete($record, $collection);
            }

            if ($app && $collection) {
                $this->hookExecutor->execute(
                    $app, $collection, CloudHook::EVENT_BEFORE_DELETE, $record->data ?? [], $context,
                );
            }

            $result = $this->repository->delete($record);

            if ($result && $app && $collection) {
                $this->hookExecutor->execute(
                    $app, $collection, CloudHook::EVENT_AFTER_DELETE, $record->data ?? [], $context,
                );
            }

            // Transactional outbox: atomic with the (soft) delete (REL 1.4.0 webhooks).
            if ($result && $app) {
                $this->recordToOutbox(WebhookEventType::RecordDeleted, $app, $record);
            }

            // Lifecycle AFTER hooks (Core 1.5.0): enqueue inside the transaction (atomic with commit).
            if ($result && $app && $collection) {
                $this->lifecycleAfter->enqueue(
                    $app, $collection, 'delete', (string) $record->id, $record->data ?? [], $hookCtx,
                );
            }

            return $result;
        }, self::WRITE_ATTEMPTS);

        if ($result && $app) {
            event(new RecordDeleted($app, $record));
        }

        return $result;
    }

    /**
     * Whether Record::canPrincipalRead() would read this ACL as public: no ACL, an empty
     * one, no `read` key, or `read: null` (isset() is false for null). An empty `read`
     * map is not public -- it names nobody, and the creator still reads via created_by.
     *
     * Stored rows keep that meaning; this only decides what an app user may write.
     *
     * @param  array<string, mixed>|null  $acl
     */
    protected static function aclReadsAsPublicByOmission(?array $acl): bool
    {
        return empty($acl) || ! isset($acl['read']);
    }

    /**
     * Whether a present `read` map grants nobody: `public` is not strictly true and no
     * principal list (`app_users`, legacy `users`, `dashboard_users`, `roles`) is
     * non-empty. That is `{}`, `{app_users: []}`, `{public: false}` and any mix of them.
     * Every check reads `public` with `=== true` and an empty list names nobody, so
     * replacing such a map with an owner grant changes no read decision: the owner it
     * names already reads via created_by, and `read` stays present, so keys stay out.
     *
     * A non-empty list counts as a grant even where it admits no app user (`roles`,
     * `dashboard_users`, the fail-closed legacy `users`); those are stored as sent.
     *
     * @param  array<string, mixed>  $read
     */
    protected static function readGrantNamesNobody(array $read): bool
    {
        if (($read['public'] ?? null) === true) {
            return false;
        }

        foreach (['app_users', 'users', 'dashboard_users', 'roles'] as $list) {
            if (! empty($read[$list])) {
                return false;
            }
        }

        return true;
    }

    /**
     * ADR 0001 §2.4 — whether a client-sent `read` names any principal (a non-empty grant list)
     * or asks for public. Used to reject a client-chosen read ACL on an inheriting child under
     * `child_read_acl: reject`. A bare `{}` or an all-empty read names nobody and is accepted
     * (Core replaces it with the `{"parent": true}` marker).
     *
     * @param  array<string, mixed>  $read
     */
    protected static function readGrantNamesSomeone(array $read): bool
    {
        if (($read['public'] ?? null) === true) {
            return true;
        }

        foreach (['app_users', 'users', 'dashboard_users', 'roles'] as $list) {
            if (is_array($read[$list] ?? null) && $read[$list] !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cloud Code execution is disabled platform-wide, so an active hook of any of the
     * given event types cannot run. Fail the whole operation here — before any write,
     * event or usage increment — rather than after one, which left the caller with an
     * error for a mutation that had already happened and been billed.
     *
     * Callers run this once before the transaction and once inside it, before the write.
     * That narrows, but does not close, the window in which a hook is activated
     * concurrently: a hook committed between the in-transaction check and our COMMIT is
     * still missed under READ COMMITTED. Closing it entirely would require locking
     * `cloud_hooks`, which is not worth the cost — the outcome is a write that committed
     * marginally before the hook went live.
     *
     * @param  array<int, string>  $eventTypes
     *
     * @throws \App\Exceptions\CloudCode\CloudCodeDisabledException
     */
    protected function assertNoActiveHooks(App $app, Collection $collection, array $eventTypes): void
    {
        if ($this->hookExecutor->hasAnyHooks($app->id, $collection->id, $eventTypes)) {
            throw new CloudCodeDisabledException;
        }
    }

    /**
     * @param  array<int, string>  $includes
     */
    public function attachIncludedRelations(
        EloquentCollection $records,
        Collection $collection,
        array $includes,
        ?User $user,
        App $app,
        ?PrincipalDTO $principal = null,
    ): EloquentCollection {
        if ($records->isEmpty() || $includes === []) {
            return $records;
        }

        $resolved = $this->relationResolver->resolveForRecords(
            $collection,
            $records,
            $includes,
            $user,
            $app,
            $principal,
        );

        foreach ($records as $record) {
            $record->setAttribute('included_relations', $resolved[$record->id] ?? null);
        }

        return $records;
    }
}
