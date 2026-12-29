<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ozon_listings', function (Blueprint $table): void {
            $table->json('price_index')->nullable();
            $table->json('barcodes')->nullable();
            $table->decimal('content_rating', 5, 1)->nullable();
        });

        // A row only when something changed: colour, our price or the price of a competitor.
        Schema::create('ozon_index_changes', function (Blueprint $table): void {
            $table->id();
            $table->string('offer_id', 100)->index();
            $table->string('color', 10);
            $table->decimal('price', 12, 2)->nullable();
            $table->decimal('rival_price', 12, 2)->nullable();
            $table->timestamp('notified_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ozon_index_changes');
        Schema::table('ozon_listings', function (Blueprint $table): void {
            $table->dropColumn(['price_index', 'barcodes', 'content_rating']);
        });
    }
};
