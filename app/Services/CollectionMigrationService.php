<?php

namespace App\Services;

use App\Models\CollectionMigration;
use App\Support\Database\SchemaIndexManager;
use Illuminate\Support\Facades\DB;
use Modules\Collections\app\Models\Collection;

/**
 * Manages schema migrations for collections: version history and rollback.
 */
class CollectionMigrationService
{
    public function __construct(
        protected SchemaIndexManager $indexManager,
    ) {}

    /**
     * Record a schema change as a migration (called after collection schema is updated).
     *
     * @param  array<string, mixed>|null  $schemaBefore
     * @param  array<string, mixed>|null  $schemaAfter
     */
    public function record(
        Collection $collection,
        ?array $schemaBefore,
        ?array $schemaAfter,
        ?string $description = null,
    ): CollectionMigration {
        $nextVersion = $this->nextVersion($collection);

        return CollectionMigration::query()->create([
            'collection_id' => $collection->id,
            'version' => $nextVersion,
            'schema_before' => $schemaBefore,
            'schema_after' => $schemaAfter,
            'description' => $description,
        ]);
    }

    /**
     * Rollback the collection schema to the previous migration.
     *
     * @throws \RuntimeException When no migration to rollback
     */
    public function rollback(Collection $collection): Collection
    {
        $latest = $this->getLatest($collection);

        if (! $latest) {
            throw new \RuntimeException('No migration to rollback.');
        }

        $schemaToRestore = $latest->schema_before;

        return DB::transaction(function () use ($collection, $latest, $schemaToRestore) {
            $collection->update(['schema' => $schemaToRestore]);
            $collection->refresh();

            $this->indexManager->sync($collection);

            $latest->delete();

            return $collection;
        });
    }

    /**
     * Get migration history for a collection, newest first.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, CollectionMigration>
     */
    public function history(Collection $collection): \Illuminate\Database\Eloquent\Collection
    {
        return CollectionMigration::query()
            ->where('collection_id', $collection->id)
            ->orderByDesc('version')
            ->get();
    }

    /**
     * Get the latest migration for a collection.
     */
    public function getLatest(Collection $collection): ?CollectionMigration
    {
        return CollectionMigration::query()
            ->where('collection_id', $collection->id)
            ->orderByDesc('version')
            ->first();
    }

    protected function nextVersion(Collection $collection): int
    {
        $max = CollectionMigration::query()
            ->where('collection_id', $collection->id)
            ->max('version');

        return ($max ?? 0) + 1;
    }
}
