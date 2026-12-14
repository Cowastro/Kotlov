<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_accessories', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $t->foreignId('accessory_product_id')->constrained('products')->cascadeOnDelete();
            $t->string('kind', 20)->default('option');
            $t->string('compatibility_note', 255);
            $t->text('evidence');
            $t->boolean('is_confirmed')->default(false);
            $t->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamps();
            $t->unique(['product_id', 'accessory_product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_accessories');
    }
};
