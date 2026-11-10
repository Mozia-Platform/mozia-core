<?php

namespace Modules\Collections\app\Services;

use App\Events\CollectionCreated;
use App\Events\CollectionDeleted;
use App\Services\CollectionMigrationService;
use App\Support\Database\SchemaIndexManager;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Collections\app\Repositories\CollectionRepository;

class CollectionService
{
    public function __construct(
        protected CollectionRepository $repository,
        protected SchemaIndexManager $indexManager,
        protected CollectionMigrationService $migrationService,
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
        $collection = $this->repository->create([
            'app_id' => $app->id,
            'name' => $data['name'],
            'schema' => $data['schema'] ?? null,
            'app_user_permissions' => $data['app_user_permissions'] ?? null,
            'public_key_permissions' => $data['public_key_permissions'] ?? null,
        ]);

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
     * @param  array{name?: string, schema?: array<string, mixed>}  $data
     */
    public function update(Collection $collection, array $data): Collection
    {
        $schemaBefore = isset($data['schema']) ? $collection->schema : null;

        $collection = $this->repository->update($collection, $data);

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
     */
    public function delete(Collection $collection): bool
    {
        $app = $collection->app;

        $result = DB::transaction(function () use ($collection): bool {
            $this->indexManager->dropAll($collection);

            return $this->repository->delete($collection);
        });

        if ($result && $app) {
            event(new CollectionDeleted($app, $collection));
        }

        return $result;
    }
}
