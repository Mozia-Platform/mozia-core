<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transactional outbox for domain events (Core 1.4.0). A row is INSERTed inside the same database
 * transaction as the resource mutation (see RecordService), so a rolled-back mutation leaves no
 * event and a committed mutation always has exactly one event row. The unique (app_id, event_id)
 * makes capture idempotent — a retried mutation closure re-inserting the same ULID is a no-op.
 * A dispatcher later claims undispatched rows and fans them out to eligible subscriptions.
 * Portable across the supported engines.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table): void {
            $table->id();
            // Stable ULID minted once per write; the receiver idempotency key, stable across retries.
            $table->string('event_id');
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('type');
            $table->unsignedInteger('schema_version')->default(1);
            $table->string('resource_type');
            $table->string('resource_id');
            $table->foreignId('collection_id')->nullable()->constrained('collections')->nullOnDelete();
            $table->timestamp('occurred_at');
            // Allowlisted, metadata-first event data. Filtered in PHP.
            $table->json('payload')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            // Atomic fan-out claim markers (affected-rows CAS, portable; no SKIP LOCKED).
            $table->timestamp('claimed_at')->nullable();
            $table->string('claimed_by')->nullable();
            $table->timestamps();

            $table->unique(['app_id', 'event_id']);
            $table->index(['dispatched_at']);
            $table->index(['claimed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
