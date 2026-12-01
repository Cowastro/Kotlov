<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Goods filed in a parent section go to their sub-section: the two ELCON/MIXFOR sealants and the enamel out of
 * «Герметики и монтажные материалы», the Grand Meyer precipitation sensors out of «Управление наружным обогревом».
 */
return new class extends Migration
{
    private const MOVES = [
        // title pattern (case-insensitive LIKE) => [from section, to section]
        '%ELCON Max Therm эмаль%' => ['germetiki-i-montazhnye-materialy', 'termostoykie-kraski'],
        '%MIXFOR MT-77%' => ['germetiki-i-montazhnye-materialy', 'krovelnye-germetiki'],
        '%MIXFOR MT-78%' => ['germetiki-i-montazhnye-materialy', 'pechnye-i-kaminnye-germetiki'],
        'SM-12 Датчик осадков%' => ['upravlenie-naruzhnym-obogrevom', 'datchiki-naruzhnogo-obogreva'],
        'WSM-13 Датчик осадков%' => ['upravlenie-naruzhnym-obogrevom', 'datchiki-naruzhnogo-obogreva'],
    ];

    public function up(): void
    {
        $ids = DB::table('categories')->pluck('id', 'slug');
        foreach (self::MOVES as $title => [$from, $to]) {
            if (! isset($ids[$from], $ids[$to])) {
                continue;
            }
            DB::table('products')->where('category_id', $ids[$from])->where('name', 'like', $title)
                ->update(['category_id' => $ids[$to], 'updated_at' => now()]);
        }
    }

    public function down(): void {}
};
