<?php

namespace App\Support\Database;

use App\Support\Database\Dialect\DialectResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Collections\app\Models\Collection;

/**
 * Automatically creates expression indexes on JSONB fields that are
 * marked as `"indexed": true` in a collection's schema.
 *
 * Only operates on PostgreSQL; graceful no-op on other drivers.
 */
class SchemaIndexManager
{
    /**
     * D5: PostgreSQL only. On the MySQL family `indexed: true` is a documented no-op
     * (64 secondary indexes per InnoDB table, no functional indexes on MariaDB).
     */
    public function isSupported(): bool
    {
        return app(DialectResolver::class)->for(DB::connection())->capabilities()->fieldIndexes;
    }

    /**
     * Sync indexes for a collection based on its current schema.
     * Drops indexes for fields no longer marked, creates new ones.
     */
    public function sync(Collection $collection): void
    {
        if (! $this->isSupported()) {
            return;
        }

        $desired = $this->desiredIndexes($collection->schema, $collection->id);
        $existing = $this->getExistingFieldIndexes($collection->id);

        $toCreate = array_diff_key($desired, $existing);
        $toDrop = array_diff_key($existing, $desired);

        foreach ($toDrop as $indexName) {
            $this->dropIndex($indexName);
        }

        foreach ($toCreate as $definition) {
            $this->createIndex($collection->id, $definition['field'], $definition['type']);
        }
    }

    /**
     * Drop all custom field indexes for a collection.
     */
    public function dropAll(Collection $collection): void
    {
        if (! $this->isSupported()) {
            return;
        }

        $existing = $this->getExistingFieldIndexes($collection->id);

        foreach ($existing as $indexName) {
            $this->dropIndex($indexName);
        }
    }

    /**
     * @return array<string, array{field: string, type: string}> index name => definition
     */
    protected function desiredIndexes(?array $schema, int $collectionId): array
    {
        if (! $schema || empty($schema['fields'] ?? [])) {
            return [];
        }

        $indexed = [];
        foreach ($schema['fields'] as $field) {
            if (! isset($field['name']) || empty($field['indexed'] ?? false)) {
                continue;
            }

            $indexName = $this->indexName($collectionId, $field['name']);
            $indexed[$indexName] = [
                'field' => $field['name'],
                'type' => $field['type'] ?? 'string',
            ];
        }

        return $indexed;
    }

    protected function createIndex(int $collectionId, string $field, string $type): void
    {
        $indexName = $this->indexName($collectionId, $field);
        $expression = $this->indexExpression($field, $type);

        try {
            DB::statement("CREATE INDEX IF NOT EXISTS {$indexName} ON records ({$expression})");
        } catch (\Throwable $e) {
            Log::warning("Failed to create JSONB field index {$indexName}: {$e->getMessage()}");
        }
    }

    protected function dropIndex(string $indexName): void
    {
        try {
            DB::statement("DROP INDEX IF EXISTS {$indexName}");
        } catch (\Throwable $e) {
            Log::warning("Failed to drop JSONB field index {$indexName}: {$e->getMessage()}");
        }
    }

    /**
     * Build the appropriate expression for the index based on field type.
     */
    protected function indexExpression(string $field, string $type): string
    {
        $path = $this->jsonPathExpression($field);

        return match ($type) {
            'number', 'integer' => "(({$path})::numeric)",
            'boolean' => "(({$path})::boolean)",
            'date' => "(({$path})::timestamp)",
            default => "({$path})",
        };
    }

    public function indexName(int $collectionId, string $field): string
    {
        $safeField = preg_replace('/[^a-zA-Z0-9_]/', '_', $field);

        return "idx_records_c{$collectionId}_{$safeField}";
    }

    /**
     * Get existing custom field indexes for a collection from pg_indexes.
     *
     * @return array<string, string> index name => index name
     */
    protected function getExistingFieldIndexes(int $collectionId): array
    {
        $prefix = "idx_records_c{$collectionId}_";

        $rows = DB::table('pg_indexes')
            ->where('tablename', 'LIKE', 'records%')
            ->where('indexname', 'LIKE', "{$prefix}%")
            ->select('indexname')
            ->get();

        $indexes = [];
        foreach ($rows as $row) {
            $indexes[$row->indexname] = $row->indexname;
        }

        return $indexes;
    }

    protected function jsonPathExpression(string $field): string
    {
        $parts = explode('.', $field);
        $parts = array_map(fn (string $part): string => "'".str_replace("'", "''", $part)."'", $parts);

        if (count($parts) === 1) {
            return "data->>{$parts[0]}";
        }

        $chain = 'data';
        foreach (array_slice($parts, 0, -1) as $part) {
            $chain .= "->{$part}";
        }

        return "{$chain}->>{$parts[array_key_last($parts)]}";
    }
}
