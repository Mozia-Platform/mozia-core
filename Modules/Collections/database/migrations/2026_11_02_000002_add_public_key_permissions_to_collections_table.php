<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-collection public-key permissions (FIX-02B.1).
 *
 * FIX-02B closed collections to app-user sessions but left public key types -- the ones
 * shipped inside browser bundles and mobile binaries -- reading any record that carried
 * no read ACL, server-only collections included. This column is the explicit opt-in for
 * that audience, kept separate from `app_user_permissions` because they are different
 * audiences: "signed-in users may read this" and "anyone holding the client key may read
 * this" are not the same statement.
 *
 * Nullable with no backfill, for the same reason as app_user_permissions: a permissive
 * default would publish exactly the data this exists to protect. Only `read` is
 * meaningful -- no public key type has ever held a write capability and none will.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collections', function (Blueprint $table): void {
            $table->json('public_key_permissions')->nullable()->after('app_user_permissions');
        });
    }

    public function down(): void
    {
        Schema::table('collections', function (Blueprint $table): void {
            $table->dropColumn('public_key_permissions');
        });
    }
};
