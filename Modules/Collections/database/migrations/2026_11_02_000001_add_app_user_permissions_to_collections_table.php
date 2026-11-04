<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-collection app-user permissions (FIX-02B).
 *
 * Deliberately nullable with no backfill. A null column is default-deny, so every
 * collection that exists before this migration — and every collection created without
 * naming its permissions — is server-only until its owner opts in. Backfilling a
 * permissive default would silently hand end users write access to tables nobody ever
 * decided to expose, which is the whole defect this closes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collections', function (Blueprint $table): void {
            $table->json('app_user_permissions')->nullable()->after('schema');
        });
    }

    public function down(): void
    {
        Schema::table('collections', function (Blueprint $table): void {
            $table->dropColumn('app_user_permissions');
        });
    }
};
