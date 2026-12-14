<?php

use App\Console\Commands\CreateKaminovSiteCardsCommand;
use App\Models\Product;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ligmet rows taken from its storefront 100kaminov.by said «В наличии» without a purchase price;
 * on 14.12.2026 322 of 325 were not in Ligmet's price list at all (ЛОКОМОТИВЪ-200 among them).
 * They become «наличие уточняйте». Prices, links and the observation date stay as they were.
 */
return new class extends Migration
{
    /** Storefront rows whose models are in the 14.12.2026 price list: left for supplier:sync-ligmet. */
    private const IN_PRICE_LIST = ['ВББН12', 'ВББНУ12', 'ВБК24'];

    public function up(): void
    {
        $supplierId = DB::table('suppliers')->where('code', 'ligmet')->value('id');
        if (! $supplierId) {
            return;
        }

        $rows = DB::table('supplier_products')
            ->where('supplier_id', $supplierId)
            ->where('stock_text', 'В наличии (100kaminov.by)')
            ->where(fn ($query) => $query->whereNull('price_byn')->orWhere('price_byn', '<=', 0))
            ->whereNotIn('supplier_article', self::IN_PRICE_LIST)
            ->get(['id', 'product_id']);
        if ($rows->isEmpty()) {
            return;
        }

        DB::table('supplier_products')->whereIn('id', $rows->pluck('id'))->update([
            'in_stock' => false,
            'stock_quantity' => null,
            'stock_status' => CreateKaminovSiteCardsCommand::SHOWCASE_STOCK_STATUS,
            'stock_text' => CreateKaminovSiteCardsCommand::SHOWCASE_STOCK_TEXT,
            'delivery_days' => null,
            'updated_at' => now(),
        ]);

        // A card keeps «в наличии» only through another live channel: a supplier row in stock or a 1C/integration match.
        foreach ($rows->pluck('product_id')->filter()->unique() as $productId) {
            $otherSupplier = DB::table('supplier_products as sp')->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
                ->where('sp.product_id', $productId)->where('s.is_active', true)->where('sp.in_stock', true)->exists();
            $integration = DB::table('integration_products')->where('product_id', $productId)->where('match_status', 'matched')->exists();
            if ($otherSupplier || $integration) {
                continue;
            }
            DB::table('products')->where('id', $productId)->where('manual_stock_management', false)->where('in_stock', true)
                ->update(['in_stock' => false, 'availability_status' => Product::AVAILABILITY_CHECK, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Not restored: the storefront's «В наличии» was never a confirmed stock.
    }
};
