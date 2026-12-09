<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One delivery per (event, subscription) fan-out (Core 1.4.0). The unique (webhook_event_id,
 * subscription_id) makes fan-out idempotent — a re-run dispatcher inserts no duplicate. Workers
 * lease a row with the same portable affected-rows claim/fence pattern as push
 * (claimed_at/claimed_by), so a stale worker never overwrites a newer attempt. response_summary is
 * bounded and redacted. Portable across the supported engines.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('webhook_event_id')->constrained('webhook_events')->cascadeOnDelete();
            $table->foreignId('subscription_id')->constrained('webhook_subscriptions')->cascadeOnDelete();
            // Denormalized for app-scoped queries and cross-app isolation checks.
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            // The event ULID, duplicated here for receiver dedup and history queries.
            $table->string('event_id');
            // Destination URL snapshotted at fan-out, under the subscription config trusted at that
            // moment. A worker delivers to THIS url, never re-reading the live subscription url, so a
            // later endpoint change cannot redirect an already-queued delivery to another destination
            // (Core 1.4.0 §18.12). Still re-validated by the SSRF transport at connect time.
            $table->string('target_url', 2048)->nullable();
            $table->string('status')->default('queued');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->string('claimed_by')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->unsignedInteger('last_status_code')->nullable();
            $table->string('last_error_code')->nullable();
            $table->text('response_summary')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->unique(['webhook_event_id', 'subscription_id']);
            $table->index(['status', 'next_attempt_at']);
            $table->index(['subscription_id', 'id']);
            $table->index(['app_id', 'subscription_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
    }
};
