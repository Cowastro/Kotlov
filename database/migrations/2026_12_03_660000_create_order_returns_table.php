<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_returns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('status', 24)->index();
            $table->json('items');
            $table->text('reason');
            $table->text('refund_bank_details')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('branch_label')->nullable();
            $table->string('tracking_number', 20)->nullable()->unique();
            $table->string('label_signature', 64)->nullable();
            $table->boolean('shop_pays_shipping')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('refund_amount', 12, 2)->nullable();
            $table->string('refund_reference')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('resolution')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_returns');
    }
};
