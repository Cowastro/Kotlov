<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_checkout_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_request_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->text('token_encrypted');
            $table->unsignedInteger('quantity');
            $table->decimal('retail_price', 12, 2);
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('order_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('sms_attempted_at')->nullable();
            $table->timestamp('sms_sent_at')->nullable();
            $table->string('sms_id')->nullable();
            $table->foreignId('sms_requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['contact_request_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_checkout_links');
    }
};
