<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OSS Functions Runtime (Core 1.6.0) — lifecycle → function integration (M4).
 *
 * A lifecycle hook may target a FUNCTION instead of an external URL. An after-hook whose target is a
 * function enqueues an ASYNC function invocation (out-of-process), decoupled from the write transaction,
 * carrying depth = source depth + 1 so a function→write→hook→function loop is bounded by
 * mozia.functions.max_depth. Function targets are restricted to AFTER events: a synchronous
 * before-hook→function is intentionally DEFERRED in 1.6.0 (documented), so the before-runner never
 * drives a function. URL hooks are unchanged.
 *
 * Additive: two nullable/defaulted columns; `url` stays NOT NULL (function targets store a non-delivered
 * sentinel). Portable across PostgreSQL 16, MySQL 8.4, MariaDB 10.11/11.4.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lifecycle_hooks', function (Blueprint $table): void {
            $table->string('target_kind')->default('url')->after('url');       // url | function
            $table->unsignedBigInteger('target_function_id')->nullable()->after('target_kind');
            $table->index(['app_id', 'target_kind'], 'lifecycle_hooks_target_kind');
        });
    }

    public function down(): void
    {
        Schema::table('lifecycle_hooks', function (Blueprint $table): void {
            $table->dropIndex('lifecycle_hooks_target_kind');
            $table->dropColumn(['target_kind', 'target_function_id']);
        });
    }
};
