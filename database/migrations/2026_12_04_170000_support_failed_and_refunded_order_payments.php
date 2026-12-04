<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->enum('payment_status', ['pending', 'paid', 'failed', 'refunded'])->default('pending')->change();
        });
    }

    public function down(): void
    {
        // Never silently coerce an existing failed/refunded payment when narrowing the enum.
        if (DB::table('orders')->whereNotIn('payment_status', ['pending', 'paid'])->exists()) {
            throw new RuntimeException('Cannot narrow payment statuses while failed or refunded payments exist.');
        }
        Schema::table('orders', function (Blueprint $table): void {
            $table->enum('payment_status', ['pending', 'paid'])->default('pending')->change();
        });
    }
};
