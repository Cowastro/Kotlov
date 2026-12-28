<?php

use App\Models\Product;
use App\Services\EcokaminWarehouseStockImporter;
use App\Support\Suppliers\EcokaminChannel;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * АЛЬФА 900L (TA900L) is a new firebox: it first came in the Moscow stock of 25.12.2026 (1 pc). The maker has not
 * published its price, photos or sizes yet, so the card is a hidden draft without them: nothing is taken from the
 * 800L or 1000L. The stock article is tied to it.
 */
return new class extends Migration
{
    private const SLUG = 'kaminnaya-topka-ekokamin-alfa-900-l-dva-stekla-levaya';

    public function up(): void
    {
        if (! Schema::hasTable('product_warehouse_stocks') || ! EcokaminChannel::supplierId()) {
            return;
        }
        // The section and the brand of the nearest model; nothing else of it.
        $sibling = Product::query()->where('slug', 'kaminnaya-topka-ekokamin-alfa-800-l-dva-stekla-levaya')->first();
        if (! $sibling) {
            return;
        }

        DB::transaction(function () use ($sibling): void {
            $card = Product::query()->firstOrCreate(['slug' => self::SLUG], [
                'category_id' => $sibling->category_id,
                'brand_id' => $sibling->brand_id,
                'name' => 'Каминная топка Экокамин Альфа 900 L два стекла левая',
                'sku' => 'EKK-TA900L',
                'unit' => $sibling->unit ?: 'шт',
                'price' => 0,
                'requires_price_confirmation' => true,
                'is_active' => false,
            ]);
            $importer = app(EcokaminWarehouseStockImporter::class);
            $importer->link('TA900L', $card, 'Топка АЛЬФА 900L два стекла левая');

            $payload = json_decode((string) file_get_contents(database_path('data/ecokamin_moscow_stock_2026-12-25.json')), true, 512, JSON_THROW_ON_ERROR);
            $latest = DB::table('product_warehouse_stocks')->where('supplier_id', EcokaminChannel::supplierId())
                ->where('warehouse_code', $payload['warehouse_code'])->max('as_of_date');
            // Never replay the file over newer stock.
            if ($latest && substr((string) $latest, 0, 10) > $payload['as_of_date']) {
                return;
            }
            $payload['items'] = array_values(array_filter($payload['items'], fn (array $row): bool => $row['article'] === 'TA900L'));
            $importer->backfillAvailable($payload);
        });
    }

    public function down(): void
    {
        // The card stays: a manager may have filled it in.
    }
};
