<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pump_performance_curves', function (Blueprint $table) {
            $table->string('pump_type')->nullable()->index();
            $table->decimal('head_uncertainty_m', 6, 2)->default(0);
            $table->json('digitization')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pump_performance_curves', function (Blueprint $table) {
            $table->dropIndex(['pump_type']);
            $table->dropColumn(['pump_type', 'head_uncertainty_m', 'digitization']);
        });
    }
};
