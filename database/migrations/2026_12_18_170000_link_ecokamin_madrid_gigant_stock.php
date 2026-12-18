<?php

use App\Models\Product;
use App\Services\EcokaminWarehouseStockImporter;
use App\Support\Suppliers\EcokaminChannel;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stock of 17.12.2026 for two Madrid Gigant fireplaces that had no card:
 *  - KM214CB «Гигант центральный черный шамот» is the card whose SBG price article is KM212CB
 *    (the stock file and the price number the model differently, as with Родос 800);
 *  - KM204R «Гигант справа» has its own card that was archived for want of a supplier: it comes back
 *    with the price and promotion of its twin «Гигант слева».
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_warehouse_stocks') || ! EcokaminChannel::supplierId()
            || ! DB::table('brands')->where('slug', 'ecokamin')->exists()) {
            return;
        }

        $importer = app(EcokaminWarehouseStockImporter::class);
        $central = Product::query()->where('slug', 'kamin-madrid-na-drovnike-gigant-centralnyi-cernyi-samot-podovyi')->first();
        $right = Product::query()->where('slug', 'kamin-madrid-na-drovnike-gigant-sprava-podovyiy')->whereNull('merged_into_product_id')->first();
        $left = Product::query()->where('slug', 'kamin-madrid-na-drovnike-gigant-sleva-podovyiy')->first();

        if ($central) {
            $importer->link('KM214CB', $central, 'Камин МАДРИД на дровнике Гигант центральный черный шамот');
        }

        if ($right && $left) {
            $right->forceFill([
                'is_archived' => false,
                'is_active' => true,
                'price' => $left->price,
                'price_old' => $left->price_old,
                'is_sale' => $left->is_sale,
                'sale_campaign' => $left->sale_campaign,
                'sale_ends_at' => $left->sale_ends_at,
            ])->save();
            $importer->link('KM204R', $right, 'Камин МАДРИД на дровнике Гигант справа');
        }

        $path = database_path('data/ecokamin_moscow_stock_2026-12-17.json');
        if (is_file($path)) {
            $importer->importJson($path);
        }
    }

    public function down(): void
    {
        // Operational stock and catalogue data: not rolled back.
    }
};
