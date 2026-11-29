<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 2 DB-12 (QA2-DB12-7; ARCH_REVIEW_WAVE2 §18): the maintenance windows, one row each.
 *
 * On MySQL and MariaDB, `php artisan down` inserts a fresh random token and the UTC start
 * (App\Support\Backup\MaintenanceWindow); `up` sets ended_at. `mozia:backup --database-dump`
 * accepts a dump made outside the container only if its rows for this table hold the open
 * window's token, which proves the dump's snapshot was taken inside the window. PostgreSQL
 * never writes here: its dumps are made by mozia:backup itself.
 *
 * Purely additive on every engine, PostgreSQL included (PGI-4): a new internal table, no
 * existing table or row touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_windows', function (Blueprint $table): void {
            $table->id();
            $table->char('token', 64)->unique();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_windows');
    }
};
