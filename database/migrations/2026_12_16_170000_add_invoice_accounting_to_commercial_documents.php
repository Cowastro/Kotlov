<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_documents', function (Blueprint $table): void {
            $table->string('calculation_method', 32)->nullable();
            $table->unsignedBigInteger('source_order_id')->nullable()->index();
            $table->decimal('net_total', 14, 2)->nullable();
            $table->decimal('vat_total', 14, 2)->nullable();
            $table->uuid('onec_invoice_guid')->nullable()->unique();
            $table->string('onec_invoice_number')->nullable();
            $table->timestamp('onec_invoice_exported_at')->nullable();
            $table->json('onec_invoice_state')->nullable();
        });
        Schema::table('commercial_document_items', function (Blueprint $table): void {
            $table->string('accounting_unit', 32)->nullable();
            $table->decimal('accounting_quantity', 14, 3)->nullable();
            $table->decimal('net_unit_price', 14, 2)->nullable();
            $table->decimal('net_total', 14, 2)->nullable();
            $table->decimal('vat_amount', 14, 2)->nullable();
            $table->unsignedBigInteger('onec_integration_product_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('commercial_document_items', fn (Blueprint $table) => $table->dropColumn(['accounting_unit', 'accounting_quantity', 'net_unit_price', 'net_total', 'vat_amount', 'onec_integration_product_id']));
        Schema::table('commercial_documents', fn (Blueprint $table) => $table->dropColumn(['calculation_method', 'source_order_id', 'net_total', 'vat_total', 'onec_invoice_guid', 'onec_invoice_number', 'onec_invoice_exported_at', 'onec_invoice_state']));
    }
};
