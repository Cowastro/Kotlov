<?php

namespace App\Services\Market;

use App\Services\Market\Adapters\ContentSourceUrlMarketPriceAdapter;
use App\Services\Market\Adapters\JsonFeedMarketPriceAdapter;
use App\Services\Market\Adapters\StorefrontBrandPagesMarketPriceAdapter;
use App\Services\Market\Contracts\MarketPriceSourceAdapter;

class MarketPriceAdapterRegistry
{
    public const LABELS = [
        'json_feed_v1' => 'Универсальный JSON v1 (точный SKU)',
        'brand_pages_v1' => 'Витрина: страницы брендов (сопоставление моделей)',
        'content_source_url_v1' => 'Страницы-источники карточек (точный URL)',
    ];

    public function resolve(?string $key): ?MarketPriceSourceAdapter
    {
        return match ($key) {
            'json_feed_v1' => app(JsonFeedMarketPriceAdapter::class),
            'brand_pages_v1' => app(StorefrontBrandPagesMarketPriceAdapter::class),
            'content_source_url_v1' => app(ContentSourceUrlMarketPriceAdapter::class),
            default => null,
        };
    }
}
