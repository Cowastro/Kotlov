<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_label_documents', function (Blueprint $t) {
            $t->id();
            $t->uuid('document_key')->unique();
            $t->json('snapshot');
            $t->string('fingerprint', 64);
            $t->timestamps();
        });
        Schema::create('product_label_batches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->foreignId('document_id')->constrained('product_label_documents')->restrictOnDelete();
            $t->unsignedBigInteger('order_id')->nullable();
            $t->string('fingerprint', 64);
            $t->string('request_key', 64)->unique();
            $t->string('format', 12);
            $t->unsignedInteger('dpi');
            $t->json('lines');
            $t->unsignedBigInteger('reprint_of')->nullable();
            $t->timestamp('issued_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_label_batches');
        Schema::dropIfExists('product_label_documents');
    }
};
