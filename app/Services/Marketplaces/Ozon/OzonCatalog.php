<?php

namespace App\Services\Marketplaces\Ozon;

use RuntimeException;

/**
 * The goods we sell on Ozon: database/data/ozon_products.json, only what is listed there ever leaves the site.
 * offer_id => slug of our card, stock_limit (0: listed, but not on sale), «keep_price» (never advised to go cheaper), and «card» (what Ozon shows); without «card» the listing is kept
 * by hand in the cabinet and only its stock is sent. «content» (images, rich) goes with ozon:update-content.
 */
class OzonCatalog
{
    /** @return array<string, array<string, mixed>> */
    public function all(): array
    {
        $path = (string) config('services.ozon.catalog', database_path('data/ozon_products.json'));
        $rows = json_decode((string) @file_get_contents($path), true);
        if (! is_array($rows)) {
            throw new RuntimeException('Список товаров для Ozon не читается.');
        }

        return $rows;
    }
}
