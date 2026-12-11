<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Performance charts and dimension drawings: [{label, url}], shown on the «Размеры и графики» tab. */
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'drawings')) {
            Schema::table('products', function (Blueprint $table) {
                $table->json('drawings')->nullable()->after('documents');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'drawings')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('drawings');
            });
        }
    }
};
