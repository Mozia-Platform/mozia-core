<?php

namespace App\Services\Functions\Broker;

use App\Enums\AppKeyType;
use App\Models\FunctionInvocation;
use App\Models\MoziaFunction;
use App\Support\PrincipalDTO;
use App\Support\Query\QueryDTO;
use App\Support\Query\RecordReadScope;
use App\Support\Security\AppKeyCapabilityRegistry;
use Closure;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordAuthorizationService;
use Modules\Records\app\Services\RecordService;

/**
 * The in-process function->Core broker (Core 1.6.0, contract §7 — M2 + execution identity).
 *
 * A sandboxed function reaches Core ONLY through this broker, over the stdio BrokerSession — never over
 * the network. Each op runs through the SAME RecordService + authorization the public API uses, so
 * tenant isolation, record ACLs, field ACLs and capability checks are preserved exactly.
 *
 * EXECUTION IDENTITY (never the master key, never ACL-bypass, never cross-app):
 *  - **caller-scoped** (default): the broker acts AS the invoking principal.
 *      • an app-user caller  -> an app-user principal: record ops are restricted to what THAT app user
 *        may read/write (collection app-user gate + per-record ACL). An app-user invocation therefore
 *        CANNOT implicitly elevate to a broad server-key identity.
 *      • a server/app-key or dashboard caller -> a NON-MASTER, app-scoped key principal narrowed to the
 *        caller's OWN effective record capabilities (a key's type-caps ∩ scopes; a dashboard user's
 *        record permissions). A caller that holds no record access (e.g. a key scoped to functions.invoke
 *        only) gets NO Core access — it cannot gain record access it does not already have.
 *      • a system trigger with no caller identity (lifecycle_hook / schedule) -> NO Core access.
 *  - **service-scoped** (explicit, admin-authorized): only when a manage-capable principal set
 *    `execution_identity=service` with a narrow `service_grants` (subset of records.read/write). The
 *    broker then acts as a NON-MASTER key narrowed to exactly those grants, regardless of caller. This
 *    is the ONLY way an app-user invocation can reach beyond the caller's own records, and it is an
 *    explicit owner decision.
 *
 * The identity is derived SERVER-SIDE from the function config + the invocation's recorded caller —
 * never from anything the tenant code provides. Writes carry the function's execution depth into any
 * lifecycle hooks they trigger (bounded by functions.max_depth).
 */
final class FunctionCoreBroker
{
    private const MAX_LIST_LIMIT = 100;

    public function __construct(
        private readonly RecordService $records,
        private readonly RecordAuthorizationService $authz,
        private readonly AppKeyCapabilityRegistry $capabilities,
    ) {}

    /**
     * Build the per-invocation broker closure, or null when the function has no effective Core access
     * (no grants, or a caller-scoped function invoked by a system trigger with no caller identity).
     *
     * @return (callable(string, array<string,mixed>): array{ok:bool,data?:mixed,error?:array<string,mixed>})|null
     */
    public function for(MoziaFunction $function, FunctionInvocation $invocation): ?callable
    {
        if (! $function->allow_net) {
            return null;
        }
        $app = App::find($function->app_id);
        if ($app === null) {
            return null;
        }

        $identity = $this->resolveIdentity($function, $invocation, $app);
        if ($identity === null) {
            return null; // no execution identity -> no Core access (fail-safe)
        }
        [$principal, $isAppUser] = $identity;
        $depth = (int) $invocation->depth;

        return function (string $op, array $args) use ($app, $principal, $isAppUser, $depth): array {
            try {
                return ['ok' => true, 'data' => $this->dispatch($app, $principal, $isAppUser, $depth, $op, $args)];
            } catch (FunctionBrokerException $e) {
                return ['ok' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]];
            } catch (\Throwable) {
                return ['ok' => false, 'error' => ['code' => 'BROKER_ERROR', 'message' => 'the Core operation failed']];
            }
        };
    }

    /**
     * Resolve the effective (principal, isAppUser) for this invocation, or null for no access.
     *
     * @return array{0: PrincipalDTO, 1: bool}|null
     */
    private function resolveIdentity(MoziaFunction $function, FunctionInvocation $invocation, App $app): ?array
    {
        if ($function->isServiceScoped()) {
            // Explicit, admin-authorized service identity: a non-master key narrowed to the granted caps.
            $scopes = $this->scopesFor($function->serviceGrants());

            return $scopes === [] ? null : [$this->keyPrincipal($app, $scopes), false];
        }

        // Caller-scoped: act as the recorded caller.
        $callerType = (string) $invocation->caller_type;
        $callerId = $invocation->caller_id;

        if ($callerType === 'app_user' && $callerId !== null && ctype_digit((string) $callerId)) {
            $principal = new PrincipalDTO(
                type: 'app_user',
                appId: (int) $app->id,
                appUserId: (int) $callerId,
            );

            return [$principal, true];
        }

        if ($callerType === 'key') {
            // Clamp to the caller key's ACTUAL effective record capabilities (never a fixed full grant,
            // never master/ACL-bypass). A key scoped to e.g. functions.invoke only gets NO record access.
            $caps = $this->keyRecordCaps($app, $callerId);

            return $caps === [] ? null : [$this->keyPrincipal($app, $this->scopesForRecordCaps($caps)), false];
        }

        if ($callerType === 'dashboard_user') {
            // Clamp to the dashboard user's actual record permissions in this app.
            $caps = $this->dashboardRecordCaps($app, $callerId);

            return $caps === [] ? null : [$this->keyPrincipal($app, $this->scopesForRecordCaps($caps)), false];
        }

        // A system trigger (lifecycle_hook / schedule / unknown) has no caller identity to scope to.
        return null;
    }

    /**
     * The record capabilities the caller KEY actually holds (its type caps ∩ its scopes), intersected
     * with the four record capabilities. Empty when the key is gone/revoked or holds no record access.
     *
     * @return array<int,string>
     */
    private function keyRecordCaps(App $app, mixed $callerId): array
    {
        if (! ctype_digit((string) $callerId)) {
            return [];
        }
        $key = AppKey::query()->whereKey((int) $callerId)->where('app_id', $app->id)->first();
        if ($key === null || ! $key->isActive()) {
            return [];
        }
        $effective = $this->capabilities->effectiveCapabilities($key->key_type, $key->scopes);

        return array_values(array_intersect(['records.read', 'records.create', 'records.update', 'records.delete'], $effective));
    }

    /**
     * The record capabilities the DASHBOARD user actually holds in this app.
     *
     * @return array<int,string>
     */
    private function dashboardRecordCaps(App $app, mixed $callerId): array
    {
        if (! ctype_digit((string) $callerId)) {
            return [];
        }
        $user = \App\Models\User::query()->whereKey((int) $callerId)->first();
        if ($user === null) {
            return [];
        }
        $caps = [];
        foreach (['records.read', 'records.create', 'records.update', 'records.delete'] as $cap) {
            if ($app->userHasPermission($user, $cap)) {
                $caps[] = $cap;
            }
        }

        return $caps;
    }

    /**
     * @param  array<string,mixed>  $args
     * @return mixed
     */
    private function dispatch(App $app, PrincipalDTO $principal, bool $isAppUser, int $depth, string $op, array $args)
    {
        $collection = $this->resolveCollection($app, $args);

        return match ($op) {
            'records.list' => $this->list($app, $principal, $isAppUser, $collection, $args),
            'records.get' => $this->get($app, $principal, $isAppUser, $collection, $args),
            'records.create' => $this->create($app, $principal, $isAppUser, $collection, $depth, $args),
            'records.update' => $this->update($app, $principal, $isAppUser, $collection, $depth, $args),
            'records.delete' => $this->delete($app, $principal, $isAppUser, $collection, $depth, $args),
            default => throw new FunctionBrokerException('UNKNOWN_OP', "unknown broker op: {$op}"),
        };
    }

    /** @param array<string,mixed> $args */
    private function list(App $app, PrincipalDTO $principal, bool $isAppUser, Collection $collection, array $args): array
    {
        if ($isAppUser) {
            if (! $this->authz->canList($principal, $app, $collection)) {
                throw new FunctionBrokerException('FORBIDDEN', 'not permitted to list this collection');
            }
        } else {
            $this->requireCap($principal, 'records.read');
        }

        $limit = max(1, min(self::MAX_LIST_LIMIT, (int) ($args['limit'] ?? 25)));
        $skip = max(0, (int) ($args['skip'] ?? 0));

        $dto = new QueryDTO(
            conditions: [],
            orders: [['field' => 'created_at', 'direction' => 'desc']],
            limit: $limit,
            skip: $skip,
            includeTotal: true,
        );

        $result = $this->records->query($collection, $dto, RecordReadScope::resolve(null, $app, $principal, $collection));
        $result = $this->records->filterByAcl($result, null, $app, $principal, $collection);

        $items = [];
        foreach ($result['items'] as $record) {
            $items[] = $this->view($record, $app, $principal);
        }

        return ['items' => $items, 'total' => $result['total'] ?? count($items), 'limit' => $limit, 'skip' => $skip];
    }

    /** @param array<string,mixed> $args */
    private function get(App $app, PrincipalDTO $principal, bool $isAppUser, Collection $collection, array $args): array
    {
        $record = $this->findRecord($app, $collection, $args);

        $allowed = $isAppUser
            ? $this->authz->canRead($principal, $app, $collection, $record)
            : ($this->hasCap($principal, 'records.read') && $this->authz->canKeyRead($principal, $app, $collection, $record));

        if (! $allowed) {
            throw new FunctionBrokerException('NOT_FOUND', 'record not found');
        }

        return $this->view($record, $app, $principal);
    }

    /** @param array<string,mixed> $args */
    private function create(App $app, PrincipalDTO $principal, bool $isAppUser, Collection $collection, int $depth, array $args): array
    {
        if ($isAppUser) {
            if (! $this->authz->canCreate($principal, $app, $collection)) {
                throw new FunctionBrokerException('FORBIDDEN', 'not permitted to create in this collection');
            }
        } else {
            $this->requireCap($principal, 'records.create');
        }
        $data = $this->dataArg($args);

        $record = $this->withHookDepth($depth, fn (): Record => $this->records->create(
            $app,
            $collection,
            ['data' => $data],
            principal: $principal,
            authorize: fn (Collection $locked): ?PrincipalDTO => $this->reauthorizeWrite($principal, $isAppUser, $app, $locked, null, 'records.create'),
        ));

        return $this->view($record, $app, $principal);
    }

    /** @param array<string,mixed> $args */
    private function update(App $app, PrincipalDTO $principal, bool $isAppUser, Collection $collection, int $depth, array $args): array
    {
        $record = $this->findRecord($app, $collection, $args);
        if ($isAppUser) {
            if (! $this->authz->canUpdate($principal, $app, $collection, $record)) {
                throw new FunctionBrokerException('NOT_FOUND', 'record not found');
            }
        } else {
            $this->requireCap($principal, 'records.update');
        }
        $data = $this->dataArg($args);

        $updated = $this->withHookDepth($depth, fn (): Record => $this->records->update(
            $record,
            ['data' => $data],
            app: $app,
            collection: $collection,
            principal: $principal,
            authorize: fn (Collection $locked, ?Record $current): ?PrincipalDTO => $this->reauthorizeWrite($principal, $isAppUser, $app, $locked, $current, 'records.update'),
        ));

        return $this->view($updated, $app, $principal);
    }

    /** @param array<string,mixed> $args */
    private function delete(App $app, PrincipalDTO $principal, bool $isAppUser, Collection $collection, int $depth, array $args): array
    {
        $record = $this->findRecord($app, $collection, $args);
        if ($isAppUser) {
            if (! $this->authz->canDelete($principal, $app, $collection, $record)) {
                throw new FunctionBrokerException('NOT_FOUND', 'record not found');
            }
        } else {
            $this->requireCap($principal, 'records.delete');
        }
        $id = (int) $record->id;

        $this->withHookDepth($depth, fn () => $this->records->delete(
            $record,
            principal: $principal,
            authorize: fn (Collection $locked, ?Record $current): ?PrincipalDTO => $this->reauthorizeWrite($principal, $isAppUser, $app, $locked, $current, 'records.delete'),
        ));

        return ['id' => $id, 'deleted' => true];
    }

    // ---- principals ----

    /**
     * A non-persisted secret key principal scoped to the app and narrowed to exactly these capabilities.
     * Secret (not public) so it reaches the app's collections as a server credential; NON-master so
     * record/field ACLs still apply.
     *
     * @param  array<int,string>  $scopes
     */
    private function keyPrincipal(App $app, array $scopes): PrincipalDTO
    {
        $appKey = new AppKey;
        $appKey->app_id = $app->id;
        $appKey->key_type = AppKeyType::Write;
        $appKey->scopes = $scopes;
        $appKey->is_revoked = false;
        $appKey->expires_at = null;

        return new PrincipalDTO(type: 'key', appId: (int) $app->id, appKey: $appKey, scopes: $scopes, isMasterKey: false);
    }

    /**
     * Map the GRANULAR record capabilities a caller holds (records.read/create/update/delete) to the
     * synthetic key's scope set, adding collections.read when the caller can read.
     *
     * @param  array<int,string>  $recordCaps
     * @return array<int,string>
     */
    private function scopesForRecordCaps(array $recordCaps): array
    {
        $scopes = $recordCaps;
        if (in_array('records.read', $recordCaps, true)) {
            $scopes[] = 'collections.read';
        }

        return array_values(array_unique($scopes));
    }

    /** @param array<int,string> $caps @return array<int,string> */
    private function scopesFor(array $caps): array
    {
        $scopes = [];
        if (in_array('records.read', $caps, true)) {
            $scopes[] = 'records.read';
            $scopes[] = 'collections.read';
        }
        if (in_array('records.write', $caps, true)) {
            $scopes[] = 'records.create';
            $scopes[] = 'records.update';
            $scopes[] = 'records.delete';
        }

        return array_values(array_unique($scopes));
    }

    private function hasCap(PrincipalDTO $principal, string $cap): bool
    {
        return $principal->appKey !== null && $this->capabilities->allowsCapability($principal->appKey, $cap);
    }

    private function requireCap(PrincipalDTO $principal, string $cap): void
    {
        if (! $this->hasCap($principal, $cap)) {
            throw new FunctionBrokerException('FORBIDDEN', "this function may not perform {$cap}");
        }
    }

    /** Re-check authorization on the locked collection/record inside the write transaction. */
    private function reauthorizeWrite(PrincipalDTO $principal, bool $isAppUser, App $app, Collection $locked, ?Record $current, string $cap): PrincipalDTO
    {
        if ($locked->app_id !== $app->id) {
            throw new FunctionBrokerException('NOT_FOUND', 'collection not found');
        }
        if ($isAppUser) {
            $ok = match ($cap) {
                'records.create' => $this->authz->canCreate($principal, $app, $locked),
                'records.update' => $current !== null && $this->authz->canUpdate($principal, $app, $locked, $current),
                'records.delete' => $current !== null && $this->authz->canDelete($principal, $app, $locked, $current),
                default => false,
            };
            if (! $ok) {
                throw new FunctionBrokerException('FORBIDDEN', 'not permitted');
            }
        } else {
            $this->requireCap($principal, $cap);
        }

        return $principal;
    }

    // ---- helpers ----

    /** @param array<string,mixed> $args */
    private function resolveCollection(App $app, array $args): Collection
    {
        $name = $args['collection'] ?? null;
        if (! is_string($name) || $name === '') {
            throw new FunctionBrokerException('BAD_REQUEST', 'a collection name is required');
        }
        $collection = Collection::query()->where('app_id', $app->id)->where('name', $name)->first();
        if ($collection === null) {
            throw new FunctionBrokerException('COLLECTION_NOT_FOUND', "collection not found: {$name}");
        }

        return $collection;
    }

    /** @param array<string,mixed> $args */
    private function findRecord(App $app, Collection $collection, array $args): Record
    {
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            throw new FunctionBrokerException('BAD_REQUEST', 'a record id is required');
        }
        $record = Record::query()
            ->where('id', $id)
            ->where('collection_id', $collection->id)
            ->where('app_id', $app->id)
            ->first();
        if ($record === null) {
            throw new FunctionBrokerException('NOT_FOUND', 'record not found');
        }

        return $record;
    }

    /** @param array<string,mixed> $args @return array<string,mixed> */
    private function dataArg(array $args): array
    {
        $data = $args['data'] ?? null;
        if (! is_array($data)) {
            throw new FunctionBrokerException('BAD_REQUEST', 'data must be an object');
        }

        return $data;
    }

    private function view(Record $record, App $app, PrincipalDTO $principal): array
    {
        return [
            'id' => (int) $record->id,
            'data' => $record->getFilteredDataForPrincipal($principal, $app),
            'created_at' => optional($record->created_at)->toAtomString(),
            'updated_at' => optional($record->updated_at)->toAtomString(),
        ];
    }

    /** Seed the function's execution depth into hooks that this write triggers, then restore. */
    private function withHookDepth(int $depth, Closure $fn): mixed
    {
        $previous = $this->records->hookDepthOverride;
        $this->records->hookDepthOverride = $depth;
        try {
            return $fn();
        } finally {
            $this->records->hookDepthOverride = $previous;
        }
    }
}
