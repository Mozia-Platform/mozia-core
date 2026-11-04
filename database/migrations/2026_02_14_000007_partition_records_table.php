<?php

use App\Support\Database\PartitionManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Convert the records table to a PostgreSQL list-partitioned table
 * partitioned by collection_id. On SQLite this is a no-op.
 *
 * NOTE: On PostgreSQL this performs a data migration:
 *  1. Renames the current table to records_old
 *  2. Creates a new partitioned table with the same schema
 *  3. Creates a DEFAULT partition to receive all existing data
 *  4. Copies data from records_old into the new partitioned table
 *  5. Drops records_old
 *  6. Syncs per-collection partitions for existing collections
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE records RENAME TO records_old');

        DB::statement('
            CREATE TABLE records (
                id bigserial,
                app_id bigint NOT NULL,
                collection_id bigint NOT NULL,
                data jsonb,
                acl jsonb,
                created_by bigint,
                created_at timestamp(0),
                updated_at timestamp(0),
                deleted_at timestamp(0),
                PRIMARY KEY (id, collection_id)
            ) PARTITION BY LIST (collection_id)
        ');

        DB::statement('CREATE TABLE records_default PARTITION OF records DEFAULT');

        DB::statement('
            INSERT INTO records (id, app_id, collection_id, data, acl, created_by, created_at, updated_at, deleted_at)
            SELECT id, app_id, collection_id, data, acl, created_by, created_at, updated_at, deleted_at
            FROM records_old
        ');
        DB::statement('DROP TABLE records_old');

        DB::statement('CREATE INDEX records_app_id_index ON records (app_id)');
        DB::statement('CREATE INDEX records_collection_id_created_at_index ON records (collection_id, created_at)');
        DB::statement('CREATE INDEX records_app_id_collection_id_index ON records (app_id, collection_id)');
        DB::statement('CREATE INDEX idx_records_data_gin ON records USING GIN (data)');

        $manager = app(PartitionManager::class);
        $manager->syncPartitions();
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE records RENAME TO records_partitioned');

        DB::statement('
            CREATE TABLE records (
                id bigserial PRIMARY KEY,
                app_id bigint NOT NULL,
                collection_id bigint NOT NULL,
                data jsonb,
                acl jsonb,
                created_by bigint,
                created_at timestamp(0),
                updated_at timestamp(0),
                deleted_at timestamp(0)
            )
        ');

        DB::statement('
            INSERT INTO records (id, app_id, collection_id, data, acl, created_by, created_at, updated_at, deleted_at)
            SELECT id, app_id, collection_id, data, acl, created_by, created_at, updated_at, deleted_at
            FROM records_partitioned
        ');
        DB::statement('DROP TABLE records_partitioned CASCADE');

        DB::statement('CREATE INDEX records_app_id_index ON records (app_id)');
        DB::statement('CREATE INDEX records_collection_id_created_at_index ON records (collection_id, created_at)');
        DB::statement('CREATE INDEX records_app_id_collection_id_index ON records (app_id, collection_id)');
        DB::statement('CREATE INDEX idx_records_data_gin ON records USING GIN (data)');
    }
};
