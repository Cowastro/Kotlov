<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('finshop_submission_number', 40)->nullable()->unique();
            $table->timestamp('finshop_send_attempted_at')->nullable();
            $table->timestamp('finshop_recovery_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropUnique(['finshop_submission_number']);
            $table->dropColumn(['finshop_submission_number', 'finshop_send_attempted_at', 'finshop_recovery_checked_at']);
        });
    }
};
