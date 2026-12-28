<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ozon_listings', function (Blueprint $table): void {
            $table->id();
            $table->string('offer_id', 100)->unique();
            $table->unsignedBigInteger('sku')->nullable();
            $table->string('name', 500)->nullable();
            $table->string('status')->nullable();
            $table->text('status_note')->nullable();
            $table->decimal('price', 12, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->unsignedInteger('present')->default(0);
            $table->unsignedInteger('reserved')->default(0);
            $table->json('problems')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        // No buyer data: Ozon delivers, we only pack.
        Schema::create('ozon_postings', function (Blueprint $table): void {
            $table->id();
            $table->string('posting_number', 100)->unique();
            $table->string('status', 60)->index();
            $table->json('products');
            $table->timestamp('ordered_at')->nullable();
            $table->timestamp('ship_by')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ozon_postings');
        Schema::dropIfExists('ozon_listings');
    }
};
