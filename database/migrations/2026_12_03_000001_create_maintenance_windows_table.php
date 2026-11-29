<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 2 DB-12 (QA2-DB12-7): the current maintenance window, one row at most.
 *
 * `php artisan down` writes a fresh random token and the UTC start (App\Support\Backup\
 * MaintenanceWindow); `up` deletes the row. `mozia:backup --database-dump` accepts a dump made
 * outside the container only if its data holds the current token, which proves the dump's
 * snapshot was taken inside the window.
 *
 * Purely additive, on every engine: a new internal table, no existing table or row touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_windows', function (Blueprint $table): void {
            // Always 1: there is one current window or none.
            $table->unsignedTinyInteger('id')->primary();
            $table->char('token', 64);
            $table->dateTime('started_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_windows');
    }
};
