<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_contracts', function (Blueprint $table): void {
            $table->unsignedBigInteger('commercial_document_id')->nullable()->change();
            $table->foreignId('crm_counterparty_id')->nullable()->constrained('crm_counterparties')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('commercial_contracts')->whereNull('commercial_document_id')->exists()) {
            throw new RuntimeException('Сначала перенесите договоры клиентов.');
        }

        Schema::table('commercial_contracts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('crm_counterparty_id');
            $table->unsignedBigInteger('commercial_document_id')->nullable(false)->change();
        });
    }
};
