<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('public_ai_selection_runs', 'cart_added_at')) {
            return;
        }
        Schema::table('public_ai_selection_runs', function (Blueprint $table): void {
            $table->timestamp('cart_added_at')->nullable()->after('product_opened_at');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('public_ai_selection_runs', 'cart_added_at')) {
            Schema::table('public_ai_selection_runs', fn (Blueprint $table) => $table->dropColumn('cart_added_at'));
        }
    }
};
