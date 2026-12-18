<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OSS Functions Runtime (Core 1.6.0) — the function definition. A function is executed OUT-OF-PROCESS
 * in an isolated sandbox (never in the Laravel process). This is a SEPARATE subsystem from the
 * disabled in-process CloudCode (`cloud_functions`/`cloud_hooks`), which is left untouched.
 *
 * Additive: no existing table is altered. Portable across PostgreSQL 16, MySQL 8.4, MariaDB 10.11/11.4.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('functions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('name');
            $table->string('runtime')->default('javascript');
            $table->string('description')->nullable();
            // Pointer to the active immutable revision (set on activate). No DB-level FK to
            // function_revisions to avoid a circular create order; integrity enforced in the service.
            $table->unsignedBigInteger('active_revision_id')->nullable();
            // Non-secret config map, encrypted at rest (EncryptedPluginConfig). Never a place for secrets.
            $table->text('env')->nullable();
            // Declared env var NAMES the sandbox is allowed to read (allowlist for --allow-env).
            $table->json('allow_env')->nullable();
            $table->unsignedInteger('timeout_ms')->default(5000);
            $table->unsignedInteger('memory_mb')->default(128);
            $table->unsignedInteger('max_concurrency')->default(5);
            // Who may invoke: a set drawn from server|dashboard|app_user. NEVER public/unauthenticated.
            $table->string('invoke_auth')->default('server');
            // Default-deny network; true only lets the sandbox reach the Core API host with a scoped token.
            $table->boolean('allow_net')->default(false);
            // Inert until explicitly activated AND a hardened isolation provider is available (fail-closed).
            $table->boolean('active')->default(false);
            $table->string('created_by_type')->nullable();
            $table->string('created_by_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['app_id', 'name'], 'functions_app_name_unique');
            $table->index(['app_id', 'active'], 'functions_app_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('functions');
    }
};
