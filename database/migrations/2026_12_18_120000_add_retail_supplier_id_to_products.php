<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('products', 'retail_supplier_id')) {
            return;
        }

        Schema::table('products', function (Blueprint $table): void {
            // The supplier whose recommended retail price the storefront follows; other syncs leave the price alone.
            $table->unsignedBigInteger('retail_supplier_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('products', 'retail_supplier_id')) {
            return;
        }

        Schema::table('products', function (Blueprint $table): void {
            $table->dropIndex(['retail_supplier_id']);
            $table->dropColumn('retail_supplier_id');
        });
    }
};
