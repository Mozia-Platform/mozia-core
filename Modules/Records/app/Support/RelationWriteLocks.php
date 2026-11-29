<?php

namespace Modules\Records\app\Support;

use App\Support\PrincipalDTO;
use App\Support\Schema\LegacyRelationDeleteRules;
use Closure;
use Illuminate\Validation\ValidationException;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordAuthorizationService;

/**
 * The relation checks a record write depends on, held until the write commits (A.6, 1.1.2).
 *
 * Two checks read rows other than the one being written, and both used to run before the
 * write's transaction, unlocked:
 * - F6 (RelationAccessGuard): for an app user, every relation target must be readable --
 *   the target collection's app-user `read` gate and the target record's ACL. A revoke
 *   that committed between the check and the write still let the write attach the target.
 * - A2 (LegacyRelationDeleteRules): a target named through a field with a stored delete
 *   rule must still be live, or a delete that already looked for references is bypassed.
 *
 * Inside the transaction, before the insert or update, this locks the rows those checks
 * read and runs them again on the locked rows:
 * - the targets, FOR SHARE: a record ACL change or a delete of a target (UPDATE or
 *   FOR UPDATE on that row) and this write now wait for one another;
 * - for F6 only, the target collections, FOR SHARE: a change of their app-user
 *   permissions (UPDATE on the collection row) and this write wait for one another;
 * - on update, the record being written, FOR UPDATE -- always, so its own ACL and data
 *   are read as committed and the update merges onto them, not onto the copy the request
 *   loaded before the transaction.
 * Whichever commits first, the other sees its result: the write after a revoke finds the
 * target unreadable and is refused exactly as a missing target is (F6); a revoke after
 * the write waits for it, so the relation exists before the revoke completes, which a
 * serial execution also allows. Locking reads see the latest committed row on every
 * supported engine (PostgreSQL READ COMMITTED; InnoDB locking reads are current reads
 * under REPEATABLE READ too), so the re-check never runs on a stale snapshot.
 *
 * Relations to `app_users` lock nothing: an app user has no readability. For an app-user
 * caller R4 (RelationAccessGuard::nameableAppUserIds()) decides which app users they may
 * name; on update that list is worked out again from the locked row, and every refusal
 * here passes it to the validator, so an answer never depends on whether an app user
 * exists.
 *
 * Lock order. Every transaction that holds more than one of these row locks takes them
 * in one order, so none waits for a lock held by a transaction that waits for it:
 * 1. records, ascending id: targets FOR SHARE and, on update, the written record
 *    FOR UPDATE at its own place in that order (two updates pointing records at each
 *    other take the same order);
 * 2. collections, ascending id: target collections and, for an app user whose own
 *    authorization is re-checked (5.7, below), the written collection, FOR SHARE.
 * Record deletes lock one record (then, for an app user, its collection); collection
 * deletes lock the collection's records in ascending id and only then delete the
 * collection row; collection and record permission/ACL updates lock one row. A deadlock
 * still reported by the engine (InnoDB gap locks, DDL in a collection delete or a schema
 * rollback) is retried by the caller's transaction.
 *
 * Laravel compiles the locks per driver: `for share` / `for update` on PostgreSQL,
 * `lock in share mode` / `for update` on MySQL and MariaDB; SQLite has no row locks and
 * compiles them to nothing.
 *
 * The writer's own authorization (5.7). The controller decides whether the caller may
 * write at all -- for an app user the written collection's `create`/`update`/`delete`
 * gate and, on update and delete, the record's `write` ACL; for a dashboard member the
 * record policy, which reads the same ACL -- before the transaction, on rows it read
 * unlocked. A revoke that committed in between (the creator rewriting the ACL, the owner
 * closing the gate) still let the write commit. When the caller passes that decision as
 * $authorize, it runs again here, on the locked rows, before any relation check, and
 * refuses exactly as it did the first time: the written record is the row locked
 * FOR UPDATE above, and, for an app user, the written collection is locked FOR SHARE with
 * the target collections, in the same ascending statement. A delete takes the same two
 * locks (lockForDelete()). Record ACL rewrites go through the update path and so hold the
 * record FOR UPDATE; collection permission updates lock their row FOR UPDATE
 * (CollectionService::update()). Whichever commits first, the other sees its result.
 */
class RelationWriteLocks
{
    public function __construct(
        protected LegacyRelationDeleteRules $legacyDeleteRules,
        protected RelationAccessGuard $relationGuard,
        protected RecordAuthorizationService $recordAuthorization,
    ) {}

    /**
     * Lock what the write's relation checks read, re-run them, and refuse the write as a
     * missing target if a target became unreadable (F6) or a ruled target is gone (A2).
     * Call inside the write's transaction, before the insert or update.
     *
     * @param  array<string, mixed>  $written  the fields this write stores (on update,
     *                                         after read-only fields are stripped)
     * @param  array<string, mixed>  $requested  the request's data, as validated
     * @param  array<int, int>  $nameableAppUserIds  R4: the app users the caller may name,
     *                                               from RelationAccessGuard::nameableAppUserIds();
     *                                               empty when R4 does not apply
     * @param  array{acl?: array<string, mixed>|null}  $sentAcl  on update, `['acl' => …]` when
     *                                                           the request replaces the ACL,
     *                                                           `[]` when the stored one stays
     * @param  (Closure(Collection, Record|null): mixed)|null  $authorize  the caller's own
     *                                                                     write authorization, re-run on the locked collection
     *                                                                     and record (null on create); it throws as it did
     *                                                                     before the transaction
     * @return Record|null the record being written, as locked; null on create, or
     *                     when it no longer exists
     *
     * @throws ValidationException
     */
    public function lockForWrite(
        ?App $app,
        ?Collection $collection,
        array $written,
        array $requested,
        ?Record $writing,
        ?PrincipalDTO $principal,
        array $nameableAppUserIds = [],
        array $sentAcl = [],
        ?Closure $authorize = null,
    ): ?Record {
        $readable = $app !== null && $this->relationGuard->appliesTo($principal);
        $plan = $collection !== null ? $this->plan($collection, $written, $readable) : ['ruled' => [], 'readable' => []];
        $gated = $authorize !== null && $collection !== null && self::gatedByCollection($principal);

        [$live, $self] = $this->lockRecords($collection, $plan, $writing);

        $collectionIds = array_column($plan['readable'], 'collection_id');

        if ($gated) {
            $collectionIds[] = (int) $collection->id;
        }

        $collections = $collectionIds !== [] ? $this->lockCollections($collection, $collectionIds) : [];

        if ($authorize !== null && $collection !== null) {
            $this->reauthorize($authorize, $gated ? ($collections[(int) $collection->id] ?? null) : $collection, $self ?? $writing);
        }

        $vanished = $this->vanished($plan['ruled'], $live);
        $unreadable = [];

        if ($readable) {
            [$unreadable, $gone] = $this->unreadable($app, $principal, $plan['readable'], $live, $collections);
            $vanished += $gone;
        }

        if ($readable && $nameableAppUserIds !== []) {
            [$nameableAppUserIds, $unnamed] = $this->unnamedAppUsers($app, $collection, $principal, $requested, $self, $nameableAppUserIds, $sentAcl);
            $unreadable += $unnamed;
        }

        if ($vanished !== [] || $unreadable !== []) {
            $this->relationGuard->refuseAsMissing($requested, $collection, $unreadable, $vanished, $writing !== null, $nameableAppUserIds);
        }

        return $self;
    }

    /**
     * The delete's half of lockForWrite(): lock the record FOR UPDATE and, for an app
     * user, its collection FOR SHARE (records first, then collections, as every writer
     * does), and re-run the caller's delete authorization on the locked rows. Call inside
     * the delete's transaction, before anything else reads: A2's reference check then
     * runs behind the lock as well.
     *
     * A record already gone keeps the old behaviour: the decision is re-run on the copy
     * the request loaded, against the locked collection.
     *
     * @param  Closure(Collection, Record|null): mixed  $authorize
     */
    public function lockForDelete(Record $record, Collection $collection, ?PrincipalDTO $principal, Closure $authorize): void
    {
        $locked = Record::query()
            ->where('collection_id', $record->collection_id)
            ->whereKey($record->getKey())
            ->lockForUpdate()
            ->first();

        $gated = self::gatedByCollection($principal);
        $own = $gated
            ? ($this->lockCollections($collection, [(int) $collection->id])[(int) $collection->id] ?? null)
            : $collection;

        $this->reauthorize($authorize, $own, $locked ?? $record);
    }

    /**
     * Whether the caller's write decision reads the written collection's row: an app
     * user's, through its app-user gate. Dashboard members and keys are decided by their
     * role and the record, or by the key's capabilities, so their collection is not locked.
     */
    protected static function gatedByCollection(?PrincipalDTO $principal): bool
    {
        return $principal !== null && $principal->isAppUser();
    }

    /**
     * Run the caller's write authorization on the locked rows. A written collection that
     * is gone (deleted since the request resolved it) is refused as RecordWriteAuthorizer
     * refuses an app user: 404, nothing written.
     *
     * @param  Closure(Collection, Record|null): mixed  $authorize
     */
    protected function reauthorize(Closure $authorize, ?Collection $collection, ?Record $record): void
    {
        if ($collection === null) {
            abort(404);
        }

        $authorize($collection, $record);
    }

    /**
     * R4 on the locked row: the app users the caller may name, and the `app_users` ids of
     * $requested outside that list, by field.
     *
     * On update the list depends on the row being written -- its ACL when the request
     * keeps it, the ids already stored on it, and whether the caller may read it -- and
     * the request computed it from the copy it loaded before the transaction. The write
     * merges onto the locked row, so the list is computed again from that row: an app
     * user a concurrent update took off the ACL or off the record is no longer nameable,
     * and is refused exactly like a missing app user (RelationAccessGuard::guardUpdate()
     * answers the same request that way once the change has committed). On create the
     * list reads no row (the caller and the ACL sent), so the request's list stands.
     *
     * The ids checked are those of $requested, the payload the validator answers for, so
     * every `app_users` id it sees is either nameable (not looked up) or swapped for an
     * id that cannot exist: the answer never depends on whether an app user exists.
     *
     * @param  array<string, mixed>  $requested
     * @param  array<int, int>  $nameable
     * @param  array{acl?: array<string, mixed>|null}  $sentAcl
     * @return array{0: array<int, int>, 1: array<string, array{target: string, ids: array<int, int>}>}
     */
    protected function unnamedAppUsers(App $app, Collection $collection, PrincipalDTO $principal, array $requested, ?Record $self, array $nameable, array $sentAcl): array
    {
        $named = $this->relationGuard->appUserRelationIds($requested, $collection);

        if ($named === []) {
            return [$nameable, []];
        }

        if ($self !== null) {
            $nameable = $this->relationGuard->nameableAppUserIds(
                $app,
                $collection,
                $principal,
                array_key_exists('acl', $sentAcl) ? $sentAcl['acl'] : $self->acl,
                $self,
            );
        }

        $unnamed = [];

        foreach ($named as $name => $ids) {
            $outside = array_values(array_diff($ids, $nameable));

            if ($outside !== []) {
                $unnamed[$name] = ['target' => 'app_users', 'ids' => $outside];
            }
        }

        return [$nameable, $unnamed];
    }

    /**
     * The relation fields of $written to check, with their target collection and ids,
     * read the way RecordSchemaValidator reads them (`mode`, numeric ids > 0).
     *
     * `ruled`: fields with a stored delete rule (A2), named as LegacyRelationDeleteRules
     * names them. `readable`: for F6, every relation field, named as RelationAccessGuard
     * and the validator name them. Relations to app_users are neither.
     *
     * @param  array<string, mixed>  $written
     * @return array{
     *     ruled: array<string, array{target: string, collection_id: int, ids: array<int, int>}>,
     *     readable: array<string, array{target: string, collection_id: int, ids: array<int, int>}>,
     * }
     */
    protected function plan(Collection $collection, array $written, bool $readable): array
    {
        $plan = ['ruled' => [], 'readable' => []];
        $resolved = [];
        $resolve = function (string $name) use ($collection, &$resolved): ?int {
            if (! array_key_exists($name, $resolved)) {
                $id = Collection::query()
                    ->where('app_id', $collection->app_id)
                    ->where('name', $name)
                    ->value('id');
                $resolved[$name] = $id === null ? null : (int) $id;
            }

            return $resolved[$name];
        };

        foreach ($this->legacyDeleteRules->ruleFields($collection) as $name => $field) {
            if (! array_key_exists($name, $written) || $field['target'] === 'app_users') {
                continue;
            }

            $ids = self::writtenIds($written[$name], $field['mode']);
            $targetId = $ids === [] ? null : $resolve($field['target']);

            // A target collection that does not exist was already refused by validation.
            if ($targetId !== null) {
                $plan['ruled'][$name] = ['target' => $field['target'], 'collection_id' => $targetId, 'ids' => $ids];
            }
        }

        if (! $readable) {
            return $plan;
        }

        foreach ($collection->schema['fields'] ?? [] as $field) {
            if (! is_array($field) || ($field['type'] ?? null) !== 'relation' || ! isset($field['name'])) {
                continue;
            }

            $name = (string) $field['name'];
            $target = $field['target_collection'] ?? null;

            if (! array_key_exists($name, $written) || ! is_string($target) || $target === '' || $target === 'app_users') {
                continue;
            }

            $ids = self::writtenIds($written[$name], is_string($field['mode'] ?? null) ? $field['mode'] : 'one');
            $targetId = $ids === [] ? null : $resolve($target);

            if ($targetId !== null) {
                $plan['readable'][$name] = ['target' => $target, 'collection_id' => $targetId, 'ids' => $ids];
            }
        }

        return $plan;
    }

    /**
     * Lock the targets FOR SHARE and the written record FOR UPDATE, in ascending id.
     *
     * @param  array{ruled: array<string, array{collection_id: int, ids: array<int, int>}>, readable: array<string, array{collection_id: int, ids: array<int, int>}>}  $plan
     * @return array{0: array<int, Record>, 1: Record|null} the live targets (and the
     *                                                      written record) by id, and the written record
     */
    protected function lockRecords(?Collection $collection, array $plan, ?Record $writing): array
    {
        $specs = [...array_values($plan['ruled']), ...array_values($plan['readable'])];
        $ids = $specs === [] ? [] : array_values(array_unique(array_merge(...array_column($specs, 'ids'))));
        sort($ids);
        $collectionIds = array_values(array_unique(array_column($specs, 'collection_id')));

        $share = fn (array $some): array => $some === [] ? [] : Record::query()
            ->where('app_id', $collection->app_id)
            ->whereIn('collection_id', $collectionIds)
            ->whereIn('id', $some)
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->keyBy(fn (Record $record): int => (int) $record->id)
            ->all();

        if ($writing === null) {
            return [$share($ids), null];
        }

        $writingId = (int) $writing->getKey();
        $live = $share(array_values(array_filter($ids, fn (int $id): bool => $id < $writingId)));

        $self = Record::query()
            ->where('collection_id', $writing->collection_id)
            ->whereKey($writingId)
            ->lockForUpdate()
            ->first();

        $live += $share(array_values(array_filter($ids, fn (int $id): bool => $id > $writingId)));

        if ($self !== null) {
            $live[$writingId] = $self;
        }

        return [$live, $self];
    }

    /**
     * Lock collections FOR SHARE, in ascending id, after every record lock: the target
     * collections and, when the caller's authorization is re-run for an app user, the
     * written collection -- in one statement.
     *
     * @param  array<int, int>  $ids
     * @return array<int, Collection>
     */
    protected function lockCollections(Collection $collection, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);

        return Collection::query()
            ->where('app_id', $collection->app_id)
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->keyBy(fn (Collection $target): int => (int) $target->id)
            ->all();
    }

    /**
     * A2: ruled fields naming a target that is no longer live in its collection.
     *
     * @param  array<string, array{target: string, collection_id: int, ids: array<int, int>}>  $ruled
     * @param  array<int, Record>  $live
     * @return array<string, string> field => target collection name
     */
    protected function vanished(array $ruled, array $live): array
    {
        $vanished = [];

        foreach ($ruled as $name => $field) {
            foreach ($field['ids'] as $id) {
                if (! isset($live[$id]) || (int) $live[$id]->collection_id !== $field['collection_id']) {
                    $vanished[$name] = $field['target'];

                    break;
                }
            }
        }

        return $vanished;
    }

    /**
     * F6 on the locked rows: the live targets this app user may not read, by field.
     *
     * A target that is no longer live is left alone, as the first check leaves a missing
     * one: without a delete rule a relation never kept its target alive. A target
     * collection that is gone or was renamed since its id was looked up fails closed.
     *
     * @param  array<string, array{target: string, collection_id: int, ids: array<int, int>}>  $readable
     * @param  array<int, Record>  $live
     * @param  array<int, Collection>  $collections
     * @return array{0: array<string, array{target: string, ids: array<int, int>}>, 1: array<string, string>}
     */
    protected function unreadable(App $app, PrincipalDTO $principal, array $readable, array $live, array $collections): array
    {
        $unreadable = [];
        $gone = [];

        foreach ($readable as $name => $field) {
            $target = $collections[$field['collection_id']] ?? null;

            if ($target === null || $target->name !== $field['target']) {
                $gone[$name] = $field['target'];

                continue;
            }

            $hidden = [];

            foreach ($field['ids'] as $id) {
                $record = $live[$id] ?? null;

                if ($record === null || (int) $record->collection_id !== $field['collection_id']) {
                    continue;
                }

                if (! $this->recordAuthorization->canRead($principal, $app, $target, $record)) {
                    $hidden[] = $id;
                }
            }

            if ($hidden !== []) {
                $unreadable[$name] = ['target' => $field['target'], 'ids' => $hidden];
            }
        }

        return [$unreadable, $gone];
    }

    /**
     * Ids a write names in a field, read as RecordSchemaValidator reads them.
     *
     * @return array<int, int>
     */
    protected static function writtenIds(mixed $value, string $mode): array
    {
        $values = $mode === 'many' ? (is_array($value) ? $value : []) : [$value];
        $ids = [];

        foreach ($values as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $ids[(int) $id] = (int) $id;
            }
        }

        return array_values($ids);
    }
}
