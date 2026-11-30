<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Push-04/05: persistent notification requests and per-installation delivery attempts.
 *
 * Portable across PostgreSQL 16, MySQL 8.4 and MariaDB 10.11/11.4: ordinary column types,
 * `json` for the payload/target (filtered in PHP, no engine-specific JSON operators), timestamp
 * columns for scheduling/claiming, and plain composite indexes. The claim uses a short-lived
 * `claimed_at` + `claimed_by` marker rather than relying on `SKIP LOCKED`, so the algorithm is
 * identical on all four engines (see PushDeliveryClaimer).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('created_by_type')->nullable(); // principal class that created the request
            $table->string('created_by_id')->nullable();
            $table->string('title');
            $table->text('body');
            $table->json('data')->nullable();
            $table->json('target');                 // {mode: installation|app_user|channel|all, ids|channels}
            $table->string('status')->default('queued'); // see PushDeliveryStatus
            $table->timestamp('scheduled_at')->nullable();
            $table->string('idempotency_key')->nullable();
            $table->timestamps();

            $table->unique(['app_id', 'idempotency_key']); // app-scoped idempotency (null allowed)
            $table->index(['app_id', 'status', 'scheduled_at']);
        });

        Schema::create('notification_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('notification_id')->constrained('notifications')->cascadeOnDelete();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete(); // denormalised for scoping
            $table->foreignId('installation_id')->nullable()->constrained('installations')->nullOnDelete();
            $table->string('provider');             // fcm | apns
            // The device token used for THIS attempt, so an invalid-token cleanup can be made
            // conditional on it (a delayed failure must not remove a newly rotated token).
            $table->string('device_token');
            $table->string('status')->default('queued');
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error_code')->nullable();
            $table->string('provider_message_id')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->string('claimed_by')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_attempt_at']);   // scheduler/reconciler scan
            $table->index(['notification_id']);
            $table->index(['app_id', 'status']);
        });
    }

    public function down(): void
    {
        // Rollback drops the delivery attempts first (FK), then the requests. Operators who need to
        // keep history must export before rolling back; the migration itself does not preserve it.
        Schema::dropIfExists('notification_deliveries');
        Schema::dropIfExists('notifications');
    }
};
