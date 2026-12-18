<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Function invocations (Core 1.6.0) — the transactional outbox, the claim-fenced work queue, and the
 * execution audit/history/log store in one additive table. An async invocation row is inserted inside
 * the triggering write transaction and dispatched post-commit; a claim-fenced worker executes it in an
 * isolated sandbox and records the bounded, secret-redacted result here. At-least-once (NOT
 * exactly-once): duplicates are possible; dedupe on `correlation_id` in the function if it matters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('function_invocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('function_id')->constrained('functions')->cascadeOnDelete();
            $table->unsignedBigInteger('revision_id')->nullable();   // snapshot of the revision run
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->uuid('correlation_id');
            $table->string('mode')->default('async');                // sync|async
            $table->string('trigger')->default('api');               // api|dashboard|lifecycle_hook|cli|schedule
            $table->string('caller_type')->nullable();
            $table->string('caller_id')->nullable();
            $table->unsignedInteger('depth')->default(0);            // recursion guard
            $table->longText('input')->nullable();                   // bounded JSON input payload
            // queued|processing|succeeded|failed|timeout|oom|cancelled|rejected
            $table->string('status')->default('queued');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->string('claimed_by')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->integer('exit_code')->nullable();
            $table->longText('result')->nullable();                  // bounded JSON (sync result)
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();               // redacted
            $table->longText('logs')->nullable();                    // bounded, redacted
            $table->boolean('truncated')->default(false);
            $table->timestamps();

            $table->index(['status', 'next_attempt_at'], 'function_invocations_claimable');
            $table->index(['app_id', 'function_id'], 'function_invocations_app_fn');
            $table->index('correlation_id');
            $table->index(['function_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('function_invocations');
    }
};
