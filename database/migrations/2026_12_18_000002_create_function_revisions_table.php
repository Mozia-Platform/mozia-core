<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Immutable function revisions (Core 1.6.0). Each deploy inserts one revision carrying the exact
 * artifact bytes and a sha256 `digest`. Revisions are never updated — activation points
 * `functions.active_revision_id` at a chosen revision. The digest gives deploy integrity: the sandbox
 * runs exactly the bytes whose digest was recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('function_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('function_id')->constrained('functions')->cascadeOnDelete();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->unsignedInteger('revision');          // per-function, incrementing
            $table->char('digest', 64);                   // sha256 of the artifact bytes
            $table->string('entrypoint')->default('main.js');
            $table->longText('source');                   // the immutable artifact (single module / bundle)
            $table->unsignedInteger('size_bytes')->default(0);
            $table->string('created_by_type')->nullable();
            $table->string('created_by_id')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['function_id', 'revision'], 'function_revisions_fn_rev_unique');
            $table->unique(['function_id', 'digest'], 'function_revisions_fn_digest_unique');
            $table->index(['function_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('function_revisions');
    }
};
