<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR 0001 — one additive, nullable column for the generic parent-derived access policy.
 *
 * A separate column (not a key in the versioned `schema`) because authorization config
 * belongs with app_user_permissions / public_key_permissions: its own validation, its own
 * restricted visibility (Collection::$hidden), and it is never rewritten by schema tooling.
 * Null means exactly today's per-record behaviour; existing rows are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collections', function (Blueprint $table): void {
            $table->json('access_policy')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('collections', function (Blueprint $table): void {
            $table->dropColumn('access_policy');
        });
    }
};
