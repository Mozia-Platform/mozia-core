<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lifecycle Hooks (Core 1.5.0) — secure EXTERNAL HTTP hooks for record lifecycle events. This is a
 * separate subsystem from the DISABLED in-process CloudCode `cloud_hooks` (which is untouched). A
 * hook targets an HTTPS endpoint (SSRF-validated), carries a per-hook signing secret stored
 * encrypted and never serialized, and runs either as a bounded synchronous `before` hook (validate/
 * reject/transform, fail-closed) or a durable asynchronous `after` hook (post-commit delivery).
 *
 * Additive: no existing table is altered. Portable across PostgreSQL 16, MySQL 8.4, MariaDB 10.11/11.4.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lifecycle_hooks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            // Null collection_id = applies to every collection in the app.
            $table->foreignId('collection_id')->nullable()->constrained('collections')->cascadeOnDelete();
            $table->string('event');              // beforeCreate|afterCreate|beforeUpdate|afterUpdate|beforeDelete|afterDelete|beforeSave|afterSave
            $table->string('phase');              // before|after (derived from event; stored for indexed filtering)
            $table->string('url', 2048);          // https only; SSRF-validated at write and at execution time
            // sha256(url) — a fixed-width, index-safe surrogate for url in the uniqueness constraint.
            // A 2048-char utf8mb4 column exceeds InnoDB's max index key length, so the full url cannot
            // be part of a portable composite unique index; the hash enforces the same uniqueness.
            $table->char('url_hash', 64);
            $table->text('signing_secret');       // encrypted at rest (EncryptedPluginConfig cast); never serialized
            $table->unsignedInteger('secret_version')->default(1);
            $table->boolean('active')->default(true);
            $table->integer('priority')->default(0);     // deterministic order within an event (ASC, then id ASC)
            $table->unsignedInteger('timeout_ms')->nullable();   // null → config default
            $table->boolean('transform_allowed')->default(false); // before only: may the hook rewrite `data`?
            $table->string('description')->nullable();
            $table->string('created_by_type')->nullable();
            $table->string('created_by_id')->nullable();
            $table->timestamps();

            $table->unique(['app_id', 'collection_id', 'event', 'url_hash'], 'lifecycle_hooks_unique_target');
            $table->index(['app_id', 'collection_id', 'event', 'active'], 'lifecycle_hooks_lookup');
            $table->index(['app_id', 'phase', 'active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lifecycle_hooks');
    }
};
