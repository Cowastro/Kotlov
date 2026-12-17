<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onec_items', function (Blueprint $table): void {
            $table->json('native_requisites')->nullable();
            $table->unsignedBigInteger('requisites_task_id')->nullable();
            $table->timestamp('requisites_read_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('onec_items', fn (Blueprint $table) => $table->dropColumn(['native_requisites', 'requisites_task_id', 'requisites_read_at']));
    }
};
