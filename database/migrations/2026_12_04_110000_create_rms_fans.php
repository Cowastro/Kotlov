<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * RMS blowers (POL-FANS, Poland, through ООО «СанБизнесГруп»): the brand and 10 cards in «Вентиляторы наддува» from
 * database/data/kotlov_fans_2026.json, preorder; then the section is sorted again with the finer «Производительность».
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->runningUnitTests() || ! DB::table('suppliers')->where('code', 'sanbusinessgroup')->exists()) {
            return;
        }
        Artisan::call('catalog:create-kg-elektronik', ['file' => 'database/data/kotlov_fans_2026.json', '--apply' => true]);
        Artisan::call('catalog:sort-boiler-automation', ['--apply' => true]);
    }

    public function down(): void
    {
        // The cards stay: they may already be in orders.
    }
};
