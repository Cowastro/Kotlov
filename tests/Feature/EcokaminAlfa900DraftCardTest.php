<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductWarehouseStock;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EcokaminAlfa900DraftCardTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_firebox_becomes_a_hidden_draft_with_its_stock_and_no_borrowed_data(): void
    {
        $category = Category::create(['name' => 'Топки', 'slug' => 'topki-900', 'is_active' => true]);
        $brand = Brand::firstOrCreate(['slug' => 'ecokamin'], ['name' => 'ЭкоКамин']);
        Supplier::updateOrCreate(['code' => 'sanbusinessgroup'], ['name' => 'СБГ', 'is_active' => true]);
        $sibling = Product::create(['category_id' => $category->id, 'brand_id' => $brand->id, 'name' => 'Каминная топка Экокамин Альфа 800 L два стекла левая',
            'slug' => 'kaminnaya-topka-ekokamin-alfa-800-l-dva-stekla-levaya', 'sku' => 'TA800L', 'unit' => 'шт', 'price' => 4531.96, 'is_active' => true]);

        $migration = require database_path('migrations/2026_12_28_130000_create_ecokamin_alfa_900l_draft_card.php');
        $migration->up();
        $migration->up();

        $card = Product::where('slug', 'kaminnaya-topka-ekokamin-alfa-900-l-dva-stekla-levaya')->sole();
        $this->assertFalse((bool) $card->is_active);
        $this->assertSame(0.0, (float) $card->price);
        $this->assertSame([$sibling->category_id, $sibling->brand_id], [$card->category_id, $card->brand_id]);
        $this->assertEmpty($card->specs);
        $this->assertEquals(1, ProductWarehouseStock::where('product_id', $card->id)->sole()->available_quantity);
        $this->assertSame(0, ProductWarehouseStock::where('product_id', $sibling->id)->count());

        // A manager's work on the card survives a repeat.
        $card->update(['price' => 5000, 'is_active' => true]);
        $migration->up();
        $this->assertSame(5000.0, (float) $card->fresh()->price);
        $this->assertTrue((bool) $card->fresh()->is_active);
    }
}
