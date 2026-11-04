<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_keys', function (Blueprint $table): void {
            $table->string('name')->nullable()->after('app_id');
            $table->string('key_hash', 64)->nullable()->after('key_value');
            $table->timestamp('last_used_at')->nullable()->after('expires_at');
            $table->timestamp('revoked_at')->nullable()->after('is_revoked');

            $table->index('key_hash');
        });

        Schema::dropIfExists('api_keys');
    }

    public function down(): void
    {
        Schema::table('app_keys', function (Blueprint $table): void {
            $table->dropIndex('app_keys_key_hash_index');
            $table->dropColumn(['name', 'key_hash', 'last_used_at', 'revoked_at']);
        });

        Schema::create('api_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('key', 64)->unique();
            $table->string('type')->default('read');
            $table->jsonb('scopes')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
    }
};
