<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Add missing indexes
        Schema::table('records', function (Blueprint $table): void {
            $table->index('app_id');
            $table->index(['collection_id', 'created_at']);
            $table->foreignId('created_by')->nullable()->after('acl')
                ->constrained('app_users')->nullOnDelete();
            $table->softDeletes();
        });

        Schema::table('files', function (Blueprint $table): void {
            $table->index('app_id');
            $table->softDeletes();
        });

        Schema::table('analytics', function (Blueprint $table): void {
            $table->index('app_id');
            $table->index(['app_id', 'event']);
        });

        // Convert json → jsonb where PostgreSQL is used
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE records ALTER COLUMN data TYPE jsonb USING data::jsonb');
            DB::statement('ALTER TABLE records ALTER COLUMN acl TYPE jsonb USING acl::jsonb');
            DB::statement('ALTER TABLE analytics ALTER COLUMN payload TYPE jsonb USING payload::jsonb');
        }
    }

    public function down(): void
    {
        Schema::table('analytics', function (Blueprint $table): void {
            $table->dropIndex('analytics_app_id_index');
            $table->dropIndex('analytics_app_id_event_index');
        });

        Schema::table('files', function (Blueprint $table): void {
            $table->dropIndex('files_app_id_index');
            $table->dropSoftDeletes();
        });

        Schema::table('records', function (Blueprint $table): void {
            $table->dropSoftDeletes();
            $table->dropForeign(['created_by']);
            $table->dropColumn('created_by');
            $table->dropIndex('records_collection_id_created_at_index');
            $table->dropIndex('records_app_id_index');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE records ALTER COLUMN data TYPE json USING data::json');
            DB::statement('ALTER TABLE records ALTER COLUMN acl TYPE json USING acl::json');
            DB::statement('ALTER TABLE analytics ALTER COLUMN payload TYPE json USING payload::json');
        }
    }
};
