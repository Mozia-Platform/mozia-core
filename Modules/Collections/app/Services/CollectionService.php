<?php

namespace Modules\Collections\app\Services;

use App\Events\CollectionCreated;
use App\Events\CollectionDeleted;
use App\Services\CollectionMigrationService;
use App\Support\Database\SchemaIndexManager;
use App\Support\Schema\LegacyRelationDeleteRules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Collections\app\Repositories\CollectionRepository;
use Modules\Records\app\Models\Record;

class CollectionService
{
    public const DUPLICATE_NAME_MESSAGE = 'A collection with this name already exists in this app.';

    /** UNIQUE (app_id, name), from 2026_02_13_000002_create_collections_table. */
    private const NAME_UNIQUE_CONSTRAINT = 'collections_app_id_name_unique';

    /** Records locked per statement when a collection delete locks its records (A.6). */
    private const DELETE_LOCK_CHUNK = 1000;

    /**
     * Attempts for a collection delete that the database aborts as a deadlock or a
     * serialization failure; see RecordService::WRITE_ATTEMPTS.
     */
    private const DELETE_ATTEMPTS = 3;

    public function __construct(
        protected CollectionRepository $repository,
        protected SchemaIndexManager $indexManager,
        protected CollectionMigrationService $migrationService,
        protected LegacyRelationDeleteRules $legacyDeleteRules,
    ) {}

    /**
     * List paginated collections for an app.
     *
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int}
     */
    public function listForApp(App $app, int $limit = 20, int $skip = 0): array
    {
        return $this->repository->paginateForApp($app, $limit, $skip);
    }

    /**
     * Every collection in the app, unsliced — for callers that must filter before paging.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Collection>
     */
    public function allForApp(App $app): \Illuminate\Database\Eloquent\Collection
    {
        return $this->repository->allForApp($app);
    }

    /**
     * Create a new collection for an app.
     *
     * @param  array{name: string, schema?: array<string, mixed>}  $data
     */
    public function create(App $app, array $data): Collection
    {
        // ADR 0001 — validate + normalise the opt-in access policy (resolves parent collection_id;
        // 422 on anything malformed). Absent means today's behaviour.
        $accessPolicy = array_key_exists('access_policy', $data)
            ? (new \App\Support\Access\CollectionAccessPolicyValidator)->validate($app, $data['schema'] ?? null, $data['access_policy'])
            : null;

        $collection = $this->withUniqueName(fn (): Collection => $this->repository->create([
            'app_id' => $app->id,
            'name' => $data['name'],
            'schema' => $data['schema'] ?? null,
            'app_user_permissions' => $data['app_user_permissions'] ?? null,
            'public_key_permissions' => $data['public_key_permissions'] ?? null,
            'access_policy' => $accessPolicy,
        ]));

        event(new CollectionCreated($app, $collection));

        $this->indexManager->sync($collection);

        if (isset($data['schema'])) {
            $this->migrationService->record(
                $collection,
                null,
                $data['schema'],
                'Initial schema',
            );
        }

        return $collection;
    }

    /**
     * Find a collection within an app.
     */
    public function findForApp(App $app, int $collectionId): ?Collection
    {
        return $this->repository->findForApp($app, $collectionId);
    }

    /**
     * Update a collection.
     *
     * 5.7: the row is locked FOR UPDATE and re-read before it is changed. A record write by
     * an app user holds its collection FOR SHARE while it re-checks the collection's
     * app-user gate (RelationWriteLocks), so a permission change and that write wait for
     * one another, and the change is made to the row as committed, not to the copy the
     * request loaded. One row, so this lock waits for nothing else while it is held.
     *
     * @param  array{name?: string, schema?: array<string, mixed>}  $data
     */
    public function update(Collection $collection, array $data): Collection
    {
        $schemaBefore = isset($data['schema']) ? $collection->schema : null;

        // ADR 0001 — validate the access policy against the EFFECTIVE schema (new, else current) and
        // this collection's own id (so it cannot name itself as parent). 422 on anything malformed.
        if (array_key_exists('access_policy', $data)) {
            $data['access_policy'] = (new \App\Support\Access\CollectionAccessPolicyValidator)->validate(
                $collection->app,
                $data['schema'] ?? $collection->schema,
                $data['access_policy'],
                $collection->id,
            );
        }

        $collection = $this->withUniqueName(function () use ($collection, $data): Collection {
            $locked = Collection::query()->whereKey($collection->getKey())->lockForUpdate()->first();

            if ($locked !== null) {
                $collection->setRawAttributes($locked->getAttributes(), true);
            }

            return $this->repository->update($collection, $data);
        });

        if (isset($data['schema'])) {
            $this->migrationService->record(
                $collection,
                $schemaBefore,
                $collection->schema,
                $data['migration_description'] ?? null,
            );
            $this->indexManager->sync($collection);
        }

        return $collection;
    }

    /**
     * Run a write that sets a collection's name, answering a name taken in the meantime
     * the way request validation does (422 on `name`) rather than as a 500.
     *
     * Validation checks the name first; this covers a concurrent request that takes it
     * between that check and the write. The savepoint keeps an enclosing transaction
     * usable after the failed statement on PostgreSQL. Any other unique violation is
     * not about the name and is rethrown.
     *
     * @param  callable(): Collection  $write
     */
    private function withUniqueName(callable $write): Collection
    {
        try {
            return DB::transaction($write);
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), self::NAME_UNIQUE_CONSTRAINT)) {
                throw $e;
            }

            throw ValidationException::withMessages(['name' => [self::DUPLICATE_NAME_MESSAGE]]);
        }
    }

    /**
     * Rollback the collection schema to the previous migration.
     *
     * @throws \RuntimeException When no migration to rollback
     */
    public function rollbackSchema(Collection $collection): Collection
    {
        return $this->migrationService->rollback($collection);
    }

    /**
     * Get schema migration history for a collection.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, \App\Models\CollectionMigration>
     */
    public function schemaMigrationHistory(Collection $collection): \Illuminate\Database\Eloquent\Collection
    {
        return $this->migrationService->history($collection);
    }

    /**
     * Delete a collection, and with it its records.
     *
     * REL-07A: the records go by the database's ON DELETE CASCADE (the contract
     * 2026_02_13_000003 declared and the foreign-key migration restores), so the collection
     * and its records disappear in one statement. The field indexes are dropped in the same
     * transaction -- PostgreSQL DDL is transactional -- so a failure anywhere leaves the
     * collection, its records and its indexes exactly as they were.
     *
     * A2 (1.1.2): when another collection's relation field carries a delete rule stored
     * before 1.1.2 and targets this one, the rule is enforced as restrict. While a live
     * record there still references one of this collection's live records the delete is
     * refused (409) and nothing changes. The check runs after the index drop: when there
     * are indexes to drop, that DDL already holds the records table exclusively, and
     * taking the row locks first could deadlock against a writer waiting on one of them.
     *
     * A.6 (1.1.2): every record of the collection is locked FOR UPDATE, in ascending id,
     * before the collection row is deleted. Record writes lock records (ascending id) and
     * then the collections they reference; the cascade used to take the collection row
     * first and its records after, the opposite order, so a delete and a write naming one
     * of its records could each hold what the other waited for. Now both take records
     * first. A deadlock the engine still reports (InnoDB gap locks) is retried.
     */
    public function delete(Collection $collection): bool
    {
        $app = $collection->app;

        $result = DB::transaction(function () use ($collection): bool {
            $this->indexManager->dropAll($collection);

            $this->lockRecordsForDelete($collection);

            $this->legacyDeleteRules->guardCollectionDelete($collection);

            return $this->repository->delete($collection);
        }, self::DELETE_ATTEMPTS);

        if ($result && $app) {
            event(new CollectionDeleted($app, $collection));
        }

        return $result;
    }

    /**
     * Lock FOR UPDATE, in ascending id, every record the cascade is about to delete --
     * soft-deleted ones included, since the cascade takes those too. Chunked by id so a
     * large collection's ids are never all loaded at once; each chunk's locks are held
     * until the transaction ends.
     */
    private function lockRecordsForDelete(Collection $collection): void
    {
        $after = 0;

        do {
            $ids = Record::query()
                ->withTrashed()
                ->where('app_id', $collection->app_id)
                ->where('collection_id', $collection->id)
                ->where('id', '>', $after)
                ->orderBy('id')
                ->limit(self::DELETE_LOCK_CHUNK)
                ->lockForUpdate()
                ->pluck('id');

            $after = (int) ($ids->last() ?? $after);
        } while ($ids->count() === self::DELETE_LOCK_CHUNK);
    }
}
