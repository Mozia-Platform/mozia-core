<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloud_functions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('name');
            $table->string('runtime')->default('php');
            $table->text('code');
            $table->boolean('active')->default(true);
            $table->unsignedInteger('timeout')->default(30);
            $table->unsignedInteger('memory_limit')->default(128);
            $table->timestamps();

            $table->unique(['app_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloud_functions');
    }
};
