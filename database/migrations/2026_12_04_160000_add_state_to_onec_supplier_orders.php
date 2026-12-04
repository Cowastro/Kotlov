<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('onec_supplier_orders', function (Blueprint $table): void {
            $table->string('onec_state')->nullable();
            $table->timestamp('onec_state_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('onec_supplier_orders', fn (Blueprint $table) => $table->dropColumn(['onec_state', 'onec_state_checked_at']));
    }
};
