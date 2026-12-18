<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EcokaminNewBavariaMunichLinkMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_bavaria_rows_reach_their_predecessors_and_the_archived_munich_returns(): void
    {
        $category = Category::create(['name' => 'Печи-камины', 'slug' => 'pechi-kaminy']);
        $brand = Brand::create(['name' => 'ЭкоКамин', 'slug' => 'ecokamin']);
        $supplier = Supplier::query()->updateOrCreate(['code' => 'sanbusinessgroup'], ['name' => 'ООО «СанБизнесГруп»', 'is_active' => true]);
        $card = fn (string $slug, string $name, array $extra = []) => Product::create($extra + [
            'category_id' => $category->id, 'brand_id' => $brand->id, 'name' => $name, 'slug' => $slug, 'sku' => 'PS-'.$slug, 'price' => 2568.16, 'is_active' => true,
        ]);
        // The old articles are still in stock (PK007 6, PK145 36): the NEW rows add to them, not block the snapshot.
        $plate = $card('pech-kamin-ecokamin-bavariya-s-plitoy', 'Печь-камин ЭкоКамин Бавария с плитой', ['sku' => 'PK007']);
        $corner = $card('pech-kamin-ecokamin-bavariya-uglovaya', 'Печь-камин ЭкоКамин Бавария угловая', ['sku' => 'PK145']);
        $munich = $card('kamin-ecokamin-myunhen-uglovoy-grafit-bez-peremyichki', 'Камин ЭкоКамин Мюнхен угловой графит без перемычки', ['price' => 3663, 'is_active' => false, 'is_archived' => true]);

        (require database_path('migrations/2026_12_18_210000_link_ecokamin_new_bavaria_munich_stock.php'))->up();

        $munich->refresh();
        $this->assertFalse((bool) $munich->is_archived);
        $this->assertTrue((bool) $munich->is_active);
        $this->assertSame(3663.0, (float) $munich->price);
        $this->assertDatabaseHas('product_warehouse_stocks', ['product_id' => $plate->id, 'supplier_id' => $supplier->id, 'available_quantity' => 7, 'total_quantity' => 7, 'external_article' => 'PK007']);
        $this->assertDatabaseHas('product_warehouse_stocks', ['product_id' => $corner->id, 'supplier_id' => $supplier->id, 'available_quantity' => 37, 'total_quantity' => 38]);
        $this->assertDatabaseHas('product_warehouse_stocks', ['product_id' => $munich->id, 'supplier_id' => $supplier->id, 'available_quantity' => 1]);
    }
}
