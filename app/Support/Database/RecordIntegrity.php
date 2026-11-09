<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;

/**
 * REL-07A: the references a record must satisfy, and the rows that do not.
 *
 * One definition shared by the migration that restores the foreign keys (which refuses
 * to run while any row violates them) and by `mozia:records-orphans` (which reports those
 * rows to the operator). Neither changes a row: which orphans to keep, reassign or delete
 * is the operator's decision.
 */
class RecordIntegrity
{
    /**
     * Each reference, as the foreign key that enforces it.
     *
     * The collection key is composite: a record must name a collection OF ITS OWN APP, not
     * merely one that exists. ON DELETE matches 2026_02_13_000003 and 2026_02_14_000005,
     * which declared these keys before 2026_02_14_000007 partitioned the table and lost them.
     *
     * @var list<array{name: string, columns: list<string>, table: string, references: list<string>, on_delete: string, nullable: bool}>
     */
    public const KEYS = [
        [
            'name' => 'records_app_id_foreign',
            'columns' => ['app_id'],
            'table' => 'apps',
            'references' => ['id'],
            'on_delete' => 'CASCADE',
            'nullable' => false,
        ],
        [
            'name' => 'records_collection_id_app_id_foreign',
            'columns' => ['collection_id', 'app_id'],
            'table' => 'collections',
            'references' => ['id', 'app_id'],
            'on_delete' => 'CASCADE',
            'nullable' => false,
        ],
        [
            'name' => 'records_created_by_foreign',
            'columns' => ['created_by'],
            'table' => 'app_users',
            'references' => ['id'],
            'on_delete' => 'SET NULL',
            'nullable' => true,
        ],
    ];

    /** The unique key the composite collection reference points at. */
    public const COLLECTION_APP_UNIQUE = 'collections_id_app_id_unique';

    /**
     * Rows violating each reference, counted. Soft-deleted rows count: they are rows.
     *
     * @return list<array{reference: string, count: int}>
     */
    public function violations(): array
    {
        $found = [];

        foreach (self::KEYS as $key) {
            $count = (int) DB::scalar($this->orphanQuery($key, 'count(*)'));

            if ($count > 0) {
                $found[] = ['reference' => $this->describe($key), 'count' => $count];
            }
        }

        return $found;
    }

    /**
     * Identifiers of violating rows -- never their data -- for the operator report.
     *
     * @return list<array{reference: string, rows: list<object{id: int, app_id: int, collection_id: int}>}>
     */
    public function samples(int $limit): array
    {
        $found = [];

        foreach (self::KEYS as $key) {
            $rows = DB::select($this->orphanQuery($key, 'r.id, r.app_id, r.collection_id').' ORDER BY r.id LIMIT '.max(1, $limit));

            if ($rows !== []) {
                $found[] = ['reference' => $this->describe($key), 'rows' => $rows];
            }
        }

        return $found;
    }

    /**
     * @param  array{columns: list<string>, table: string, references: list<string>, nullable: bool}  $key
     */
    public function describe(array $key): string
    {
        $columns = count($key['columns']) === 1 ? $key['columns'][0] : '('.implode(', ', $key['columns']).')';
        $references = count($key['references']) === 1
            ? "{$key['table']}.{$key['references'][0]}"
            : "{$key['table']} (".implode(', ', $key['references']).')';

        return "{$columns} has no matching {$references}";
    }

    /**
     * @param  array{columns: list<string>, table: string, references: list<string>, nullable: bool}  $key
     */
    protected function orphanQuery(array $key, string $select): string
    {
        $match = implode(' AND ', array_map(
            static fn (string $column, string $reference): string => "t.{$reference} = r.{$column}",
            $key['columns'],
            $key['references'],
        ));
        // A NULL in a nullable reference is not an orphan.
        $present = $key['nullable'] ? "r.{$key['columns'][0]} IS NOT NULL AND " : '';

        return "SELECT {$select} FROM records r WHERE {$present}NOT EXISTS (SELECT 1 FROM {$key['table']} t WHERE {$match})";
    }
}
