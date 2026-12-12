<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Application-scoped webhook subscriptions (Core 1.4.0). Portable across PostgreSQL 16, MySQL 8.4
 * and MariaDB 10.11/11.4: no engine-specific column types or JSON operators. The signing secret is
 * stored in a plain text column encrypted by App\Casts\EncryptedPluginConfig (Crypt over APP_KEY),
 * never a DB-native encrypted type, and is $hidden on the model. Soft-deletes so in-flight
 * deliveries can detect removal and so delivery history survives a subscription's removal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->text('url');
            // Array of event-type strings (e.g. ["record.created"]). Filtered in PHP; no engine JSON operators.
            $table->json('events');
            // Optional collection scope for record.* events (null = all collections in the app).
            $table->foreignId('collection_id')->nullable()->constrained('collections')->nullOnDelete();
            $table->boolean('enabled')->default(true);
            // Encrypted signing secret (EncryptedPluginConfig cast). Never serialized into responses.
            $table->text('signing_secret');
            $table->unsignedInteger('secret_version')->default(1);
            // Principal provenance of the creator (key id / dashboard user id), for auditing only.
            $table->string('created_by_type')->nullable();
            $table->string('created_by_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['app_id', 'enabled']);
            $table->index(['app_id', 'collection_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_subscriptions');
    }
};
