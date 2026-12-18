<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OSS Functions Runtime (Core 1.6.0) — explicit execution identity for the Core broker.
 *
 * `execution_identity`:
 *   - `caller`  (default) — the broker acts AS the invoking principal (an app-user invoker is scoped to
 *     their own record ACLs; a system trigger with no caller gets no Core access). An app-user invocation
 *     can never implicitly elevate to a server-key identity.
 *   - `service` — an explicit, manage-authorized service identity: the broker acts as a NON-master key
 *     narrowed to `service_grants` (a subset of records.read / records.write), regardless of caller.
 *
 * Additive, defaulted/nullable columns. Portable across PostgreSQL 16, MySQL 8.4, MariaDB 10.11/11.4.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('functions', function (Blueprint $table): void {
            $table->string('execution_identity')->default('caller')->after('invoke_auth'); // caller | service
            $table->json('service_grants')->nullable()->after('execution_identity');        // subset of records.read/write
        });
    }

    public function down(): void
    {
        Schema::table('functions', function (Blueprint $table): void {
            $table->dropColumn(['execution_identity', 'service_grants']);
        });
    }
};
