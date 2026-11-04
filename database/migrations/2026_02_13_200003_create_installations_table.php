<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('device_token');
            $table->string('device_type');  // ios, android, web, desktop
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('app_version')->nullable();
            $table->string('locale', 10)->nullable();
            $table->string('push_type')->nullable(); // fcm, apns
            $table->timestamps();

            $table->unique(['app_id', 'device_token']);
            $table->index(['app_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('installations');
    }
};
