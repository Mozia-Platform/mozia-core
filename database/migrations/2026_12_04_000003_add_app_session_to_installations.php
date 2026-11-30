<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase B §2: optionally link an installation to the app session that registered it, so a
 * single-session revoke (current-device logout) can detach only THAT device, while a global
 * "sign out everywhere" detaches all of the user's devices. Nullable and nullOnDelete:
 * installations registered without a session (anonymous devices, or before this change) keep a
 * null link and are unaffected by single-session revocation. Additive; portable on all 4 engines.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('installations', function (Blueprint $table): void {
            $table->foreignId('app_session_id')->nullable()->after('app_user_id')
                ->constrained('app_sessions')->nullOnDelete();
            $table->index(['app_id', 'app_session_id']);
        });
    }

    public function down(): void
    {
        Schema::table('installations', function (Blueprint $table): void {
            $table->dropIndex(['app_id', 'app_session_id']);
            $table->dropConstrainedForeignId('app_session_id');
        });
    }
};
