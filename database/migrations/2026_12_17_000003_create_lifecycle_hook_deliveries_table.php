<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Durable queue for AFTER lifecycle hooks (post-commit, at-least-once). Mirrors webhook_deliveries:
 * one row per (hook, write), enqueued INSIDE the record transaction so a rolled-back write leaves no
 * row and fires no after-hook. The worker leases a row with the same affected-rows claim/fence
 * pattern as webhooks/push (claimed_at/claimed_by), snapshots the target_url so a later url change
 * cannot redirect a queued delivery, and bounds+redacts response_summary. Portable across engines.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lifecycle_hook_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('hook_id')->constrained('lifecycle_hooks')->cascadeOnDelete();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('event');
            $table->string('target_url', 2048);        // snapshot at enqueue; worker delivers to THIS url
            $table->string('record_id')->nullable();
            $table->longText('payload');               // signed JSON body as enqueued (no secret)
            $table->uuid('correlation_id');
            $table->string('status')->default('queued'); // queued|processing|delivered|failed|cancelled|retry_pending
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

            $table->index(['status', 'next_attempt_at']);
            $table->index(['app_id', 'event']);
            $table->index(['hook_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lifecycle_hook_deliveries');
    }
};
