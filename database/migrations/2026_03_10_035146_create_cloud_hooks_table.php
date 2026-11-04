<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloud_hooks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->foreignId('collection_id')->constrained('collections')->cascadeOnDelete();
            $table->string('event_type');
            $table->string('function_name');
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['app_id', 'collection_id', 'event_type', 'function_name']);
            $table->index(['app_id', 'collection_id', 'event_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloud_hooks');
    }
};
