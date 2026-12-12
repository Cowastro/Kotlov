<?php

use App\Services\Brands\BrandLogoPack;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $path = database_path('data/brand_logos_2026-12-13b.json');
        if (Schema::hasTable('brands') && is_file($path)) {
            app(BrandLogoPack::class)->apply($path);
        }
    }

    public function down(): void
    {
        // Logos filled from the pack stay: they replaced empty or broken values only.
    }
};
