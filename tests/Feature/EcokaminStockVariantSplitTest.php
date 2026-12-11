<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Suppliers\EcokaminStockVariantSplit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class EcokaminStockVariantSplitTest extends TestCase
{
    use RefreshDatabase;

    private function card(array $fields = []): Product
    {
        $category = Category::firstOrCreate(['slug' => 'split-demo'], ['name' => 'Demo']);
        $brand = Brand::firstOrCreate(['slug' => 'ecokamin'], ['name' => 'ЭкоКамин']);

        return Product::create($fields + ['sku' => uniqid('DEMO-'), 'slug' => uniqid('demo-'), 'name' => 'Demo',
            'category_id' => $category->id, 'brand_id' => $brand->id, 'unit' => 'шт', 'price' => 100]);
    }

    public function test_explicit_split_is_idempotent_and_does_not_copy_other_variant_price_or_content(): void
    {
        $s = Supplier::updateOrCreate(['code' => 'sanbusinessgroup'], ['name' => 'Demo', 'is_active' => true]);
        $parent = $this->card(['sku' => 'PARENT', 'price' => 999, 'images' => ['other.jpg'], 'content' => 'Other variant', 'is_active' => true]);
        SupplierProduct::create(['supplier_id' => $s->id, 'product_id' => $parent->id, 'supplier_article' => 'OLD', 'match_status' => 'matched']);
        $link = SupplierProduct::create(['supplier_id' => $s->id, 'product_id' => $parent->id, 'supplier_article' => 'NEW', 'price' => 40, 'currency' => 'BYN', 'match_status' => 'matched']);
        $before = $parent->fresh()->getRawOriginal();
        $payload = ['items' => [['article' => 'NEW', 'name' => 'Separate model', 'unit' => 'шт', 'available' => 2]]];
        $plan = [['article' => 'NEW', 'parent_id' => $parent->id, 'parent_sku' => 'PARENT', 'sku' => 'ECO-NEW']];
        $r = app(EcokaminStockVariantSplit::class)->split($payload, $plan);
        $new = Product::findOrFail($r[0]['product_id']);
        $this->assertNotEquals($parent->id, $new->id);
        $this->assertSame($before, $parent->fresh()->getRawOriginal());
        $this->assertEquals(0, $new->price);
        $this->assertFalse($new->is_active);
        $this->assertTrue($new->requires_price_confirmation);
        $this->assertEmpty($new->images);
        $this->assertEmpty($new->content);
        $this->assertEquals($new->id, $link->fresh()->product_id);
        $this->assertEquals(40, $link->fresh()->price);
        $this->assertEquals($parent->id, SupplierProduct::where('supplier_article', 'OLD')->value('product_id'));
        $again = app(EcokaminStockVariantSplit::class)->split($payload, $plan);
        $this->assertFalse($again[0]['created']);
        $this->assertSame($new->id, $again[0]['product_id']);
        $this->assertSame(1, Product::where('sku', 'ECO-NEW')->count());
    }

    public function test_unexpected_binding_aborts_before_creating_cards(): void
    {
        $s = Supplier::updateOrCreate(['code' => 'sanbusinessgroup'], ['name' => 'Demo', 'is_active' => true]);
        $p = $this->card(['sku' => 'PARENT']);
        $other = $this->card();
        SupplierProduct::create(['supplier_id' => $s->id, 'product_id' => $other->id, 'supplier_article' => 'NEW', 'match_status' => 'matched']);
        try {
            app(EcokaminStockVariantSplit::class)->split(['items' => [['article' => 'NEW', 'name' => 'Separate model', 'unit' => 'шт']]], [['article' => 'NEW', 'parent_id' => $p->id, 'parent_sku' => 'PARENT', 'sku' => 'ECO-NEW']]);
            $this->fail('must reject changed binding');
        } catch (\RuntimeException) {
            $this->assertFalse(Product::where('sku', 'ECO-NEW')->exists());
            $this->assertEquals($other->id, SupplierProduct::where('supplier_article', 'NEW')->value('product_id'));
        }
    }
}
