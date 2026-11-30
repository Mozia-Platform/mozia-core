<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Push-02: per-app, per-provider, per-environment push configuration.
 *
 * `credentials` holds the encrypted secret envelope (FCM service account; APNs .p8 + key id),
 * written through App\Casts\EncryptedPluginConfig (Laravel Crypt over APP_KEY) and never read
 * back through an API. `metadata` holds non-secret config (project id, team id, bundle id).
 * `version` is bumped on rotation so provider-token caches invalidate.
 *
 * Portable across PostgreSQL 16, MySQL 8.4 and MariaDB 10.11/11.4: `text` for the encrypted
 * blob (not a DB-native encrypted/jsonb type), `json` for metadata (filtered in PHP, not via
 * engine-specific JSON operators), ordinary boolean/integer/timestamp columns, and a plain
 * composite unique key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_provider_configs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('provider');          // fcm | apns
            $table->string('environment')->default('production'); // sandbox | production
            $table->boolean('enabled')->default(false);           // disabled by default
            $table->unsignedInteger('version')->default(1);       // bump on rotation
            $table->text('credentials');         // encrypted secret envelope (write-only via API)
            $table->json('metadata')->nullable(); // non-secret config
            $table->timestamp('validated_at')->nullable();
            $table->timestamps();

            $table->unique(['app_id', 'provider', 'environment']);
            $table->index(['app_id', 'provider', 'enabled']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_provider_configs');
    }
};
