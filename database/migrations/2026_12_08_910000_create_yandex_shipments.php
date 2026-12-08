<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('yandex_shipments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('active_order_id')->nullable()->unique()->constrained('orders')->restrictOnDelete();
            $table->uuid('request_id')->unique();
            $table->string('claim_id', 64)->nullable()->unique();
            $table->string('status', 50)->default('draft')->index();
            $table->unsignedBigInteger('version')->nullable();
            $table->text('payload');
            $table->text('pending_payload')->nullable();
            $table->string('order_fingerprint', 64);
            $table->decimal('quote_price', 12, 2)->nullable();
            $table->decimal('price', 12, 2)->nullable();
            $table->decimal('final_price', 12, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->timestamp('quoted_at')->nullable();
            $table->timestamp('offer_expires_at')->nullable();
            $table->timestamp('provider_updated_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('next_check_at')->nullable()->index();
            $table->text('details')->nullable();
            $table->text('tracking_url')->nullable();
            $table->string('error_code', 100)->nullable();
            $table->string('operation', 20)->nullable();
            $table->timestamp('operation_started_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('yandex_shipments');
    }
};
