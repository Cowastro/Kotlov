<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ozon_postings', function (Blueprint $table): void {
            $table->timestamp('onec_entered_at')->nullable();
            $table->unsignedBigInteger('onec_entered_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ozon_postings', fn (Blueprint $table) => $table->dropColumn(['onec_entered_at', 'onec_entered_by']));
    }
};
