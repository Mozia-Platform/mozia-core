<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The replacement index is created BEFORE the old one is dropped, and that order
        // is the whole fix.
        //
        // InnoDB requires an index to back every foreign key and will reuse an existing
        // one whose leftmost column matches. app_sessions has a foreign key on app_id and
        // a composite index on (app_id, user_id), so MySQL and MariaDB adopt that
        // composite as the app_id key's backing index rather than building a second one.
        // Dropping it while the app_id foreign key still exists is therefore refused:
        //
        //   SQLSTATE[HY000] 1553 Cannot drop index 'app_sessions_app_id_user_id_index':
        //   needed in a foreign key constraint
        //
        // PostgreSQL does not require a backing index for a foreign key, so the original
        // order worked there and the defect stayed invisible. Creating the new composite
        // first gives InnoDB another index with app_id leftmost to fall back on, after
        // which the old one drops cleanly. The resulting schema is unchanged on every
        // engine: the same single composite index on (app_id, app_user_id), under the
        // same name. Only the order of the statements differs.
        Schema::table('app_sessions', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->renameColumn('user_id', 'app_user_id');
        });

        Schema::table('app_sessions', function (Blueprint $table): void {
            $table->index(['app_id', 'app_user_id']);
        });

        Schema::table('app_sessions', function (Blueprint $table): void {
            $table->dropIndex('app_sessions_app_id_user_id_index');
        });

        Schema::table('app_sessions', function (Blueprint $table): void {
            $table->foreign('app_user_id')->references('id')->on('app_users')->cascadeOnDelete();
            $table->index('expires_at');

            // Make old token column nullable (no longer used)
            $table->string('token', 128)->nullable()->change();

            $table->string('token_hash', 64)->after('app_user_id')->nullable();
            $table->index('token_hash');
        });

        // installations carries a unique index on (app_id, device_token), which is also
        // app_id-leftmost and may already satisfy InnoDB here. That is not verifiable
        // without running MySQL, and the same ordering costs nothing where it is not
        // needed, so it is applied identically rather than left to chance.
        Schema::table('installations', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->renameColumn('user_id', 'app_user_id');
        });

        Schema::table('installations', function (Blueprint $table): void {
            $table->index(['app_id', 'app_user_id']);
        });

        Schema::table('installations', function (Blueprint $table): void {
            $table->dropIndex('installations_app_id_user_id_index');
        });

        Schema::table('installations', function (Blueprint $table): void {
            $table->foreign('app_user_id')->references('id')->on('app_users')->nullOnDelete();
        });

        Schema::table('files', function (Blueprint $table): void {
            $table->renameColumn('user_id', 'app_user_id');
        });

        Schema::table('files', function (Blueprint $table): void {
            $table->foreign('app_user_id')->references('id')->on('app_users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('files', function (Blueprint $table): void {
            $table->dropForeign(['app_user_id']);
            $table->renameColumn('app_user_id', 'user_id');
        });

        // down() has the same constraint in reverse, for the same reason: it drops the
        // composite index that backs the app_id foreign key. The replacement is created
        // first here too.
        Schema::table('installations', function (Blueprint $table): void {
            $table->dropForeign(['app_user_id']);
            $table->renameColumn('app_user_id', 'user_id');
        });

        Schema::table('installations', function (Blueprint $table): void {
            $table->index(['app_id', 'user_id']);
        });

        Schema::table('installations', function (Blueprint $table): void {
            $table->dropIndex('installations_app_id_app_user_id_index');
        });

        Schema::table('installations', function (Blueprint $table): void {
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('app_sessions', function (Blueprint $table): void {
            $table->dropColumn('token_hash');
            $table->dropForeign(['app_user_id']);
            $table->dropIndex('app_sessions_expires_at_index');
            $table->renameColumn('app_user_id', 'user_id');
        });

        Schema::table('app_sessions', function (Blueprint $table): void {
            $table->index(['app_id', 'user_id']);
        });

        Schema::table('app_sessions', function (Blueprint $table): void {
            $table->dropIndex('app_sessions_app_id_app_user_id_index');
        });

        Schema::table('app_sessions', function (Blueprint $table): void {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
