<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pump_catalog_graphs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('identity_hash', 64);
            $table->string('sku');
            $table->string('brand');
            $table->string('pump_type')->index();
            $table->string('source_url', 2048);
            $table->string('source_sha256', 64);
            $table->unsignedBigInteger('source_bytes');
            $table->unsignedBigInteger('source_mtime');
            $table->string('status');
            $table->string('reason')->nullable();
            $table->unsignedSmallInteger('frequency_hz')->nullable();
            $table->unsignedInteger('speed_rpm')->nullable();
            $table->json('lines');
            $table->json('calibration')->nullable();
            $table->json('installation')->nullable();
            $table->timestamp('imported_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pump_catalog_graphs');
    }
};
