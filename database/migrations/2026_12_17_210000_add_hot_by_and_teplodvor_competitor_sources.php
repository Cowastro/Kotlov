<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Daily competitor price comparison requested by the owner (17.12.2026): hot.by and teplodvor.by.
 * Collected the way a visitor browses (brand listings / product pages), robots.txt respected, request caps per
 * run and per day, a pause between pages. Matches are recorded as evidence; prices are never changed automatically.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $sources = [
            [
                'code' => 'hot-by',
                'name' => 'hot.by (ООО «Склад Котлов»)',
                'base_url' => 'https://hot.by',
                'adapter_key' => 'brand_pages_v1',
                'collection_settings' => json_encode(['brands_path' => '/brands/', 'delay_ms' => 800]),
                'collection_interval_minutes' => 60,
                'max_requests_per_run' => 40,
                'max_requests_per_day' => 400,
                'minimum_match_confidence' => 0.7,
                'notes' => 'Страницы брендов, общих с нашим каталогом; модели сопоставляются автоматически и подтверждаются менеджером в «Цены конкурентов».',
            ],
            [
                'code' => 'teplodvor-by',
                'name' => 'teplodvor.by',
                'base_url' => 'https://www.teplodvor.by',
                'adapter_key' => 'content_source_url_v1',
                'collection_settings' => json_encode(['delay_ms' => 800]),
                'collection_interval_minutes' => 60,
                'max_requests_per_run' => 60,
                'max_requests_per_day' => 800,
                'minimum_match_confidence' => 0.85,
                'notes' => 'Цена со страницы, с которой обогащалась наша карточка (content_source_url) — точное совпадение.',
            ],
        ];

        foreach ($sources as $source) {
            if (DB::table('market_price_sources')->where('code', $source['code'])->exists()) {
                continue;
            }
            DB::table('market_price_sources')->insert($source + [
                'kind' => 'competitor',
                'collection_method' => 'scrape',
                'currency' => 'BYN',
                'region' => 'Беларусь',
                'freshness_hours' => 72,
                'respect_robots_txt' => true,
                'collection_authorized' => true,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('market_price_sources')->whereIn('code', ['hot-by', 'teplodvor-by'])->delete();
    }
};
