<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-function secrets (Core 1.6.0), encrypted at rest (EncryptedPluginConfig / APP_KEY). Write-only
 * through the API: the plaintext value is never returned by any read and never logged. It is decrypted
 * only in the worker, injected into the sandbox as an environment variable, and redacted from output.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('function_secrets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('function_id')->constrained('functions')->cascadeOnDelete();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('name');
            $table->text('value');                        // EncryptedPluginConfig at rest
            $table->unsignedInteger('secret_version')->default(1);
            $table->string('created_by_type')->nullable();
            $table->string('created_by_id')->nullable();
            $table->timestamps();

            $table->unique(['function_id', 'name'], 'function_secrets_fn_name_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('function_secrets');
    }
};
