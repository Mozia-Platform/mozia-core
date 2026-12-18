<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Execution history + diagnostics for every lifecycle hook invocation (before synchronous and after
 * asynchronous). Rows survive hook deletion (nullOnDelete) so an operator keeps an audit trail.
 * error_reason is redacted and never contains secrets. Pruned by the retention command.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lifecycle_hook_executions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('hook_id')->nullable()->constrained('lifecycle_hooks')->nullOnDelete();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('event');
            $table->string('phase');            // before|after
            $table->string('url', 2048);        // destination snapshot at execution
            $table->string('record_id')->nullable();
            // allowed|transformed|rejected|delivered|failed|timeout|blocked|skipped
            $table->string('outcome');
            $table->unsignedInteger('status_code')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedInteger('attempt')->default(1);
            $table->string('error_reason')->nullable();  // redacted
            $table->uuid('correlation_id');              // ties the before/after of one write together
            $table->timestamp('created_at')->nullable();

            $table->index(['app_id', 'event', 'created_at'], 'lifecycle_exec_app_event');
            $table->index(['hook_id', 'id']);
            $table->index('correlation_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lifecycle_hook_executions');
    }
};
