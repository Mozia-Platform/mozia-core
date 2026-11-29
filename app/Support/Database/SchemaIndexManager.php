<?php

namespace App\Support\Database;

use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Postgres\PostgresJsonSql;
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
    /** PostgreSQL truncates a longer identifier (NAMEDATALEN - 1). */
    protected const MAX_NAME_BYTES = 63;

    /** Hex digits of the field-name hash in a hashed index name. */
    protected const HASH_LENGTH = 10;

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

            $type = $field['type'] ?? 'string';
            $indexName = $this->indexName($collectionId, $field['name'], $type);
            $indexed[$indexName] = [
                'field' => $field['name'],
                'type' => $type,
            ];
        }

        return $indexed;
    }

    protected function createIndex(int $collectionId, string $field, string $type): void
    {
        $indexName = $this->indexName($collectionId, $field, $type);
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
     *
     * [PG-CHANGE D4] (PGC-6): a text field is indexed on the record sort's own text key,
     * JsonSql::textSortKey(), which is in COLLATE "C". The old `(data->>'f')` index was in
     * the database collation, which the D4 byte-order sort and comparator no longer use,
     * so it could not serve them. Field indexes exist only where the fieldIndexes capability
     * says so -- PostgreSQL, whose catalog this class reads -- so the key is PostgreSQL's.
     */
    protected function indexExpression(string $field, string $type): string
    {
        $path = $this->jsonPathExpression($field);

        return match ($type) {
            'number', 'integer' => "(({$path})::numeric)",
            'boolean' => "(({$path})::boolean)",
            'date' => "(({$path})::timestamp)",
            default => '('.(new PostgresJsonSql)->textSortKey($field).')',
        };
    }

    /**
     * The index name for a field of $type: `idx_records_c<id><tags>_<field>`.
     *
     * The tags sit between the collection id and the first `_`, where no field name can
     * reach, so the four kinds of name never collide with each other:
     *
     *   (none)  numeric, boolean or date index, or a call without a type -- unchanged
     *   t       text index on the D4 byte-order key (PGC-6, Q5). Its expression changed in
     *           1.2.0; the new name is what makes sync() drop an index built before and
     *           create its replacement
     *   h       the field name is not its own slug -- it holds a `.`, an upper-case letter
     *           (PostgreSQL folds unquoted names to lower case) or any other character --
     *           or the name would pass 63 bytes, which PostgreSQL truncates. The slug is cut
     *           to fit and a hash of the exact field name follows it, so `a.b` and `a_b`,
     *           `Name` and `name`, and two long names sharing a prefix all differ, and the
     *           name PostgreSQL stores is the name computed, so a sync matches it instead of
     *           dropping and recreating it every time
     *
     * A plain name is the field name itself, so plain names are distinct per field.
     */
    public function indexName(int $collectionId, string $field, ?string $type = null): string
    {
        $prefix = "idx_records_c{$collectionId}".($type !== null && ! $this->isUnversionedType($type) ? 't' : '');
        $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9_]/', '_', $field));
        $plain = "{$prefix}_{$slug}";

        if ($slug === $field && strlen($plain) <= self::MAX_NAME_BYTES) {
            return $plain;
        }

        $room = self::MAX_NAME_BYTES - strlen("{$prefix}h_") - 1 - self::HASH_LENGTH;

        return "{$prefix}h_".substr($slug, 0, max(0, $room)).'_'.substr(hash('sha256', $field), 0, self::HASH_LENGTH);
    }

    protected function isUnversionedType(string $type): bool
    {
        return in_array($type, ['number', 'integer', 'boolean', 'date'], true);
    }

    /**
     * Get existing custom field indexes for a collection from pg_indexes.
     *
     * R2-F1: the filter used to be `LIKE 'idx_records_c1_%'`, in which `_` matches any
     * character, so collection 1 claimed collection 12's indexes (`idx_records_c12_...`) and
     * sync() dropped them as undesired. The LIKE now escapes `_` and only narrows the read;
     * ownIndexNames() decides, exactly.
     *
     * @return array<string, string> index name => index name
     */
    protected function getExistingFieldIndexes(int $collectionId): array
    {
        $names = DB::table('pg_indexes')
            ->where('tablename', 'LIKE', 'records%')
            ->whereRaw("indexname LIKE ? ESCAPE '!'", ["idx!_records!_c{$collectionId}%"])
            ->pluck('indexname')
            ->all();

        return $this->ownIndexNames($collectionId, $names);
    }

    /**
     * The names among $names that are this collection's field indexes, in any of the four
     * forms indexName() makes, and in the form names had before 1.2.0 (which the plain form
     * covers), so a sync can still drop those.
     *
     * @param  array<int, string>  $names
     * @return array<string, string> index name => index name
     */
    protected function ownIndexNames(int $collectionId, array $names): array
    {
        $own = [];

        foreach ($names as $name) {
            if (preg_match('/^idx_records_c'.$collectionId.'t?h?_/', $name) === 1) {
                $own[$name] = $name;
            }
        }

        return $own;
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
