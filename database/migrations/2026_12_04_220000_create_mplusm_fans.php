<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * M PLUS M blowers (Poland, through ООО «СанБизнесГруп»): WPA 140 in two motor versions and WPA 160 in «Вентиляторы
 * наддува» from database/data/mplusm_fans_2026.json, preorder; the section is sorted again for «Производительность».
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->runningUnitTests() || ! DB::table('suppliers')->where('code', 'sanbusinessgroup')->exists()) {
            return;
        }
        Artisan::call('catalog:create-sbg-brand-cards', ['file' => 'database/data/mplusm_fans_2026.json', '--apply' => true]);
        Artisan::call('catalog:sort-boiler-automation', ['--apply' => true]);
    }

    public function down(): void {}
};
