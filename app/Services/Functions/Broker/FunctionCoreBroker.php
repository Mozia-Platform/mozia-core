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
 * The in-process function->Core broker (Core 1.6.0, contract §7 — M2).
 *
 * A sandboxed function reaches Core ONLY through this broker, over the stdio BrokerSession — never over
 * the network (the sandbox keeps default-deny net / network=none). For one invocation it builds a
 * short-lived, explicitly-scoped principal and performs record operations through the SAME RecordService
 * and authorization the public API uses, so tenant isolation, record ACLs, field ACLs and capability
 * checks are preserved exactly.
 *
 * The principal is a NON-MASTER, non-persisted secret key scoped to the function's app and narrowed to
 * the token's capabilities (records.read / records.write) — never the master key, never cross-app, never
 * management. Writes carry the function's execution depth into any lifecycle hooks they trigger, so a
 * function -> write -> hook -> function loop is bounded by functions.max_depth.
 *
 * Deliberately bounded in 1.6.0 BETA: list is newest-first with limit/skip (no arbitrary field filter,
 * which would need the hidden-field-query guard); get/create/update/delete address records by id and
 * collections by name within the owning app.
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
     * Build the per-invocation broker closure handed to the BrokerSession, or return null when the
     * function has no granted capabilities (the session then answers every call with access-disabled).
     *
     * @param  array<int,string>  $tokenCaps  e.g. ['records.read','records.write']
     * @return (callable(string, array<string,mixed>): array{ok:bool,data?:mixed,error?:array<string,mixed>})|null
     */
    public function for(MoziaFunction $function, FunctionInvocation $invocation, array $tokenCaps): ?callable
    {
        $scopes = $this->scopesFor($tokenCaps);
        if ($scopes === []) {
            return null;
        }

        $app = App::find($function->app_id);
        if ($app === null) {
            return null;
        }

        $principal = $this->principalFor($app, $scopes);
        $depth = (int) $invocation->depth;

        return function (string $op, array $args) use ($app, $principal, $depth): array {
            try {
                return ['ok' => true, 'data' => $this->dispatch($app, $principal, $depth, $op, $args)];
            } catch (FunctionBrokerException $e) {
                return ['ok' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]];
            } catch (\Throwable) {
                return ['ok' => false, 'error' => ['code' => 'BROKER_ERROR', 'message' => 'the Core operation failed']];
            }
        };
    }

    /**
     * @param  array<string,mixed>  $args
     * @return mixed
     */
    private function dispatch(App $app, PrincipalDTO $principal, int $depth, string $op, array $args)
    {
        $collection = $this->resolveCollection($app, $args);

        return match ($op) {
            'records.list' => $this->list($app, $principal, $collection, $args),
            'records.get' => $this->get($app, $principal, $collection, $args),
            'records.create' => $this->create($app, $principal, $collection, $depth, $args),
            'records.update' => $this->update($app, $principal, $collection, $depth, $args),
            'records.delete' => $this->delete($app, $principal, $collection, $depth, $args),
            default => throw new FunctionBrokerException('UNKNOWN_OP', "unknown broker op: {$op}"),
        };
    }

    /** @param array<string,mixed> $args */
    private function list(App $app, PrincipalDTO $principal, Collection $collection, array $args): array
    {
        $this->requireCap($principal, 'records.read');

        $limit = max(1, min(self::MAX_LIST_LIMIT, (int) ($args['limit'] ?? 25)));
        $skip = max(0, (int) ($args['skip'] ?? 0));

        $dto = new QueryDTO(
            conditions: [],
            orders: [['field' => 'created_at', 'direction' => 'desc']],
            limit: $limit,
            skip: $skip,
            includeTotal: true,
        );

        $result = $this->records->query($collection, $dto, RecordReadScope::resolve(null, $app, $principal));
        $result = $this->records->filterByAcl($result, null, $app, $principal);

        $items = [];
        foreach ($result['items'] as $record) {
            $items[] = $this->view($record, $app, $principal);
        }

        return ['items' => $items, 'total' => $result['total'] ?? count($items), 'limit' => $limit, 'skip' => $skip];
    }

    /** @param array<string,mixed> $args */
    private function get(App $app, PrincipalDTO $principal, Collection $collection, array $args): array
    {
        $this->requireCap($principal, 'records.read');
        $record = $this->findRecord($app, $collection, $args);

        // Key read ACL: a non-master key sees only records carrying no `read` grant (same as the API).
        if (! $this->authz->canKeyRead($principal, $app, $collection, $record)) {
            throw new FunctionBrokerException('NOT_FOUND', 'record not found');
        }

        return $this->view($record, $app, $principal);
    }

    /** @param array<string,mixed> $args */
    private function create(App $app, PrincipalDTO $principal, Collection $collection, int $depth, array $args): array
    {
        $this->requireCap($principal, 'records.create');
        $data = $this->dataArg($args);

        $record = $this->withHookDepth($depth, fn (): Record => $this->records->create(
            $app,
            $collection,
            ['data' => $data],
            principal: $principal,
            authorize: fn (Collection $locked): ?PrincipalDTO => $this->reauthorize($principal, $app, $locked, 'records.create'),
        ));

        return $this->view($record, $app, $principal);
    }

    /** @param array<string,mixed> $args */
    private function update(App $app, PrincipalDTO $principal, Collection $collection, int $depth, array $args): array
    {
        $this->requireCap($principal, 'records.update');
        $record = $this->findRecord($app, $collection, $args);
        $data = $this->dataArg($args);

        $updated = $this->withHookDepth($depth, fn (): Record => $this->records->update(
            $record,
            ['data' => $data],
            app: $app,
            collection: $collection,
            principal: $principal,
            authorize: fn (Collection $locked, ?Record $current): ?PrincipalDTO => $this->reauthorize($principal, $app, $locked, 'records.update'),
        ));

        return $this->view($updated, $app, $principal);
    }

    /** @param array<string,mixed> $args */
    private function delete(App $app, PrincipalDTO $principal, Collection $collection, int $depth, array $args): array
    {
        $this->requireCap($principal, 'records.delete');
        $record = $this->findRecord($app, $collection, $args);
        $id = (int) $record->id;

        $this->withHookDepth($depth, fn () => $this->records->delete(
            $record,
            principal: $principal,
            authorize: fn (Collection $locked, ?Record $current): ?PrincipalDTO => $this->reauthorize($principal, $app, $locked, 'records.delete'),
        ));

        return ['id' => $id, 'deleted' => true];
    }

    // ---- principal + authorization ----

    /**
     * A non-persisted secret key principal scoped to the app and narrowed to exactly these capabilities.
     * Secret (not public) so it reaches the app's collections as a server credential; non-master so
     * record/field ACLs still apply.
     *
     * @param  array<int,string>  $scopes
     */
    private function principalFor(App $app, array $scopes): PrincipalDTO
    {
        $appKey = new AppKey;
        $appKey->app_id = $app->id;
        $appKey->key_type = AppKeyType::Write; // secret, non-master; narrowed by scopes below
        $appKey->scopes = $scopes;
        $appKey->is_revoked = false;
        $appKey->expires_at = null;

        return new PrincipalDTO(
            type: 'key',
            appId: (int) $app->id,
            appKey: $appKey,
            scopes: $scopes,
            isMasterKey: false,
        );
    }

    /** @param array<int,string> $tokenCaps @return array<int,string> */
    private function scopesFor(array $tokenCaps): array
    {
        $scopes = [];
        if (in_array('records.read', $tokenCaps, true)) {
            $scopes[] = 'records.read';
            $scopes[] = 'collections.read';
        }
        if (in_array('records.write', $tokenCaps, true)) {
            $scopes[] = 'records.create';
            $scopes[] = 'records.update';
            $scopes[] = 'records.delete';
        }

        return array_values(array_unique($scopes));
    }

    private function requireCap(PrincipalDTO $principal, string $cap): void
    {
        if ($principal->appKey === null || ! $this->capabilities->allowsCapability($principal->appKey, $cap)) {
            throw new FunctionBrokerException('FORBIDDEN', "this function may not perform {$cap}");
        }
    }

    /** Re-check the capability + tenancy on the locked collection, inside the write transaction. */
    private function reauthorize(PrincipalDTO $principal, App $app, Collection $locked, string $cap): PrincipalDTO
    {
        if ($locked->app_id !== $app->id) {
            throw new FunctionBrokerException('NOT_FOUND', 'collection not found');
        }
        $this->requireCap($principal, $cap);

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
