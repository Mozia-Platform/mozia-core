<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('name');
            $table->json('schema')->nullable(); // jsonb for dynamic schema definition
            $table->timestamps();

            $table->unique(['app_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collections');
    }
};
