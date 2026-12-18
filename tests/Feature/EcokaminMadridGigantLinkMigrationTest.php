<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EcokaminMadridGigantLinkMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_madrid_gigant_rows_reach_their_cards_and_the_archived_right_one_returns_like_its_twin(): void
    {
        $category = Category::create(['name' => 'Камины', 'slug' => 'kaminy']);
        $brand = Brand::create(['name' => 'ЭкоКамин', 'slug' => 'ecokamin']);
        $supplier = Supplier::query()->updateOrCreate(['code' => 'sanbusinessgroup'], ['name' => 'ООО «СанБизнесГруп»', 'is_active' => true]);
        $card = fn (string $slug, string $name, array $extra = []) => Product::create($extra + [
            'category_id' => $category->id, 'brand_id' => $brand->id, 'name' => $name, 'slug' => $slug, 'sku' => 'PS-'.$slug, 'price' => 7631, 'is_active' => true,
        ]);
        $central = $card('kamin-madrid-na-drovnike-gigant-centralnyi-cernyi-samot-podovyi', 'Камин МАДРИД на дровнике Гигант центральный черный шамот подовый');
        $left = $card('kamin-madrid-na-drovnike-gigant-sleva-podovyiy', 'Камин МАДРИД на дровнике Гигант слева подовый', [
            'price' => 7554.06, 'price_old' => 10072.06, 'is_sale' => true, 'sale_campaign' => 'ecokamin-2026-10', 'sale_ends_at' => '2026-12-31 20:59:00',
        ]);
        $right = $card('kamin-madrid-na-drovnike-gigant-sprava-podovyiy', 'Камин МАДРИД на дровнике Гигант справа подовый', ['is_active' => false, 'is_archived' => true]);

        (require database_path('migrations/2026_12_18_170000_link_ecokamin_madrid_gigant_stock.php'))->up();

        $right->refresh();
        $this->assertFalse((bool) $right->is_archived);
        $this->assertTrue((bool) $right->is_active);
        $this->assertSame(7554.06, (float) $right->price);
        $this->assertSame(10072.06, (float) $right->price_old);
        $this->assertSame('ecokamin-2026-10', $right->sale_campaign);
        $this->assertDatabaseHas('product_warehouse_stocks', ['product_id' => $right->id, 'supplier_id' => $supplier->id, 'available_quantity' => 11]);
        $this->assertDatabaseHas('product_warehouse_stocks', ['product_id' => $central->id, 'supplier_id' => $supplier->id, 'available_quantity' => 6]);
        $this->assertDatabaseMissing('product_warehouse_stocks', ['product_id' => $left->id, 'available_quantity' => 11]);
    }
}
