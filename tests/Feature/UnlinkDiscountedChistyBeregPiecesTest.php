<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UnlinkDiscountedChistyBeregPiecesTest extends TestCase
{
    use RefreshDatabase;

    public function test_worn_pieces_come_off_and_only_their_price_is_corrected(): void
    {
        $category = Category::create(['name' => 'Шкафы', 'slug' => 'shkafy-ucenka', 'is_active' => true]);
        $chisty = Supplier::where('code', 'chisty_bereg')->firstOrFail();
        $card = fn (string $slug, float $price) => Product::create(['category_id' => $category->id, 'name' => $slug, 'slug' => $slug, 'sku' => $slug, 'price' => $price, 'is_active' => true]);
        $offer = fn (Product $product, string $article, string $name, float $wholesale) => SupplierProduct::create(['supplier_id' => $chisty->id, 'product_id' => $product->id,
            'supplier_article' => $article, 'supplier_name' => $name, 'match_status' => 'matched', 'price_byn' => $wholesale, 'in_stock' => true, 'stock_status' => 'in_stock', 'last_stock_synced_at' => now()]);

        $worn = $card('shrn-3', 104.76);
        $new = $offer($worn, '00051776', 'Шкаф коллекторный ШРН-3', 130.21);
        $piece = $offer($worn, '00145712', 'УЦЕНКА Шкаф коллекторный ШРН-3', 89.05);
        $edited = $card('shrn-5', 199);
        $offer($edited, '00058911', 'Шкаф коллекторный ШРН-5', 174.19);
        $second = $offer($edited, '00147768', 'УЦЕНКА Шкаф коллекторный ШРН-5', 108.77);
        $heater = $card('pro1-r-100', 575);
        $third = $offer($heater, '00108528', 'УЦЕНКА Водонагреватель PRO1 R 100', 332.52);

        $migration = require database_path('migrations/2026_12_22_190000_unlink_discounted_chisty_bereg_pieces.php');
        $migration->up();
        $migration->up();

        foreach ([$piece, $second, $third] as $row) {
            $this->assertNull($row->fresh()->product_id);
        }
        $this->assertSame($worn->id, $new->fresh()->product_id);
        $this->assertSame(['153.19', '199.00', '575.00'], array_map(fn (Product $product) => (string) $product->fresh()->price, [$worn, $edited, $heater]));
        $this->assertSame(Product::AVAILABILITY_IN_STOCK, $worn->fresh()->effectiveAvailabilityStatus());
    }
}
