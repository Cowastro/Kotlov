<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A retail price a supplier import may not set by itself: the card is held for price confirmation, so the import
 * records «was / would be / which supplier gave the minimum» and a manager applies or dismisses it on the card.
 * At most one open proposal per card (the import updates it instead of adding a second one).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_retail_proposals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->decimal('current_price', 12, 2)->nullable();
            $table->decimal('proposed_price', 12, 2);
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('supplier_product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('basis', 16); // rrc | market
            $table->string('source', 64);
            $table->string('state', 16)->default('open'); // open | applied | dismissed | superseded
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['product_id', 'state']);
            $table->index(['state', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_retail_proposals');
    }
};
