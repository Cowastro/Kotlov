<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_returns', function (Blueprint $table): void {
            $table->json('receipt_seller')->nullable();
            $table->string('receipt_path')->nullable();
            $table->string('receipt_sha256', 64)->nullable();
            $table->decimal('receipt_refund_amount', 12, 2)->nullable();
            $table->timestamp('receipt_created_at')->nullable();
            $table->foreignId('receipt_created_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('order_returns', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('receipt_created_by');
            $table->dropColumn(['receipt_path', 'receipt_sha256', 'receipt_refund_amount', 'receipt_created_at', 'receipt_seller']);
        });
    }
};
