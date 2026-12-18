<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * OSS Functions Runtime (Core 1.6.0) — per-function app-user access policy (M3).
 *
 * `invoke_auth` opting into `app_user` makes a function reachable by an authenticated app user of the
 * owning app. This nullable policy OPTIONALLY narrows that further to a named set of app users:
 *   null                         -> any authenticated app user of the app may invoke (still never public)
 *   {"app_user_ids":[1,2,3]}     -> only those app users may invoke
 * The coarse deny-by-default remains `invoke_auth` itself (no `app_user` => app users cannot invoke).
 *
 * Additive: no existing column is altered. Portable across PostgreSQL 16, MySQL 8.4, MariaDB 10.11/11.4.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('functions', function (Blueprint $table): void {
            $table->json('app_user_access')->nullable()->after('invoke_auth');
        });
    }

    public function down(): void
    {
        Schema::table('functions', function (Blueprint $table): void {
            $table->dropColumn('app_user_access');
        });
    }
};
