<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('install_request_leads', function (Blueprint $table): void {
            $table->string('outcome', 32)->nullable()->after('taken_at');
            $table->timestamp('outcome_at')->nullable()->after('outcome');
        });
    }

    public function down(): void
    {
        Schema::table('install_request_leads', function (Blueprint $table): void {
            $table->dropColumn(['outcome', 'outcome_at']);
        });
    }
};
