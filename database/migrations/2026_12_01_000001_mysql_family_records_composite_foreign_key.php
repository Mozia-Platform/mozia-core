<?php

use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\RecordIntegrity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P8 (Core 1.2.0) -- on MySQL and MariaDB, a record must name a collection of its own app.
 *
 * REL-07A (2026_11_09_000001) gave PostgreSQL the composite key
 * (collection_id, app_id) -> collections (id, app_id), backed by UNIQUE (id, app_id) on
 * collections. It is PostgreSQL-only, and the MySQL family kept only the single-column keys
 * of 2026_02_13_000003, so there a record could name another app's collection. This adds
 * the same unique key and the same composite key, ON DELETE CASCADE, under the same names
 * (RecordIntegrity), on the MySQL family only. The single-column keys stay: the composite
 * key is stricter, and nothing is dropped.
 *
 * PostgreSQL is not touched; REL-07A already did this there. MySQL-family support is for
 * fresh installs (coordinator ruling Q8), where the tables are empty and this cannot fail.
 * On existing rows it refuses rather than damages, exactly as REL-07A does: the violations
 * are counted first (RecordIntegrity, portable SQL) and the migration stops naming them,
 * changing nothing. `php artisan mozia:records-orphans` lists them. It deletes nothing and
 * nulls nothing. Adding a foreign key copies the table on InnoDB, so on a large table this
 * needs a maintenance window.
 *
 * MySQL-family DDL commits implicitly. Each step is checked before it runs, so a run that
 * stopped half way finishes on the next `migrate`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->isMySqlFamily()) {
            return;
        }

        $violations = app(RecordIntegrity::class)->violations();

        if ($violations !== []) {
            throw new RuntimeException(
                'P8: refusing to add the composite collection key to records because existing rows would violate it: '
                .implode('; ', array_map(static fn (array $v): string => "{$v['count']} record(s) whose {$v['reference']}", $violations))
                .'. List them with `php artisan mozia:records-orphans`, decide what should happen to them, then run migrate again. '
                .'Nothing was changed.'
            );
        }

        if (! $this->hasIndex('collections', RecordIntegrity::COLLECTION_APP_UNIQUE)) {
            Schema::table('collections', function (Blueprint $table): void {
                $table->unique(['id', 'app_id'], RecordIntegrity::COLLECTION_APP_UNIQUE);
            });
        }

        $key = $this->compositeKey();

        if (! $this->hasForeignKey('records', $key['name'])) {
            Schema::table('records', function (Blueprint $table) use ($key): void {
                $table->foreign($key['columns'], $key['name'])
                    ->references($key['references'])
                    ->on($key['table'])
                    ->onDelete(strtolower($key['on_delete']));
            });
        }
    }

    public function down(): void
    {
        if (! $this->isMySqlFamily()) {
            return;
        }

        $key = $this->compositeKey();

        if ($this->hasForeignKey('records', $key['name'])) {
            Schema::table('records', function (Blueprint $table) use ($key): void {
                $table->dropForeign($key['name']);
            });
        }

        if ($this->hasIndex('collections', RecordIntegrity::COLLECTION_APP_UNIQUE)) {
            Schema::table('collections', function (Blueprint $table): void {
                $table->dropUnique(RecordIntegrity::COLLECTION_APP_UNIQUE);
            });
        }
    }

    private function isMySqlFamily(): bool
    {
        return app(DialectResolver::class)->for(DB::connection($this->getConnection()))->engine()->isMySqlFamily();
    }

    /**
     * @return array{name: string, columns: list<string>, table: string, references: list<string>, on_delete: string, nullable: bool}
     */
    private function compositeKey(): array
    {
        foreach (RecordIntegrity::KEYS as $key) {
            if (count($key['columns']) > 1) {
                return $key;
            }
        }

        throw new LogicException('RecordIntegrity::KEYS has no composite collection key.');
    }

    private function hasIndex(string $table, string $name): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (strcasecmp($index['name'], $name) === 0) {
                return true;
            }
        }

        return false;
    }

    private function hasForeignKey(string $table, string $name): bool
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if (strcasecmp((string) $foreignKey['name'], $name) === 0) {
                return true;
            }
        }

        return false;
    }
};
