<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_specifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('commercial_document_id')->constrained()->restrictOnDelete();
            $table->foreignId('commercial_contract_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->date('issued_at');
            $table->json('snapshot');
            $table->timestamps();
            $table->unique(['commercial_contract_id', 'number'], 'contract_spec_number');
            $table->unique(['commercial_document_id', 'commercial_contract_id'], 'invoice_contract_spec');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_specifications');
    }
};
