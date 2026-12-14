<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pump_performance_curves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('identity_hash', 64);
            $table->string('brand');
            $table->string('article');
            $table->string('version');
            $table->unsignedSmallInteger('frequency_hz');
            $table->unsignedInteger('speed_rpm');
            $table->decimal('impeller_mm', 8, 2)->nullable();
            $table->json('points');
            $table->string('source_url', 2048);
            $table->string('source_revision');
            $table->string('source_page');
            $table->string('source_kind');
            $table->timestamp('verified_at');
            $table->json('documents')->nullable();
            $table->json('installation')->nullable();
            $table->timestamps();
            $table->index(['product_id', 'frequency_hz']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pump_performance_curves');
    }
};
