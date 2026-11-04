<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('key_type');       // application_id, client_key, javascript_key, etc.
            $table->string('key_value', 128); // the actual key string
            $table->jsonb('scopes')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_revoked')->default(false);
            $table->timestamps();

            $table->unique(['app_id', 'key_type', 'key_value']);
            $table->index('key_value');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_keys');
    }
};
